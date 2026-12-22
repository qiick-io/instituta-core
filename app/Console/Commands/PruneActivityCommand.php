<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Activity;
use App\Services\SettingsRepositoryService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'instituta:prune-activity')]
final class PruneActivityCommand extends Command
{
    private const int SECURITY_RETENTION_DAYS = 730;

    protected $signature = 'instituta:prune-activity';

    protected $description = 'Prune general and security activity according to their respective retention periods';

    public function handle(SettingsRepositoryService $settings): int
    {
        $generalDays = $settings->activityRetentionDays();

        Activity::query()->where(fn ($query) => $query->where('log_name', '<>', 'auth')->orWhereNull('log_name'))
            ->where('created_at', '<', now()->subDays($generalDays))->delete();

        Activity::query()->where('log_name', 'auth')
            ->where('created_at', '<', now()->subDays(max($generalDays, self::SECURITY_RETENTION_DAYS)))->delete();

        return self::SUCCESS;
    }
}
