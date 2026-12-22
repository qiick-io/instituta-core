<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Services\SettingsRepositoryService;

it('prunes general activity using the configured retention and retains security activity for at least 730 days', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 500]);

    foreach (['default' => [400, 501], 'settings' => [400, 501], 'auth' => [600, 731]] as $logName => $ages) {
        foreach ($ages as $age) {
            activity($logName)->createdAt(now()->subDays($age))->log($logName.'-'.$age);
        }
    }

    $this->artisan('instituta:prune-activity')->assertSuccessful();

    expect(Activity::query()->whereIn('description', ['default-400', 'settings-400', 'auth-600'])->count())->toBe(3)
        ->and(Activity::query()->whereIn('description', ['default-501', 'settings-501', 'auth-731'])->count())->toBe(0);
});
