<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\InstanceSuperAdminAlreadyBootstrappedException;
use App\Models\User;
use LogicException;
use Qiick\Access\Groups\BootstrapInstanceSuperAdminAction;

/** Identifies the expected first-admin refusal for operator commands and seeding. */
final readonly class BootstrapConsoleSuperAdminAction
{
    public function __construct(private BootstrapInstanceSuperAdminAction $bootstrap) {}

    public function execute(User $user): void
    {
        try {
            $this->bootstrap->execute($user);
        } catch (LogicException $exception) {
            // shortcut: Access rc.12 uses untyped messages for these two refusals. Use the package exception once it has one.
            if (! in_array($exception->getMessage(), [
                'The first instance super-admin has already been bootstrapped.',
                'An instance super-admin assignment already exists.',
            ], true)) {
                throw $exception;
            }

            throw new InstanceSuperAdminAlreadyBootstrappedException(previous: $exception);
        }
    }
}
