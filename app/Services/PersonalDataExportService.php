<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\GapReport;
use App\Models\Principal;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use DateTimeInterface;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Qiick\Access\Export\AccessExporter;
use Qiick\AiConversations\Export\ConversationExporterService;
use Qiick\McpOAuth\Export\McpOAuthExporter;
use Qiick\Settings\Export\SettingsExporter;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Instituta's export orchestrator (fleet F37, GDPR Art. 15 access and Art. 20 portability): the
 * read-only twin of DeleteUserAction.
 *
 * The product and OAuth package name the stores they own. Each store is marked
 * `provided` (portable) or `observed` (access only), and a row may override the basis.
 *
 * A person is one user with one principal per organisation: every organisation is included, and in
 * each one what the person's principals (and the agents they own) created is exported in full.
 * Records of other people the person only acted on (a gap report they decided, a key they created
 * for someone else, an activity entry about them) are references: which record, what, when.
 *
 * Fail closed: any store that throws aborts the whole export and nothing is audited, so a partial
 * document is never handed out as complete. Nothing is written but the audit entry and the cache
 * is never read. Secrets the person set are presence rows (`value: null, secret: true`); internal
 * digests (API key hashes, reset tokens, session ids and payloads, passkey credentials) are left out.
 *
 * @phpstan-type ExportRow array<string, mixed>
 * @phpstan-type ExportStore array{basis: 'provided'|'observed', rows: iterable<ExportRow>}
 * @phpstan-type ExportDocument array{product: string, exported_at: string, packages: array<string, array<string, ExportStore>>}
 */
final class PersonalDataExportService
{
    private const string PROVIDED = 'provided';

    private const string OBSERVED = 'observed';

    public function __construct(
        private ConversationExporterService $aiConversationExport,
        private ActivityEventLoggerService $activityEvents,
        private NotifyOrganisationUsersService $notifications,
    ) {}

    /**
     * The whole document, audited once: who asked and through which surface, never the content.
     *
     * @param  'profile'|'cli'  $surface
     * @return resource A private temporary stream, rewound and owned by the caller.
     *
     * @side-effect Writes one `personal_data.exported` activity entry once the document is complete.
     */
    public function export(User $user, string $surface, ?User $requestedBy = null)
    {
        $output = tmpfile();
        if ($output === false) {
            throw new RuntimeException('Could not stage the personal data export.');
        }

        try {
            app(JsonExportService::class)->write($output, $this->document($user));
            rewind($output);
            $this->activityEvents->log('auth', 'personal_data.exported', 'Personal data exported', $user, $requestedBy, ['surface' => $surface]);

            return $output;
        } catch (Throwable $exception) {
            fclose($output);

            throw $exception;
        }
    }

    /**
     * @return ExportDocument
     */
    private function document(User $user): array
    {
        // Every column, whatever the caller loaded.
        $user = User::query()->whereKey($user->getKey())->firstOrFail();

        return [
            'product' => 'instituta',
            'exported_at' => now()->utc()->toRfc3339String(),
            'packages' => [
                'instituta' => $this->productData($user),
                'qiick/laravel-mcp-oauth' => app(McpOAuthExporter::class)->export((string) $user->id, $user->public_id),
                'qiick/laravel-settings' => app(SettingsExporter::class)->export((string) $user->id, $user->public_id),
            ],
        ];
    }

