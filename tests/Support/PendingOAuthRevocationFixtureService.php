<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Event;
use Qiick\McpOAuth\Actions\RevokeConnectedAppAction;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Services\ConnectedAppsService;
use RuntimeException;

/** Leave a real revocation claim uncompleted, as when a request stops after committing it. */
final class PendingOAuthRevocationFixtureService
{
    public static function interrupt(User $user, string $grantId): void
    {
        $grant = app(GrantStoreContract::class)->find($grantId)
            ?? throw new RuntimeException('The revocation fixture needs an existing grant.');
        $connectedApps = app(ConnectedAppsService::class);
        $interruption = new RuntimeException('Request interrupted after committing the revocation claim.');
        $isArmed = true;

        Event::listen(TransactionCommitted::class, static function () use ($connectedApps, $grantId, $interruption, &$isArmed): void {
            if ($isArmed && $connectedApps->pendingRevocationsOf([$grantId]) === [$grantId]) {
                throw $interruption;
            }
        });

        try {
            app(RevokeConnectedAppAction::class)->execute($grant, $user);
        } catch (RuntimeException $error) {
            if ($error !== $interruption) {
                throw $error;
            }

            return;
        } finally {
            $isArmed = false;
        }

        throw new RuntimeException('The revocation completed before the fixture interrupted it.');
    }
}
