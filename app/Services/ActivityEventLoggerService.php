<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\DocumentUploadRejectionEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\BrainArea;
use App\Models\Company;
use App\Models\ContextFreeze;
use App\Models\ItemRevision;
use App\Models\OffboardingRequest;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Qiick\Audit\Actions\LogActivityAction;

/**
 * Explicit activity events that are not plain model attribute changes.
 *
 * Proposal helpers are ready for #53; call them when write proposals land.
 */
final class ActivityEventLoggerService
{
    /**
     * How many skipped paths one scanner-skip entry lists.
     */
    private const int MAX_LOGGED_SKIPPED_PATHS = 50;

    /**
     * @param  array<string, mixed>  $properties
     */
    public function log(
        string $logName,
        string $event,
        string $description,
        ?Model $subject = null,
        ?User $causer = null,
        array $properties = [],
    ): void {
        $logger = activity($logName)->event($event);

        if ($subject !== null) {
            $logger->performedOn($subject);
        }

        if ($causer !== null) {
            $logger->causedBy($causer);
        }

        if ($properties !== []) {
            $logger->withProperties($properties);
        }

        $logger->log($description);
    }

    /**
     * Writes the entry now, on the caller's connection, even when activity logging is disabled
     * or buffered. A security setting must never commit without its audit row: inside the
     * caller's transaction, a failed insert rolls the setting back.
     *
     * @param  array<string, mixed>  $properties
     */
    public function logDurably(string $logName, string $event, string $description, ?User $causer = null, array $properties = [], ?Model $subject = null): void
    {
        $activity = new Activity;
        $activity->log_name = $logName;
        $activity->event = $event;
        $activity->description = $description;

        if ($subject !== null) {
            $activity->subject()->associate($subject);
        }

        if ($causer !== null) {
            $activity->causer()->associate($causer);
        }

        if ($properties !== []) {
            $activity->properties = collect($properties);
        }

        $isBuffered = config('activitylog.buffer.enabled');
        config(['activitylog.buffer.enabled' => false]);

        try {
            app(LogActivityAction::class)->execute($activity, $description);
        } finally {
            config(['activitylog.buffer.enabled' => $isBuffered]);
        }
    }

    /**
     * The organisation every activity entry carries, from the beforeLogging callback that every
     * write path runs. laravel-audit adds the request and credential details itself.
     */
    public function addOrganisation(Activity $activity): void
    {
        $properties = collect($activity->properties ?? []);
        $organisationId = app(ActivityOrganisationResolverService::class)->resolve(
            $activity->subject,
            $properties->all(),
        );

        if ($organisationId !== null) {
            $activity->organisation_id = $organisationId;
        }

        $activity->properties = $properties->merge([
            'organisation_id' => $organisationId ?? $properties->get('organisation_id'),
        ]);
    }

    public function sourceAdded(Source $source, ?User $causer = null): void
    {
        $this->log(
            'ingest',
            'source.added',
            'source.added',
            $source,
            $causer,
            ['organisation_id' => $source->organisation_id],
        );
    }

    public function sourcePersonalDataChanged(Source $source, bool $previous, ?User $causer, ?string $policyRequestId = null): void
    {
        $event = activity('sources')->performedOn($source)->event('source.personal_data_changed')
            ->withProperties([
                'organisation_id' => $source->organisation_id,
                'from' => $previous,
                'to' => $source->personal_data_consent_id !== null,
                ...($policyRequestId === null ? [] : ['policy_request_id' => $policyRequestId]),
            ]);

        ($causer === null ? $event->causedByAnonymous() : $event->causedBy($causer))->log('source.personal_data_changed');
    }

    public function sourceDisclosureChanged(Source $source, VisibilityEnum $previousVisibility, bool $wasShared, User $causer, int $reclassified = 0): void
    {
        $this->logDurably('sources', 'source.disclosure_changed', 'source.disclosure_changed', $causer, [
            'organisation_id' => $source->organisation_id,
            'from' => ['default_visibility' => $previousVisibility->value, 'is_shared' => $wasShared],
            'to' => ['default_visibility' => $source->default_visibility->value, 'is_shared' => $source->is_shared],
            'items_reclassified' => $reclassified,
        ], $source);
    }

