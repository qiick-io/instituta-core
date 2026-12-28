<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\DocumentReplacementData;
use App\Data\ProposeBrainChangeData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\DocumentUploadRejectionEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Exceptions\DocumentUploadRejectedException;
use App\Models\Proposal;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\NativeProposalIntakeService;
use App\Services\PerimeterScopeColumnsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns one uploaded Markdown or text file into a native create or replacement (#338). Only the
 * normalised text is kept: it goes through the same screening, publishing rule and review as any
 * native proposal, and the uploaded bytes are deleted before the request ends, whatever the outcome.
 * File text is untrusted data: it is stored as Evidence only content and never read as instructions.
 *
 * Each file is one `connector_deliveries` row in the managed upload channel of the scope's native store,
 * keyed by the browser's request ID: a retry of a saved file replays its proposal instead of opening another.
 */
final readonly class UploadNativeDocumentAction
{
    /** Raw bytes accepted: room for 64 KiB of text even with Windows line ends, so the limit that counts is the text. */
    public const int MAX_FILE_BYTES = 2 * NativeProposalIntakeService::MAX_BODY_BYTES + 3;

    /** Enforced by the web drop zone; the route's rate limit bounds what a script can send. */
    public const int MAX_FILES_PER_DROP = 10;

    public const array EXTENSIONS = ['md', 'markdown', 'txt'];

    /** Formats a person's own AI reads and saves as text over MCP until the app extracts them itself. */
    public const array EXTRACT_WITH_AI = ['pdf', 'docx', 'doc', 'pptx', 'xlsx', 'odt', 'rtf'];

    /** Bumped when the text normalisation changes, so revisions show which ones a newer version could redo. */
    public const int EXTRACTOR_VERSION = 1;

    /** Version of the provenance envelope stored on the proposal and its revision. */
    public const int INGEST_SCHEMA = 1;

    private const string FOLDER = 'uploads';

    /** A claim older than this was abandoned by a stopped request and can be taken over. */
    private const int CLAIM_LEASE_SECONDS = 300;

    /** How long a delivery row and its request key are kept for retries. Nothing else is stored in it. */
    private const int DELIVERY_RETENTION_DAYS = 30;

    private const int MAX_SLUG_LENGTH = 100;

    public function __construct(
        private ProposeBrainChangeAction $propose,
        private ActivityEventLoggerService $activity,
    ) {}

    /**
     * @param  string  $requestId  The browser's UUID for this file, reused on every retry of it.
     * @param  string  $scopeId  The scope the page showed; a switch in another tab must not move the file.
     */
    public function execute(PerimeterData $perimeter, User $actor, UploadedFile $file, string $requestId, string $scopeId, ?DocumentReplacementData $replacement = null): Proposal
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $format = in_array($extension, [...self::EXTENSIONS, ...self::EXTRACT_WITH_AI], true) ? $extension : 'other';
        $bytes = (int) $file->getSize();
        $deliveryId = null;
        $claimToken = null;

        try {
            if ($scopeId !== $perimeter->scopeId) {
                throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::ScopeChanged);
            }
            // A replay returns proposal details, so it needs the same right to propose as a new upload.
            if ($perimeter->role === RoleEnum::Guest) {
                throw new ContractException(ContractErrorCodeEnum::GuestRefused, 'Guests cannot propose changes.');
            }

            $markdown = $this->text($file, $extension, $bytes);
            $title = $replacement->title ?? $this->title($file->getClientOriginalName());
            $path = $replacement->path ?? self::FOLDER.'/'.$this->slug($title).'.md';
            $fingerprint = $this->fingerprint($perimeter, $markdown, $title, $path, $replacement);
            ['id' => $deliveryId, 'token' => $claimToken, 'replay' => $replay] = $this->claim($perimeter, $requestId, $fingerprint);
            if ($replay !== null) {
                return $replay;
            }

            $proposal = $this->propose->execute($perimeter, null, new ProposeBrainChangeData(
                action: $replacement === null ? ProposalActionEnum::Create : ProposalActionEnum::Update,
                stableKey: $replacement->stableKey ?? '',
                title: $title,
                path: $path,
                area: null,
                body: $markdown,
                sourceId: $replacement?->sourceId,
                baseContentHash: $replacement?->baseContentHash,
                target: 'native',
                baseRevisionId: $replacement?->baseRevisionId,
                ingestMetadata: [
                    'schema' => self::INGEST_SCHEMA, 'delivery_id' => $deliveryId, 'format' => $format, 'bytes' => $bytes,
                    'extractor' => 'native-text', 'extractor_version' => self::EXTRACTOR_VERSION, 'input_hash' => $fingerprint,
                ],
            ), 'web', $actor, prepareResult: function (Proposal $proposal) use ($perimeter, $replacement, $deliveryId, $claimToken): Proposal {
                // Inside the proposal's transaction and publication lock: the result commits with the delivery, or neither does.
                if ($replacement === null && $this->isAlreadyWaiting($perimeter, $proposal)) {
                    throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::AlreadyWaiting);
                }
                $outcome = $proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied ? 'published' : 'in_review';
                // Another attempt took the lease over: this one must not commit a proposal of its own.
                if (! $this->settle($deliveryId, $claimToken, 'processed', $outcome, $proposal->id)) {
                    throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::InProgress);
                }

                return $proposal;
            });
        } catch (DocumentUploadRejectedException $exception) {
            $this->settle($deliveryId, $claimToken, 'rejected', $exception->reason->value);
            $this->activity->documentUploadRejected($perimeter, $actor, $format, $bytes, $exception->reason);

            throw $exception;
        } catch (Throwable $exception) {
            // A refused or failed attempt frees the request ID, so the same file can be sent again.
            $this->settle($deliveryId, $claimToken, 'failed', 'refused');

            throw $exception;
        } finally {
            // Nothing of the original is kept: the temporary upload goes now, not at the end of the request.
            if (is_file($file->getPathname())) {
                unlink($file->getPathname());
            }
        }

        $this->activity->documentUploaded($proposal, $actor, $format, $bytes);

        return $proposal;
    }

    /**
     * Claims the request ID atomically with the unique delivery key. A saved file returns its proposal,
     * a request still running is refused, and a refused or failed one is taken over by this attempt.
     *
     * While `received`, `outcome_code` holds a random token of the attempt that holds the claim, so only
     * that attempt can settle it, also after another attempt took an expired lease over.
     *
     * @return array{id: string, token: string|null, replay: Proposal|null}
     */
    private function claim(PerimeterData $perimeter, string $requestId, string $fingerprint): array
    {
        [$organisationId, $companyId, $productId] = app(PerimeterScopeColumnsService::class)->columnsFor($perimeter);
        $sourceId = DB::table('sources')->where('organisation_id', $organisationId)->where('company_id', $companyId)
            ->where('product_id', $productId)->where('scope_type', $perimeter->scopeType->value)
            ->where('provider', SourceProviderEnum::Native->value)->where('selection_key', hash('sha256', SourceProviderEnum::Native->value))
            ->value('id');
        if (! is_string($sourceId)) {
            throw new ContractException(ContractErrorCodeEnum::OutOfPerimeter, 'No writable source is available for this destination.');
        }

        $now = now();
        $routeKey = hash('sha256', 'managed-upload:'.$sourceId);
        DB::table('connector_channels')->insertOrIgnore([
            'id' => Str::uuid7()->toString(), 'created_at' => $now, 'updated_at' => $now, 'organisation_id' => $organisationId,
            'source_id' => $sourceId, 'provider' => SourceProviderEnum::Native->value, 'kind' => 'managed_upload', 'state' => 'active',
            'route_key' => $routeKey, 'dedupe_namespace' => $routeKey,
        ]);
        $channelId = (string) DB::table('connector_channels')->where('organisation_id', $organisationId)->where('route_key', $routeKey)->value('id');

        $identity = [
            // Scoped to the person and the scope, so one person's request ID never replays another's file.
            'dedupe_namespace' => hash('sha256', 'upload:'.$perimeter->principalId.':'.$perimeter->scopeType->value.':'.$perimeter->scopeId),
            'delivery_key' => hash('sha256', $requestId),
        ];
        $id = Str::uuid7()->toString();
        $token = Str::random(32);
        $isClaimed = DB::table('connector_deliveries')->insertOrIgnore([
            ...$identity, 'id' => $id, 'channel_id' => $channelId, 'state' => 'received', 'outcome_code' => $token, 'received_at' => $now,
            'purge_after' => $now->copy()->addDays(self::DELIVERY_RETENTION_DAYS), 'created_at' => $now, 'updated_at' => $now,
        ]) === 1;
        if ($isClaimed) {
            return ['id' => $id, 'token' => $token, 'replay' => null];
        }

        $delivery = DB::table('connector_deliveries')->where($identity)->first(['id', 'state', 'proposal_id', 'updated_at']);
        if ($delivery === null) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::InProgress);
        }
        $isLeaseLive = $delivery->state === 'received' && Date::parse((string) $delivery->updated_at)->gt($now->copy()->subSeconds(self::CLAIM_LEASE_SECONDS));
        if ($isLeaseLive) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::InProgress);
        }
        $saved = $delivery->state === 'processed' && is_string($delivery->proposal_id) ? Proposal::query()->find($delivery->proposal_id) : null;
        if ($saved !== null) {
            if (! hash_equals((string) ($saved->ingest_metadata['input_hash'] ?? ''), $fingerprint)) {
                throw new ContractException(ContractErrorCodeEnum::IdempotencyPayloadMismatch, 'This request ID was used for a different file.');
            }
            // The person's access may have changed since the first attempt.
            if (! Proposal::query()->visibleIn($perimeter, [$saved->id])->exists()) {
                throw new ContractException(ContractErrorCodeEnum::NotFound, 'The proposal is no longer available.');
            }

            return ['id' => $delivery->id, 'token' => null, 'replay' => $saved];
        }
        // A refused, failed or abandoned attempt, or a processed one whose proposal is gone, is taken over by this one.
        if (DB::table('connector_deliveries')->where('id', $delivery->id)->where('state', $delivery->state)->where('updated_at', $delivery->updated_at)
            ->update(['state' => 'received', 'outcome_code' => $token, 'proposal_id' => null, 'updated_at' => $now]) !== 1) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::InProgress);
        }

        return ['id' => $delivery->id, 'token' => $token, 'replay' => null];
    }

    /** Deletes upload deliveries past their retention. They hold no content, only the retry key and outcome. */
    public function pruneDeliveries(): int
    {
        return DB::table('connector_deliveries')->where('purge_after', '<', now())
            ->whereIn('channel_id', DB::table('connector_channels')->where('kind', 'managed_upload')->select('id'))->delete();
    }

    /** Settles the claim only while this attempt still holds it. Returns whether it did. */
    private function settle(?string $deliveryId, ?string $token, string $state, string $outcome, ?string $proposalId = null): bool
    {
        return $deliveryId !== null && $token !== null && DB::table('connector_deliveries')
            ->where('id', $deliveryId)->where('state', 'received')->where('outcome_code', $token)->update([
                'state' => $state, 'outcome_code' => $outcome, 'proposal_id' => $proposalId, 'processed_at' => now(), 'updated_at' => now(),
            ]) === 1;
    }

    /** The file's text as Markdown: UTF-8 without a byte order mark, with Unix line ends. */
    private function text(UploadedFile $file, string $extension, int $bytes): string
    {
        if (in_array($extension, self::EXTRACT_WITH_AI, true)) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::ExtractWithAi);
        }
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::UnsupportedType);
        }
        if ($bytes > self::MAX_FILE_BYTES) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::TooLarge);
        }

        $contents = (string) file_get_contents((string) $file->getRealPath());
        $contents = str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::Unreadable);
        }

        $markdown = trim(str_replace(["\r\n", "\r"], "\n", $contents));
        if ($markdown === '') {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::Unreadable);
        }

        try {
            app(NativeProposalIntakeService::class)->assertBodySize($markdown);
        } catch (ContractException) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::TextTooLong);
        }

        return $markdown;
    }

    private function title(string $fileName): string
    {
        $title = trim(Str::limit(pathinfo($fileName, PATHINFO_FILENAME), 200, ''));

        return $title === '' ? 'Document' : $title;
    }

    private function slug(string $title): string
    {
        $slug = trim(Str::limit(Str::slug($title), self::MAX_SLUG_LENGTH, ''), '-');

        return $slug === '' ? 'document' : $slug;
    }

    /** Another open draft of the same file by the same person, checked under the publication lock. */
    private function isAlreadyWaiting(PerimeterData $perimeter, Proposal $proposal): bool
    {
        return Proposal::query()->where('scope_type', $perimeter->scopeType)->where('scope_id', $perimeter->scopeId)
            ->where('proposed_by_principal_id', $perimeter->principalId)->where('action', ProposalActionEnum::Create)
            ->where('status', ProposalStatusEnum::Open)->where('path', $proposal->path)->whereKeyNot($proposal->id)->exists();
    }

    /**
     * Everything the proposal is made of, with its canonical destination, so a request ID replays only the
     * same document to the same place. Keyed, so the stored value cannot confirm a guess of the text.
     */
    private function fingerprint(PerimeterData $perimeter, string $markdown, string $title, string $path, ?DocumentReplacementData $replacement): string
    {
        return hash_hmac('sha256', json_encode([
            $perimeter->scopeType->value, $perimeter->scopeId, $replacement?->sourceId, $replacement?->stableKey,
            $replacement?->baseRevisionId, $replacement?->baseContentHash, $title, $path, $markdown,
        ], JSON_THROW_ON_ERROR), config()->string('app.key'));
    }
}
