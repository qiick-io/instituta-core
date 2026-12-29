<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\McpReviewActorData;
use App\Data\ReviewDecisionData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\GapReportStatusEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\GapReport;
use App\Models\Item;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Mcp\McpReviewAccessService;
use Closure;
use InvalidArgumentException;

/**
 * Keeps replies within the reporter's live grants, including the credential that filed the report.
 *
 * @phpstan-import-type GapCitation from ReviewDecisionData
 */
final readonly class GapReplyAudienceService
{
    public function __construct(
        private BrainRequestScopeService $scopes,
        private BrainPerimeterActorResolverService $actors,
        private NativePublishingPolicyService $publishing,
        private McpReviewAccessService $access,
        private GapDraftPolicyService $drafts,
    ) {}

    /** @param list<GapCitation> $citations */
    public function assertUsable(McpReviewActorData $sender, GapReport $gap, array $citations): void
    {
        $ids = array_values(array_unique(array_map(strtolower(...), array_column($citations, 'item_id'))));
        if ($citations !== [] && count($this->access->visibleItemIds($sender, $ids)) !== count($ids)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'A cited item is not in your perimeter.');
        }

        $canReceive = $this->asReporter($gap, fn (PerimeterData $reporter): bool => $ids === []
            ? $this->covers($reporter, $this->minimumAudience($sender->keyPerimeter))
            : $this->canReadItems($reporter, $ids));
        if ($canReceive !== true) {
            throw new ContractException(ContractErrorCodeEnum::InvalidChange, 'The reporter cannot read this reply. Cite sections the reporter can read when their audience is narrower.');
        }

        foreach ($citations as $citation) {
            $this->drafts->checkedSection($citation);
        }
    }

    /** @return array{scope_type: string, scope_id: string, visibility: string, role: string}|null */
    public function recipient(GapReport $gap): ?array
    {
        return $this->asReporter($gap, fn (PerimeterData $perimeter): array => [
            ...$this->minimumAudience($perimeter), 'role' => $perimeter->role->value,
        ]);
    }

    /** @return array{scope_type: string, scope_id: string, visibility: string} */
    public function minimumAudience(PerimeterData $perimeter): array
    {
        return ['scope_type' => $perimeter->scopeType->value, 'scope_id' => $perimeter->scopeId, 'visibility' => $perimeter->maxVisibility->value];
    }

    /** Recheck citations and the disclosure ceiling before returning a stored reply. */
    public function answerFor(GapReport $gap, PerimeterData $reader): ?string
    {
        if ($reader->principalId !== $gap->reported_by_principal_id || $gap->status !== GapReportStatusEnum::Answered || ! isset($gap->resolution['answer'])) {
            return null;
        }

        $canRead = fn (PerimeterData $perimeter): bool => $this->canReadReply($gap, $perimeter);

        return $canRead($reader) && $this->asReporter($gap, $canRead) === true ? $gap->resolution['answer'] : null;
    }

    /** The export has already restricted its rows to the reporter's principals. */
    public function answerForReporter(GapReport $gap): ?string
    {
        if ($gap->status !== GapReportStatusEnum::Answered || ! isset($gap->resolution['answer'])) {
            return null;
        }

        return $this->asReporter($gap, fn (PerimeterData $perimeter): ?string => $this->canReadReply($gap, $perimeter) ? $gap->resolution['answer'] ?? null : null);
    }

    private function canReadReply(GapReport $gap, PerimeterData $perimeter): bool
    {
        $ids = $gap->resolution['citation_item_ids'] ?? [];

        return $ids === [] ? $this->covers($perimeter, $gap->resolution['reply_audience'] ?? []) : $this->canReadItems($perimeter, $ids);
    }

    /** @param list<string> $ids */
    private function canReadItems(PerimeterData $perimeter, array $ids): bool
    {
        $visible = Item::query()->withinPerimeter($perimeter)->whereKey($ids)->count();

        return $visible === count($ids)
            && app(AgentLessonCaseService::class)->hiddenItemIds($perimeter, $ids) === [];
    }

    /** @param array{scope_type?: string, scope_id?: string, visibility?: string} $minimum */
    private function covers(PerimeterData $reader, array $minimum): bool
    {
        return $reader->role === RoleEnum::Owner && ! $reader->isLimited()
            && $reader->scopeType->value === ($minimum['scope_type'] ?? null) && $reader->scopeId === ($minimum['scope_id'] ?? null)
            && in_array($minimum['visibility'] ?? null, [...array_column($reader->maxVisibility->widerLevels(), 'value'), $reader->maxVisibility->value], true);
    }

    /**
     * @template TResult
     *
     * @param  Closure(PerimeterData): TResult  $read
     * @return TResult|null
     */
    private function asReporter(GapReport $gap, Closure $read): mixed
    {
        if ($gap->api_key_id !== null) {
            $key = ApiKey::query()->useWritePdo()->where('organisation_id', $gap->organisation_id)
                ->where('owner_principal_id', $gap->reported_by_principal_id)->find($gap->api_key_id);
            if ($key === null || ! $key->hasScope(ApiKeyScopeEnum::BrainRead)) {
                return null;
            }

            try {
                $perimeter = $this->scopes->fromApiKey($key);
                $binding = $this->publishing->binding($key);
            } catch (InvalidArgumentException|ContractException) {
                return null;
            }

            $principal = $key->principal;
            $live = $principal === null ? null : $this->scopes->forScope($principal, $perimeter->scopeType, $perimeter->scopeId);
            if ($live === null) {
                return null;
            }
            $perimeter = new PerimeterData(
                $perimeter->principalId, $perimeter->principalType, $perimeter->scopeType, $perimeter->scopeId,
                $live->role === RoleEnum::Owner ? $perimeter->role : $live->role,
                in_array($live->maxVisibility, $perimeter->maxVisibility->widerLevels(), true) ? $live->maxVisibility : $perimeter->maxVisibility,
                $perimeter->pathPrefixes ?: $live->pathPrefixes, $perimeter->areas ?: $live->areas, $perimeter->credentialId,
            );

            return $this->actors->forConsoleCredential($key, static fn () => $read($perimeter), $binding);
        }

        $principal = $gap->reporter()->active()->first();
        $person = $principal?->user;
        $perimeter = $principal === null ? null : $this->scopes->forScope($principal, $gap->scope_type, $gap->scope_id);

        return $person?->is_active === true && $perimeter !== null
            ? $this->actors->forRecipient($person, static fn () => $read($perimeter))
            : null;
    }
}