    /**
     * One entry per sync, not per file (#244): a large source skips hundreds of files and filled
     * the activity log with one row each. Keeps the count, the count per reason and the first
     * paths.
     *
     * @param  list<array{path?: string, reason?: string}>  $skipped
     */
    public function scannerSkips(Source $source, array $skipped): void
    {
        if ($skipped === []) {
            return;
        }

        $this->log(
            'ingest',
            'source.scanner_skip',
            'source.scanner_skip',
            $source,
            null,
            [
                'organisation_id' => $source->organisation_id,
                'count' => count($skipped),
                'reasons' => array_count_values(array_map(
                    static fn (array $skip): string => (string) ($skip['reason'] ?? 'unknown'),
                    $skipped,
                )),
                'paths' => array_slice(array_values(array_filter(array_map(
                    static fn (array $skip): ?string => $skip['path'] ?? null,
                    $skipped,
                ))), 0, self::MAX_LOGGED_SKIPPED_PATHS),
            ],
        );
    }

    public function freezeCreated(ContextFreeze $freeze, ?User $causer = null): void
    {
        $this->log(
            'security',
            'freeze.created',
            'freeze.created',
            $freeze,
            $causer,
            [
                'organisation_id' => $freeze->organisation_id,
                'vault_version_id' => $freeze->vault_version_id,
                'reason' => $freeze->reason,
            ],
        );
    }

    public function freezeLifted(ContextFreeze $freeze, ?User $causer = null): void
    {
        $this->log(
            'security',
            'freeze.lifted',
            'freeze.lifted',
            $freeze,
            $causer,
            ['organisation_id' => $freeze->organisation_id],
        );
    }

    public function exportCompleted(Company $company, OffboardingRequest $request, ?User $causer = null): void
    {
        $this->log(
            'tenancy',
            'export.completed',
            'export.completed',
            $request,
            $causer,
            [
                'organisation_id' => $company->organisation_id,
                'company_id' => $company->id,
                'export_path' => $request->export_path,
            ],
        );
    }

    /**
     * Counts only — never item titles, bodies or secrets.
     *
     * @param  array{deleted_items?: int, revoked_keys?: int}  $counts
     */
    public function offboardingErased(
        Company $company,
        OffboardingRequest $request,
        ?User $causer = null,
        array $counts = [],
    ): void {
        $this->log(
            'tenancy',
            'offboarding.erased',
            'offboarding.erased',
            $request,
            $causer,
            [
                'organisation_id' => $company->organisation_id,
                'company_id' => $company->id,
                'deleted_items' => $counts['deleted_items'] ?? 0,
                'revoked_keys' => $counts['revoked_keys'] ?? 0,
            ],
        );
    }

    public function clientCreated(Company $company, ?User $causer = null): void
    {
        $this->log(
            'tenancy',
            'client.created',
            'client.created',
            $company,
            $causer,
            [
                'organisation_id' => $company->organisation_id,
                'slug' => $company->slug,
            ],
        );
    }

    /**
     * @param  list<string>  $changedKeys
     */
    public function clientUpdated(Company $company, ?User $causer = null, array $changedKeys = []): void
    {
        $this->log(
            'tenancy',
            'client.updated',
            'client.updated',
            $company,
            $causer,
            [
                'organisation_id' => $company->organisation_id,
                'keys' => $changedKeys,
            ],
        );
    }

    public function productCreated(Product $product, Company $company, ?User $causer = null): void
    {
        $this->log(
            'tenancy',
            'product.created',
            'product.created',
            $product,
            $causer,
            [
                'organisation_id' => $company->organisation_id,
                'company_id' => $company->id,
                'slug' => $product->slug,
            ],
        );
    }

    /**
     * @param  list<string>  $changedKeys
     */
    public function productUpdated(
        Product $product,
        Company $company,
        ?User $causer = null,
        array $changedKeys = [],
    ): void {
        $this->log(
            'tenancy',
            'product.updated',
            'product.updated',
            $product,
            $causer,
            [
                'organisation_id' => $company->organisation_id,
                'company_id' => $company->id,
                'keys' => $changedKeys,
            ],
        );
    }

    public function areaSaved(BrainArea $area, User $causer, bool $isNew): void
    {
        $event = $isNew ? 'area.created' : 'area.updated';
        $this->log('tenancy', $event, $event, $area, $causer, ['organisation_id' => $area->organisation_id, 'key' => $area->key]);
    }

    public function principalExpired(Principal $principal): void
    {
        $this->log(
            'keys',
            'principal.expired',
            'principal.expired',
            $principal,
            null,
            ['organisation_id' => $principal->organisation_id],
        );
    }

