<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\PurgeSkippedFolderItemsAction;
use App\Models\Source;
use Illuminate\Console\Command;

/** Lists, then on confirmation removes, items indexed from editor and trash folders before the reader skipped them. */
final class InstitutaPurgeSkippedFoldersCommand extends Command
{
    protected $signature = 'instituta:purge-skipped-folders {--force : Remove the listed items without asking}';

    protected $description = 'List and remove items and history indexed from editor and trash folders, such as .obsidian/ and .trash/';

    public function handle(PurgeSkippedFolderItemsAction $purge): int
    {
        $matches = $purge->matches();

        if ($matches->isEmpty()) {
            $this->info('No indexed item or history comes from a skipped editor or trash folder.');

            return self::SUCCESS;
        }

        $sourceIds = $matches->pluck('source_id')->unique();
        $names = Source::query()->whereKey($sourceIds)->pluck('name', 'id');
        $this->table(['Source', 'Path', 'Live item', 'Revisions'], $matches->map(static fn (array $match): array => [
            $names[$match['source_id']] ?? $match['source_id'], $match['path'], $match['is_live'] ? 'yes' : 'no', $match['revisions'],
        ])->all());

        if (! $this->option('force') && ! $this->confirm("Remove these {$matches->count()} paths and their history? Files in the repositories stay as they are.")) {
            $this->info('Nothing was removed.');

            return self::SUCCESS;
        }

        $busy = $sourceIds->reject(static fn (string $id): bool => $purge->execute($id));

        if ($busy->isNotEmpty()) {
            $this->error('A sync is running for: '.$busy->map(static fn (string $id): string => $names[$id] ?? $id)->implode(', ').'. Run the command again when it ends.');

            return self::FAILURE;
        }

        $this->info('Removed. If a key or token was in one of these files, revoke it.');

        return self::SUCCESS;
    }
}
