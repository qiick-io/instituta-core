<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Models\Item;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sources list for the human UI inside the session perimeter.
 */
final class BrainSourcesService
{
    /**
     * Source policy state for REST and MCP. Locations and confirmation fingerprints stay in the web UI.
     *
     * @return list<array{id: string, name: string, maximum_trust_level: string, declared_trust_level: string|null, trust_level: string, allows_personal_data: bool}>
     */
    public function contractState(PerimeterData $perimeter): array
    {
        $trust = app(SourceTrustService::class);

        $sources = app(BrainPerimeterQueryService::class)->restrict(Source::query(), $perimeter)
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'maximum_trust_level', 'last_sync_report', 'trust_level', 'personal_data_consent_id'])
            ->map(static fn (Source $source): array => [
                'id' => $source->id,
                'name' => $source->name,
                ...$trust->state($source),
                'allows_personal_data' => $source->personal_data_consent_id !== null,
            ])->all();

        return array_values($sources);
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     provider: string,
     *     sync_status: string,
     *     last_synced_commit: string|null,
     *     last_synced_at: string|null,
     *     last_sync_report: array<string, mixed>|null,
     *     scope_type: string,
     *     trust_configuration: string|null,
     *     allows_personal_data: bool|null,
     *     personal_data_configuration: string|null,
     *     trust_level: string,
     *     maximum_trust_level: string,
     *     declared_trust_level: string|null
     * }>
     */
    public function list(PerimeterData $perimeter, bool $canManageSourceTrust = false, bool $canManageSourcePersonalData = false): array
    {
        $perimeters = app(BrainPerimeterQueryService::class);
        $trust = app(SourceTrustService::class);
        $canReadReports = $perimeters->allowsUnrestrictedScope($perimeter, BrainResourceRegistryService::READ);
        $directSources = $perimeters->restrict(Source::query(), $perimeter)->select('sources.id');
        $itemSources = Item::query()->withinPerimeter($perimeter)->select('source_id');
        $query = Source::query()->useWritePdo()->select('sources.*')
            ->selectSub(Source::query()->fromSub($directSources, 'direct_sources')->select('direct_sources.id')
                ->whereColumn('direct_sources.id', 'sources.id'), 'authorized_source_id')
            ->where(fn (Builder $sources) => $sources->whereIn('sources.id', $directSources)->orWhereIn('sources.id', $itemSources))
            ->orderBy('name');

        /** @var list<Source> $sources */
        $sources = $query->get()->all();

        $rows = [];
        foreach ($sources as $source) {
            $canReadSource = $source->getAttribute('authorized_source_id') !== null;
            $rows[] = [
                'id' => $source->id,
                'name' => $source->name,
                'provider' => $source->provider->value,
                'sync_status' => $source->sync_status->value,
                'last_synced_commit' => $source->last_synced_commit,
                'last_synced_at' => $source->last_synced_at?->toIso8601String(),
                // The report covers the whole source (counts, skipped paths): not for a perimeter limited to some areas (#334).
                'last_sync_report' => $canReadSource && $canReadReports ? $source->last_sync_report : null,
                'scope_type' => $source->scope_type->value,
                'remote_url' => $canReadSource ? $source->remote_url : null,
                'local_path' => $canReadSource ? $source->local_path : null,
                'ref' => $source->ref,
                'path' => $canReadSource ? $source->path : null,
                'adapter' => $source->adapter->value,
                'default_visibility' => $source->default_visibility->value,
                'is_shared' => $source->is_shared,
                'sync_interval_minutes' => $source->sync_interval_minutes,
                'has_webhook' => $source->webhook_secret !== null,
                'git_credential_id' => $canReadSource ? $source->git_credential_id : null,
                ...$trust->state($source),
                'trust_configuration' => $canReadSource && $canManageSourceTrust ? $source->trustConfigurationFingerprint() : null,
                'allows_personal_data' => $canReadSource ? $source->personal_data_consent_id !== null : null,
                'personal_data_configuration' => $canReadSource && $canManageSourcePersonalData ? $source->personalDataConfigurationFingerprint() : null,
            ];
        }

        return $rows;
    }
}
