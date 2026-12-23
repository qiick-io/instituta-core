<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ErasureRequestStatusEnum;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The erasure of one person, from their request until the last of their activity is scrubbed. The
 * subject is encrypted and holds what finds their entries after the account is gone. It is cleared
 * when the request closes: what stays is the case ID, the dates and the counts.
 *
 * @property string $id
 * @property string $mode
 * @property string|null $organisation_id
 * @property ErasureRequestStatusEnum $status
 * @property array<string, array{status: 'pending'|'done', last_id: int, anonymised: int, held_until: string|null}> $steps
 * @property array{user_id: string, user_public_id: string, public_ids: list<string>, identifiers: list<string>}|null $subject
 * @property int $attempts
 * @property string|null $last_error_code
 * @property Carbon $requested_at
 * @property Carbon|null $resume_after
 * @property Carbon|null $completed_at
 */
final class ErasureRequest extends Model
{
    use HasUuids;

    protected $guarded = ['*'];

    /**
     * Null when no current or previous application key opens it, or when the request is closed.
     *
     * @return array{user_id: string, user_public_id: string, public_ids: list<string>, identifiers: list<string>}|null
     */
    public function readableSubject(): ?array
    {
        return rescue(fn (): ?array => $this->subject, report: false);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ErasureRequestStatusEnum::class,
            'steps' => 'array',
            'subject' => 'encrypted:array',
            'requested_at' => 'datetime',
            'resume_after' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
