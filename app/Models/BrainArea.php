<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The display name of an area (#796). Items, key limits and publishing rules refer to the key, which never changes.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $key
 * @property string $name
 */
final class BrainArea extends Model
{
    use HasUuids;

    public const int MAX_NAME_CHARACTERS = 100;
}
