<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Role;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a role in the fixed lock order of every access change: the writers' lock, then the
 * role, whose deletion removes the rows that give it to groups.
 */
final class DeleteRoleAction
{
    public function execute(Role $role): void
    {
        DB::transaction(static function () use ($role): void {
            Role::lockDefinitions([], $role->id);
            $role->delete();
        });
    }
}