    /**
     * @return array<string, ExportStore>
     */
    private function productData(User $user): array
    {
        $personPrincipalIds = DB::table('principals')->where('user_id', $user->id)->select('id');
        $principalIds = DB::table('principals')
            ->whereIn('id', $personPrincipalIds)
            ->orWhereIn('owner_principal_id', $personPrincipalIds)
            ->select('id');
        $apiKeyIds = DB::table('api_keys')->whereIn('owner_principal_id', $principalIds)->select('id');

        return [
            'users' => $this->store(self::OBSERVED, $this->userRows($user)),
            'sessions' => $this->store(self::OBSERVED, DB::table('sessions')->where('user_id', $user->id)->select('id', 'ip_address', 'user_agent', 'last_activity')->lazyById()
                ->map(fn (object $session): array => [
                    'ip_address' => $session->ip_address,
                    'user_agent' => $session->user_agent,
                    'last_activity_at' => $this->instant(Carbon::createFromTimestampUTC((int) $session->last_activity)),
                ])),
            // The token is a digest: only that a reset is pending.
            'password_reset_tokens' => $this->store(self::OBSERVED, DB::table('password_reset_tokens')->where('email', $user->email)->select('created_at')->orderBy('email')->lazy()
                ->map(fn (object $token): array => ['created_at' => $this->instant($token->created_at)])),
            // The credential is the authenticator's key material: the name and the stamps only.
            'passkeys' => $this->store(self::PROVIDED, DB::table('passkeys')->where('user_id', $user->id)->select('id', 'name', 'created_at', 'last_used_at')->lazyById()
                ->map(fn (object $passkey): array => [
                    'name' => $passkey->name,
                    'created_at' => $this->instant($passkey->created_at),
                    'last_used_at' => $this->instant($passkey->last_used_at),
                ])),
            // The address and keys of a phone let someone send to it: the name and the stamps only.
            'web_push_subscriptions' => $this->store(self::PROVIDED, DB::table('web_push_subscriptions')->where('user_id', $user->id)
                ->select('id', 'label', 'created_at', 'last_success_at')->lazyById()
                ->map(fn (object $phone): array => [
                    'label' => $phone->label,
                    'created_at' => $this->instant($phone->created_at),
                    'last_success_at' => $this->instant($phone->last_success_at),
                ])),
            'notifications' => $this->store(self::OBSERVED, DB::table('notifications')->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)->select('id', 'data', 'type', 'read_at', 'created_at')->lazyById()
                ->map(function (object $notification) use ($user): array {
                    $payload = json_decode((string) $notification->data, true);

                    return [
                        'type' => class_basename((string) $notification->type),
                        'data' => json_encode(
                            $this->notifications->visiblePayload($user, is_array($payload) ? $payload : []),
                            JSON_THROW_ON_ERROR,
                        ),
                        'read_at' => $this->instant($notification->read_at),
                        'created_at' => $this->instant($notification->created_at),
                    ];
                })),
            'roles' => $this->store(self::OBSERVED, DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', $user->getMorphClass())->where('model_has_roles.model_id', $user->id)
                ->orderBy('model_has_roles.organisation_id')->orderBy('roles.name')
                ->orderBy('roles.id')->select('model_has_roles.organisation_id', 'roles.name')->lazy()
                ->map(fn (object $role): array => ['organisation_id' => $role->organisation_id, 'role' => $role->name])),
            'user_group_user' => $this->store(self::OBSERVED, DB::table('user_group_user')->join('user_groups', 'user_groups.id', '=', 'user_group_user.user_group_id')
                ->where('user_group_user.user_id', $user->id)->orderBy('user_groups.name')
                ->orderBy('user_groups.id')->select('user_groups.organisation_id', 'user_groups.name', 'user_group_user.created_at')->lazy()
                ->map(fn (object $membership): array => ['organisation_id' => $membership->organisation_id, 'group' => $membership->name, 'created_at' => $this->instant($membership->created_at)])),
            'principals' => $this->store(self::OBSERVED, DB::table('principals')->whereIn('id', $principalIds)->lazyById()
                ->map(fn (object $principal): array => [
                    'id' => $principal->id,
                    'organisation_id' => $principal->organisation_id,
                    'type' => $principal->type === 'user' ? 'person' : $principal->type,
                    'owner_principal_id' => $principal->owner_principal_id,
                    'name' => $principal->name,
                    'expires_at' => $this->instant($principal->expires_at),
                    'deactivated_at' => $this->instant($principal->deactivated_at),
                    'created_at' => $this->instant($principal->created_at),
                ])),
            'grants' => app(AccessExporter::class)->export((string) $user->id, $user->public_id)['resource_grants'],
            // The key itself is never stored; its hash and the previous one are digests and stay out.
            'api_keys' => $this->store(self::OBSERVED, DB::table('api_keys')->whereIn('id', $apiKeyIds)->lazyById()
                ->map(fn (object $key): array => [
                    'basis' => self::PROVIDED,
                    'id' => $key->id,
                    'owner_principal_id' => $key->owner_principal_id,
                    'name' => $key->name,
                    'key_prefix' => $key->key_prefix,
                    'scope_type' => $key->scope_type,
                    'scope_id' => $key->scope_id,
                    'role' => $key->role,
                    'max_visibility' => $key->max_visibility,
                    'areas' => $key->areas,
                    'path_prefixes' => $key->path_prefixes,
                    'scopes' => $key->scopes,
                    'ip_allowlist' => $key->ip_allowlist,
                    'expires_at' => $this->instant($key->expires_at),
                    'last_used_at' => $this->instant($key->last_used_at),
                    'last_used_ip' => $key->last_used_ip,
                    'revoked_at' => $this->instant($key->revoked_at),
                    'created_at' => $this->instant($key->created_at),
                ])->concat(
                    // Keys the person issued for someone else's principal.
                    $this->references(DB::table('api_keys')->join('principals', 'principals.id', '=', 'api_keys.owner_principal_id')
                        ->where('api_keys.created_by', $user->id)->whereNotIn('api_keys.id', $apiKeyIds)
                        ->select('api_keys.id', 'principals.organisation_id', 'api_keys.created_at as at')->lazyById(column: 'api_keys.id', alias: 'id'), 'api_keys', 'created'),
                )),
            'proposals' => $this->store(self::PROVIDED, DB::table('proposals')->whereIn('proposed_by_principal_id', $principalIds)->lazyById()
                ->map(fn (object $proposal): array => [
                    'id' => $proposal->id,
                    'organisation_id' => $proposal->organisation_id,
                    'scope_type' => $proposal->scope_type,
                    'scope_id' => $proposal->scope_id,
                    'action' => $proposal->action,
                    'status' => $proposal->status,
                    'title' => $proposal->title,
                    'path' => $proposal->path,
                    'area' => $proposal->area,
                    'body' => $proposal->body,
                    'frontmatter_changes' => $proposal->frontmatter_changes,
                    'decision_note' => $proposal->decision_note,
                    'remote_pr_url' => $proposal->remote_pr_url,
                    'created_at' => $this->instant($proposal->created_at),
                    'updated_at' => $this->instant($proposal->updated_at),
                ])),
            'agent_lessons' => $this->store(self::PROVIDED, DB::table('agent_lessons')
                ->join('proposals', fn ($join) => $join->on('proposals.id', '=', 'agent_lessons.proposal_id')
                    ->on('proposals.organisation_id', '=', 'agent_lessons.organisation_id'))
                ->whereIn('proposals.proposed_by_principal_id', $principalIds)
                ->select([
                    'agent_lessons.id', 'agent_lessons.organisation_id', 'agent_lessons.product_id', 'agent_lessons.proposal_id',
                    'agent_lessons.activity_type', 'agent_lessons.outcome_kind', 'agent_lessons.situation',
                    'agent_lessons.what_happened', 'agent_lessons.takeaway',
                    'agent_lessons.expires_at', 'agent_lessons.draft_signal',
                ])->lazyById(column: 'agent_lessons.id', alias: 'id')->map(fn (object $lesson): array => [
                    ...((array) $lesson),
                    'expires_at' => $this->instant($lesson->expires_at),
                ])),
            'agent_lesson_reviews' => $this->store(self::PROVIDED, DB::table('agent_lessons')
                ->whereIn('approved_by_principal_id', $principalIds)
                ->select('id', 'proposal_id', 'approved_at', 'approval_reason')->lazyById()
                ->map(fn (object $review): array => [
                    ...((array) $review),
                    'approved_at' => $this->instant($review->approved_at),
                ])),
            'agent_lesson_endings' => $this->store(self::PROVIDED, DB::table('agent_lesson_endings')
                ->whereIn('ended_by_principal_id', $principalIds)->select('lesson_id', 'ending', 'ended_at', 'note')->lazyById(column: 'lesson_id')
                ->map(fn (object $ending): array => [
                    ...((array) $ending),
                    'ended_at' => $this->instant($ending->ended_at),
                ])),
            'item_revisions' => $this->store(self::PROVIDED, $this->revisionContributions($principalIds)),
            'gap_reports' => $this->store(self::PROVIDED, GapReport::query()->whereIn('reported_by_principal_id', $principalIds)->lazyById()
                ->map(fn (GapReport $report): array => [
                    'id' => $report->id,
                    'organisation_id' => $report->organisation_id,
                    'scope_type' => $report->scope_type->value,
                    'scope_id' => $report->scope_id,
                    'kind' => $report->kind->value,
                    'status' => $report->status->value,
                    'summary' => $report->summary,
                    'question' => $report->question,
                    'answer' => app(GapReplyAudienceService::class)->answerForReporter($report),
                    'decided_at' => $this->instant($report->decided_at),
                    'created_at' => $this->instant($report->created_at),
                ])->concat(
                    // Someone else's report the person decided: a reference, not the report.
                    $this->references(DB::table('gap_reports')
                        ->where('decided_by_user_id', $user->id)->whereNotIn('reported_by_principal_id', $principalIds)
                        ->select('id', 'organisation_id', 'decided_at as at')->lazyById(), 'gap_reports', 'decided')->map(fn (array $row): array => ['basis' => self::OBSERVED, ...$row]),
                )),
            // What the person's agents recorded for a gap. The gap itself stays with its reporter.
            'gap_triages' => $this->store(self::PROVIDED, DB::table('gap_triages')->whereIn('principal_id', $principalIds)
                ->lazyById()
                ->map(fn (object $triage): array => [
                    'id' => $triage->id,
                    'organisation_id' => $triage->organisation_id,
                    'gap_report_id' => $triage->gap_report_id,
                    'outcome' => $triage->outcome,
                    'missing' => $triage->missing,
                    'could_answer_role' => $triage->could_answer_role,
                    'proposal_id' => $triage->proposal_id,
                    'created_at' => $this->instant($triage->created_at),
                    'updated_at' => $this->instant($triage->updated_at),
                ])),
            'proposal_citations' => $this->store(self::PROVIDED, DB::table('proposal_citations')
                ->join('proposals', 'proposals.id', '=', 'proposal_citations.proposal_id')
                ->whereIn('proposals.proposed_by_principal_id', $principalIds)
                ->select([
                    'proposal_citations.id', 'proposal_citations.organisation_id', 'proposal_citations.proposal_id',
                    'proposal_citations.item_id', 'proposal_citations.anchor', 'proposal_citations.quote',
                ])->lazyById(column: 'proposal_citations.id', alias: 'id')->map(fn (object $citation): array => (array) $citation)),
            // The choices an agent prepared for the person or they selected themselves, with their notes and what became of them.
            'review_decision_sets' => $this->store(self::PROVIDED, ReviewDecisionSet::query()->where('user_id', $user->id)
                ->lazyById()
                ->map(fn (ReviewDecisionSet $set): array => [
                    'id' => $set->id,
                    'organisation_id' => $set->organisation_id,
                    'purpose' => $set->purpose->value,
                    'state' => $set->state->value,
                    'is_prepared_in_browser' => $set->is_prepared_in_browser,
                    'expires_at' => $this->instant($set->expires_at),
                    'confirmed_at' => $this->instant($set->confirmed_at),
                    'confirmation' => $set->confirmation,
                    // The kind of an admin change only: its details can name someone else and live for 30 minutes.
                    'entries' => DB::table('review_decision_entries')->where('review_decision_set_id', $set->id)->orderBy('position')
                        ->select('id', 'proposal_id', 'gap_report_id', 'kind', 'decision', 'note', 'result')
                        ->orderBy('id')->lazy()->map(fn (object $entry): array => (array) $entry)->values(),
                ])),
            'context_freezes' => $this->store(self::PROVIDED, DB::table('context_freezes')->whereIn('frozen_by_principal_id', $principalIds)->select('id', 'organisation_id', 'reason', 'frozen_at', 'lifted_at')->lazyById()
                ->map(fn (object $freeze): array => [
                    'id' => $freeze->id,
                    'organisation_id' => $freeze->organisation_id,
                    'reason' => $freeze->reason,
                    'frozen_at' => $this->instant($freeze->frozen_at),
                    'lifted_at' => $this->instant($freeze->lifted_at),
                ])),
            'agent_sessions' => $this->store(self::OBSERVED, DB::table('agent_sessions')->whereIn('api_key_id', $apiKeyIds)
                ->select('id', 'scope_type', 'scope_id', 'context_product_id', 'context_activity_type', 'started_at', 'invalidated_at')->lazyById()
                ->map(fn (object $session): array => [
                    'scope_type' => $session->scope_type,
                    'scope_id' => $session->scope_id,
                    'context_product_id' => $session->context_product_id,
                    'context_activity_type' => $session->context_activity_type,
                    'started_at' => $this->instant($session->started_at),
                    'invalidated_at' => $this->instant($session->invalidated_at),
                ])),
            // What the person's principals and keys asked the brain: the call, never the answer.
            'contract_calls' => $this->store(self::OBSERVED, DB::table('contract_calls')
                ->where(fn ($query) => $query->whereIn('principal_id', $principalIds)->orWhereIn('api_key_id', $apiKeyIds))
                ->select([
                    'id', 'principal_id', 'api_key_id', 'organisation_id', 'tool_or_endpoint', 'scope_type', 'scope_id',
                    'token_estimate', 'response_token_estimate', 'response_omitted_count', 'response_repeated_items',
                    'response_has_session', 'response_release', 'client_type', 'activity_type', 'called_at',
                ])->lazyById()
                ->map(fn (object $call): array => [
                    'principal_id' => $call->principal_id,
                    'api_key_id' => $call->api_key_id,
                    'organisation_id' => $call->organisation_id,
                    'tool_or_endpoint' => $call->tool_or_endpoint,
                    'scope_type' => $call->scope_type,
                    'scope_id' => $call->scope_id,
                    'token_estimate' => $call->token_estimate === null ? null : (int) $call->token_estimate,
                    'response_token_estimate' => $call->response_token_estimate === null ? null : (int) $call->response_token_estimate,
                    'response_omitted_count' => $call->response_omitted_count === null ? null : (int) $call->response_omitted_count,
                    'response_repeated_items' => $call->response_repeated_items === null ? null : (int) $call->response_repeated_items,
                    'response_has_session' => $call->response_has_session === null ? null : (bool) $call->response_has_session,
                    'response_release' => $call->response_release,
                    'client_type' => $call->client_type,
                    'activity_type' => $call->activity_type,
                    'called_at' => $this->instant($call->called_at),
                ])),
            'activity_log' => $this->store(self::OBSERVED, $this->activityRows($user, $principalIds, $apiKeyIds)),
            ...$this->aiConversationExport->export($user),
        ];
    }

    /**
     * A revision can contain contributions from other people. Export the recorded revision
     * reference and exactly the proposal content attributed to the subject.
     *
     * @return LazyCollection<int, covariant ExportRow>
     */
    private function revisionContributions(Builder $principalIds): LazyCollection
    {
        return DB::table('proposals')->join('item_revisions', 'item_revisions.id', '=', 'proposals.item_revision_id')
            ->whereIn('proposals.proposed_by_principal_id', $principalIds)
            ->whereColumn('proposals.organisation_id', 'item_revisions.organisation_id')
            ->whereColumn('proposals.source_id', 'item_revisions.source_id')
            ->select([
                'item_revisions.id', 'item_revisions.item_id', 'item_revisions.source_id', 'item_revisions.organisation_id',
                'item_revisions.stable_key', 'item_revisions.path', 'item_revisions.created_at', 'proposals.id as proposal_id',
                'proposals.section_anchor', 'proposals.body', 'proposals.frontmatter_changes',
            ])->lazyById(column: 'proposals.id', alias: 'proposal_id')->map(fn (object $revision): array => [
                'id' => $revision->id,
                'item_id' => $revision->item_id,
                'source_id' => $revision->source_id,
                'organisation_id' => $revision->organisation_id,
                'stable_key' => $revision->stable_key,
                'path' => $revision->path,
                'proposal_id' => $revision->proposal_id,
                'section_anchor' => $revision->section_anchor,
                'body' => $revision->body,
                'frontmatter_changes' => $revision->frontmatter_changes,
                'created_at' => $this->instant($revision->created_at),
            ]);
    }

    /**
     * The profile the person set (portable), what Instituta recorded about it, and presence rows
     * for the password and two-factor setup: never their hashes, secrets or recovery codes.
     *
     * @return list<ExportRow>
     */
    private function userRows(User $user): array
    {
        $rows = [
            [
                'basis' => self::PROVIDED,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'username' => $user->username,
                'locale' => $user->locale,
                'timezone' => $user->timezone,
                'notification_sound_enabled' => (bool) $user->getRawOriginal('notification_sound_enabled'),
            ],
            [
                'basis' => self::OBSERVED,
                'public_id' => $user->public_id,
                'is_active' => (bool) $user->getRawOriginal('is_active'),
                'email_verified_at' => $this->instant($user->getRawOriginal('email_verified_at')),
                'email_set_at' => $this->instant($user->getRawOriginal('email_set_at')),
                'username_set_at' => $this->instant($user->getRawOriginal('username_set_at')),
                'last_login_at' => $this->instant($user->getRawOriginal('last_login_at')),
                'last_login_ip' => $user->last_login_ip,
                'two_factor_confirmed_at' => $this->instant($user->getRawOriginal('two_factor_confirmed_at')),
                'created_at' => $this->instant($user->getRawOriginal('created_at')),
                'updated_at' => $this->instant($user->getRawOriginal('updated_at')),
            ],
        ];

        // Presence only: the raw column is checked, never decrypted.
        foreach (['password', 'two_factor_secret', 'two_factor_recovery_codes'] as $secretColumn) {
            if ($user->getRawOriginal($secretColumn) !== null) {
                $rows[] = ['basis' => self::PROVIDED, 'field' => $secretColumn, 'value' => null, 'is_secret' => true];
            }
        }

        return $rows;
    }

    /**
     * What the person did and what was done to their account, as references: the event and the
     * record, never the properties, which can hold other people's data. Failed sign-ins under the
     * person's email or username are anonymous rows whose typed identifier is the only link, so
     * only when and that it failed.
     *
     * @return iterable<ExportRow>
     */
    private function activityRows(User $user, Builder $principalIds, Builder $apiKeyIds): iterable
    {
        $userType = $user->getMorphClass();
        $erasures = app(PendingErasureMaskService::class);
        $startedAt = now();

        $entries = DB::table('activity_log')->useWritePdo()
            ->where(fn ($query) => $query
                ->where(fn ($inner) => $inner->where('causer_type', $userType)->where('causer_id', (string) $user->id))
                ->orWhere(fn ($inner) => $inner->where('subject_type', $userType)->where('subject_id', (string) $user->id))
                ->orWhere(fn ($inner) => $inner->where('subject_type', (new Principal)->getMorphClass())->whereIn('subject_id', $principalIds))
                ->orWhere(fn ($inner) => $inner->where('subject_type', (new ApiKey)->getMorphClass())->whereIn('subject_id', $apiKeyIds)))
            ->lazyById(PendingErasureMaskService::ACTIVITY_BATCH_SIZE)->chunk(PendingErasureMaskService::ACTIVITY_BATCH_SIZE);

        foreach ($entries as $page) {
            $rows = $page->keyBy('id')->all();
            [$masked, , $refreshed] = $erasures->matches($rows, $startedAt);
            foreach ($rows as $id => $activity) {
                $activity = $refreshed[$id] ?? $activity;
                yield [
                    'log_name' => $activity->log_name,
                    'event' => $activity->event,
                    // Another person in the entry can have been deleted, and their name must not go out any more.
                    'description' => isset($masked[$id]) ? $erasures->tombstone() : $activity->description,
                    'subject_type' => $activity->subject_type === null ? null : class_basename((string) $activity->subject_type),
                    'subject_id' => $activity->subject_id === null ? null : (string) $activity->subject_id,
                    'caused_by_you' => $activity->causer_type === $userType && (string) $activity->causer_id === (string) $user->id,
                    'at' => $this->instant($activity->created_at),
                ];
            }
        }

        yield from $this->failedSignIns($user);
    }

    /**
     * Attempts on the person's email and username since each became theirs: earlier ones can belong
     * to somebody else who used the same value.
     *
     * @return Generator<int, ExportRow>
     */
    private function failedSignIns(User $user): Generator
    {
        $identifiers = [];

        foreach (['email', 'username'] as $field) {
            $value = $user->getAttribute($field);
            $boundary = $this->identifierBoundary($user, $field);

            if (is_string($value) && $boundary !== null) {
                $identifiers[] = [
                    'value' => mb_strtolower($value),
                    'hashes' => app(SignInIdentifierService::class)->knownHashes($value),
                    'boundary' => $boundary,
                ];
            }
        }

        if ($identifiers === []) {
            return;
        }

        foreach (DB::table('activity_log')->where('log_name', 'auth')->where('event', 'failed')->whereNull('causer_id')
            ->where('created_at', '>=', min(array_map(static fn (array $identifier): string => $identifier['boundary'][0], $identifiers)))
            ->select(['id', 'properties', 'created_at'])->lazyById() as $activity) {
            $properties = json_decode((string) $activity->properties, true);
            $typed = $properties['identifier'] ?? null;

            // Entries from before the typed value was hashed still hold it.
            $isTheirs = array_any($identifiers, static fn (array $identifier): bool => [$activity->created_at, (int) $activity->id] > $identifier['boundary']
                && (in_array($properties['identifier_hash'] ?? null, $identifier['hashes'], true)
                    || (is_string($typed) && mb_strtolower($typed) === $identifier['value'])));

            if ($isTheirs) {
                yield ['log_name' => 'auth', 'event' => 'failed', 'at' => $this->instant($activity->created_at)];
            }
        }
    }

    /**
     * The point after which attempts on the current email or username concern this person: a stored
     * time and an activity ID, because times have whole seconds. The entry of the change gives the
     * order within its second. Without it, for example after a purge, that whole second is left out.
     *
     * @param  'email'|'username'  $field
     * @return array{string, int}|null null when it is unknown since when the account has the value
     */
    private function identifierBoundary(User $user, string $field): ?array
    {
        $setAt = $user->getRawOriginal("{$field}_set_at");

        if (! is_string($setAt)) {
            return null;
        }

        $since = max($setAt, (string) $user->getRawOriginal('created_at'));

        $entry = DB::table('activity_log')->whereIn('event', ['created', 'updated'])
            ->where('subject_type', $user->getMorphClass())->where('subject_id', (string) $user->id)
            ->whereNotNull("attribute_changes->attributes->{$field}")
            ->orderByDesc('created_at')->orderByDesc('id')->first(['id', 'created_at']);

        // The entry follows the change, and also covers a change by a release without the column.
        return $entry !== null && $entry->created_at >= $since
            ? [(string) $entry->created_at, (int) $entry->id]
            : [$since, PHP_INT_MAX];
    }

    /**
     * @param  LazyCollection<int, stdClass>  $records  each with `id`, `organisation_id` and `at`
     * @return LazyCollection<int, covariant ExportRow>
     */
    private function references(LazyCollection $records, string $type, string $action): LazyCollection
    {
        return $records->map(fn (stdClass $record): array => [
            'type' => $type,
            'id' => (string) $record->id,
            'organisation_id' => $record->organisation_id,
            'action' => $action,
            'at' => $this->instant($record->at),
        ]);
    }

    /**
     * @param  'provided'|'observed'  $basis
     * @param  iterable<ExportRow>  $rows
     * @return ExportStore
     */
    private function store(string $basis, iterable $rows): array
    {
        return ['basis' => $basis, 'rows' => is_array($rows) ? array_values($rows) : $this->reindex($rows)];
    }

    /** @param  iterable<ExportRow>  $rows
     * @return Generator<int, ExportRow>
     */
    private function reindex(iterable $rows): Generator
    {
        foreach ($rows as $row) {
            yield $row;
        }
    }

    /** Stored timestamps are UTC (the app timezone); RFC 3339 UTC out. */
    private function instant(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return ($value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value, 'UTC'))->utc()->toRfc3339String();
    }
}
