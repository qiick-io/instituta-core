<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One admin change over MCP, so a retry finds its result (#796). It never stores a submitted name or value.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $api_key_id
 * @property string|null $idempotency_key
 * @property string|null $idempotency_fingerprint
 * @property string|null $record_id The created client, product or area.
 */
final class McpAdminChange extends Model
{
    use HasUuids;
}
