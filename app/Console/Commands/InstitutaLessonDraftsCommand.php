<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AgentLessonSignalEnum;
use App\Models\Product;
use App\Services\AgentLessonDraftIntakeService;
use App\Services\AgentLessonService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

/** Lets an operator allow agents to draft lessons from one signal in one product. */
final class InstitutaLessonDraftsCommand extends Command
{
    protected $signature = 'instituta:lesson-drafts {product : Product UUID} {signal : user_correction, reopened_ticket, failed_test or review_comment} {state : on or off} {--daily-limit= : Automatic drafts a day for one submitter in this product, 1 to 20 (default 3)}';

    protected $description = 'Enable or disable lesson drafts from one signal for one product';

    public function handle(SettingsContract $settings): int
    {
        $productId = $this->argument('product');
        $signal = AgentLessonSignalEnum::tryFrom($this->argument('signal'));
        $state = $this->argument('state');
        if (! Str::isUuid($productId) || $signal === null || ! in_array($state, ['on', 'off'], true)) {
            $this->error('Provide a product UUID, a supported signal and either on or off.');

            return self::FAILURE;
        }

        $limit = $this->option('daily-limit');
        if ($limit !== null && filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => AgentLessonDraftIntakeService::MAX_DAILY_PER_ORGANISATION]]) === false) {
            $this->error('The daily limit must be a number from 1 to '.AgentLessonDraftIntakeService::MAX_DAILY_PER_ORGANISATION.'.');

            return self::FAILURE;
        }

        $product = Product::query()->useWritePdo()->find($productId);
        $company = $product?->company;
        if ($product === null || $company === null) {
            $this->error('Product not found.');

            return self::FAILURE;
        }

        $settings->set([
            $signal->settingKey() => $state === 'on',
            ...($limit === null ? [] : [AgentLessonService::DAILY_DRAFT_LIMIT => (int) $limit]),
        ], ScopeRef::of('product', $product->id, $company->organisation_id));
        $this->info('Lesson drafts from '.$signal->value.' are '.$state.' for the product. Capture must be on too.');

        return self::SUCCESS;
    }
}
