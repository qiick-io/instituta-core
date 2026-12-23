<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Data\BrainGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Services\Authorization\BrainGrantService;

/**
 * Scope and role checks for brain:write proposals (#54, #505).
 *
 * A key may propose only with brain:write and an owner/member role — never guest.
 * There is no install-wide write kill switch: Read/Write on the key and the
 * issuer's own role ceiling decide what may be issued and used. Writes always
 * open proposals; they never mutate the durable git store directly.
 */
final class BrainWriteGateService
{
    /**
     * Whether a principal may hold brain:write on a key (owner/member grant only).
     */
    public function principalMayHoldWriteAbility(Principal $principal): bool
    {
        return app(BrainGrantService::class)->availableFor($principal)
            ->contains(static fn (BrainGrantData $grant): bool => $grant->role !== RoleEnum::Guest);
    }

    /**
     * Whether this perimeter's role may propose Brain changes (and thus issue Write keys).
     */
    public function perimeterMayPropose(PerimeterData $perimeter): bool
    {
        return $perimeter->role !== RoleEnum::Guest;
    }

    /**
     * The refusal with its contract code (#227), or null when the key may propose.
     *
     * @param  string  $surface  Unused; kept so MCP/REST call sites stay identical.
     */
    public function refusal(ApiKey $key, PerimeterData $perimeter, string $surface = 'api'): ?ContractException
    {
        unset($surface);

        return $this->refusalForSelection($key->scopes ?? [], $perimeter->role);
    }

    /**
     * The same proposal gate can describe an unissued key after issuance has narrowed its grant.
     *
     * @param  list<string>  $scopes
     */
    public function refusalForSelection(array $scopes, RoleEnum $role): ?ContractException
    {
        if (! ApiKeyScopeEnum::grants($scopes, ApiKeyScopeEnum::BrainWrite)) {
            return new ContractException(ContractErrorCodeEnum::AbilityMissing, 'Ability brain:write is required. This credential can read and report gaps, not propose. Ask the person for an API key with Brain Write, or to reconnect the app and allow it to propose changes. Do not retry with this credential.');
        }

        if ($role === RoleEnum::Guest) {
            return new ContractException(ContractErrorCodeEnum::GuestRefused, 'Guest keys cannot write. Ask the person for a key with the member role and Brain Write.');
        }

        return null;
    }
}
