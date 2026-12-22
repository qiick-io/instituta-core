<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An account erasure that still has to reach activity under legal hold. The subject is encrypted
 * and holds what the eraser needs to find the rows and the names in them. The record is deleted
 * as soon as no held row is left.
 *
 * @property string $id
 * @property array{user_id: string, user_public_id: string, public_ids: list<string>, identifiers: list<string>} $subject
 */
final class HeldActivityErasure extends Model
{
    use HasUuids;

    protected $fillable = ['subject'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['subject' => 'encrypted:array'];
    }
}
