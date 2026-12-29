<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A gap, contradiction, unclear or outdated entry an agent (or person) reported (#229). It never
 * changes the brain: an owner dismisses it or turns it into a proposal.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string|null $company_id
 * @property string|null $product_id
 * @property ScopeTypeEnum $scope_type
 * @property string $scope_id
 * @property GapReportKindEnum $kind
 * @property GapReportStatusEnum $status
 * @property string $summary
 * @property string|null $question
 * @property list<array{item: string, stable_key: string, path: string, title: string, anchor: string|null}>|null $related
 * @property string $reported_by_principal_id
 * @property string|null $api_key_id
 * @property string|null $idempotency_key
 * @property string|null $idempotency_fingerprint
 * @property int|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property string|null $proposal_id
 * @property array{reason?: string, duplicate_of?: string, answer?: string, pr_url?: string, citation_item_ids?: list<string>, reply_audience?: array{scope_type: string, scope_id: string, visibility: string}}|null $resolution
 * @property string|null $resolution_source_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Principal|null $reporter
 * @property-read Source|null $resolutionSource
 * @property-read bool $resolution_source_exists
 */
#[Hidden(['resolution', 'resolution_source_id'])]
#[Fillable([
    'organisation_id',
    'company_id',
    'product_id',
    'scope_type',
    'scope_id',
    'kind',
    'status',
    'summary',
    'question',
    'related',
    'reported_by_principal_id',
    'api_key_id',
    'idempotency_key',
    'idempotency_fingerprint',
    'decided_by_user_id',
    'decided_at',
    'proposal_id',
])]
class GapReport extends Model
{
    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope_type' => ScopeTypeEnum::class,
            'kind' => GapReportKindEnum::class,
            'status' => GapReportStatusEnum::class,
            'related' => 'array',
            'decided_at' => 'datetime',
            'resolution' => 'encrypted:array',
        ];
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(Principal::class, 'reported_by_principal_id');
    }

    /** @return BelongsTo<Source, $this> */
    public function resolutionSource(): BelongsTo
    {
        return $this->belongsTo(Source::class, 'resolution_source_id');
    }
}
