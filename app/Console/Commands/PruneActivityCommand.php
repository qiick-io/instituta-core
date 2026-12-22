<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Event;
use Qiick\Audit\Actions\CleanActivityLogAction;
use Qiick\Audit\Events\RetentionCapExceededEvent;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'instituta:prune-activity')]
final class PruneActivityCommand extends Command
{
    protected $signature = 'instituta:prune-activity';

    protected $description = 'Apply the activity log retention settings and record the result';

    public function handle(ActivityRetentionService $retention, SettingsRepositoryService $settings, CleanActivityLogAction $clean): int
    {
        $excess = 0;
        Event::listen(RetentionCapExceededEvent::class, static function (RetentionCapExceededEvent $event) use (&$excess): void {
            $excess += $event->excessRows;
        });

        try {
            $retention->applyPolicy();
            $deleted = $clean->execute((int) config('audit.retention_days'));
        } catch (Throwable $exception) {
            report($exception);
            $this->recordResult($settings, false);
            $this->error('The activity purge failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->recordResult($settings, true, $deleted, $excess);
        $this->info("Deleted {$deleted} activity entries.");

        if ($excess > 0) {
            $this->warn("The log is {$excess} entries above its limit. Minimum ages, the newest entries and legal holds take precedence.");
        }

        return self::SUCCESS;
    }

    private function recordResult(SettingsRepositoryService $settings, bool $isSuccessful, int $deleted = 0, int $excess = 0): void
    {
        $settings->save([SettingsRepositoryService::ACTIVITY_LAST_PURGE => [
            'at' => now('UTC')->toIso8601ZuluString(),
            'is_successful' => $isSuccessful,
            'deleted' => $deleted,
            'excess' => $excess,
        ]]);
    }
}