    /**
     * Settings keys only — never secret values.
     *
     * @param  list<string>  $changedKeys
     */
    public function settingsUpdated(User $user, array $changedKeys, ?string $organisationId = null): void
    {
        $this->log(
            'settings',
            'settings.updated',
            'settings.updated',
            $user,
            $user,
            [
                'organisation_id' => $organisationId,
                'keys' => $changedKeys,
            ],
        );
    }

    public function twoFactorEnabled(User $user, ?string $organisationId = null): void
    {
        $this->log(
            'auth',
            'two_factor.enabled',
            'two_factor.enabled',
            $user,
            $user,
            ['organisation_id' => $organisationId],
        );
    }

    public function twoFactorDisabled(User $user, ?string $organisationId = null): void
    {
        $this->log(
            'auth',
            'two_factor.disabled',
            'two_factor.disabled',
            $user,
            $user,
            ['organisation_id' => $organisationId],
        );
    }

    public function twoFactorReplaced(User $user): void
    {
        $this->logDurably('auth', 'two_factor.replaced', 'Authenticator app replaced', $user, subject: $user);
    }

    /**
     * Logged when a brain write proposal is opened (#54). Never include body/secrets.
     *
     * @param  array<string, mixed>  $properties
     */
    public function proposalOpened(Model $subject, ?User $causer, array $properties): void
    {
        $this->log('brain', 'proposal.opened', 'proposal.opened', $subject, $causer, $properties);
    }

    /**
     * A gap report was filed or a reviewer or a source sync moved it towards resolution.
     *
     * @param  'reported'|'dismissed'|'converted'|'archive'|'answer_only'|'linked_pr'|'linked_pr_merged'|'linked_pr_closed'  $event
     * @param  array<string, mixed>  $properties
     */
    public function gapReport(string $event, Model $subject, ?User $causer, array $properties): void
    {
        $this->log('brain', 'gap.'.$event, 'gap.'.$event, $subject, $causer, $properties);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function proposalAccepted(Model $subject, ?User $causer, array $properties): void
    {
        $this->log('brain', 'proposal.accepted', 'proposal.accepted', $subject, $causer, $properties);
    }

    /** A file became a native proposal. The file name and text stay out of the log. */
    public function documentUploaded(Proposal $proposal, User $causer, string $format, int $bytes): void
    {
        $this->log('brain', 'document.uploaded', 'document.uploaded', $proposal, $causer, [
            'organisation_id' => $proposal->organisation_id,
            'proposal_id' => $proposal->id,
            'format' => $format,
            'bytes' => $bytes,
        ]);
    }

    /** A file was refused before anything was stored, with the reason shown to the person. */
    public function documentUploadRejected(PerimeterData $perimeter, User $causer, string $format, int $bytes, DocumentUploadRejectionEnum $reason): void
    {
        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
        $this->log('brain', 'document.upload_rejected', 'document.upload_rejected', null, $causer, [
            'organisation_id' => $organisationId,
            'format' => Str::limit($format, 16, ''),
            'bytes' => $bytes,
            'reason' => $reason->value,
        ]);
    }

    public function proposalPublishedDirectly(Proposal $proposal, ItemRevision $revision, ApiKey|User $actor): void
    {
        activity('brain')->event('proposal.published_directly')->performedOn($proposal)->causedBy($actor)
            ->withProperties([
                'organisation_id' => $proposal->organisation_id,
                'proposal_id' => $proposal->id,
                'source_id' => $proposal->source_id,
                'revision_id' => $proposal->item_revision_id,
                'publication_method' => 'direct',
                'type' => $revision->getRawOriginal('type'),
                'trust' => $revision->getRawOriginal('trust_level'),
                'severity' => $revision->getRawOriginal('severity'),
                'api_key_id' => $proposal->api_key_id,
                'client_kind' => $proposal->getRawOriginal('client_kind'),
                'oauth_client_id' => $proposal->getRawOriginal('oauth_client_id'),
            ])->log('proposal.published_directly');
    }

    /** Records a refused authority change without retaining any proposed content. */
    public function proposalAuthorityRefused(string $organisationId, string $principalId, ?ApiKey $key, ?User $actor = null): void
    {
        $this->logDurably('auth', 'proposal.authority_refused', 'proposal.authority_refused', $actor, [
            'organisation_id' => $organisationId,
            'principal_id' => $principalId,
            'api_key_id' => $key?->id,
        ], $key);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function proposalRejected(Model $subject, ?User $causer, array $properties): void
    {
        $this->log('brain', 'proposal.rejected', 'proposal.rejected', $subject, $causer, $properties);
    }
}
