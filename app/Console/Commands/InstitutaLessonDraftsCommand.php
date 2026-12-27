<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\UpdateAgentLessonSettingsAction;
use App\Enums\AgentLessonSignalEnum;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Lets an operator allow agents to draft lessons from one signal in one product. */
final class InstitutaLessonDraftsCommand extends Command
{
    protected $signature = 'instituta:lesson-drafts {product : Product UUID} {signal : user_correction, reopened_ticket, failed_test or review_comment} {state : on or off}';

    protected $description = 'Enable or disable lesson drafts from one signal for one product';

    public function handle(UpdateAgentLessonSettingsAction $settings): int
    {
        $productId = $this->argument('product');
        $signal = AgentLessonSignalEnum::tryFrom($this->argument('signal'));
        $state = $this->argument('state');
        if (! Str::isUuid($productId) || $signal === null || ! in_array($state, ['on', 'off'], true)) {
            $this->error('Provide a product UUID, a supported signal and either on or off.');

            return self::FAILURE;
        }

        $product = Product::query()->useWritePdo()->find($productId);
        if ($product?->company === null) {
            $this->error('Product not found.');

            return self::FAILURE;
        }

        $settings->execute($product, [
            $signal->settingKey() => $state === 'on',
        ], null);
        $this->info('Lesson drafts from '.$signal->value.' are '.$state.' for the product. Capture must be on too: turn on Let agents propose lessons in Settings → Agent lessons.');

        return self::SUCCESS;
    }
}
