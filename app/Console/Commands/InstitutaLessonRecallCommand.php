<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\AgentLessonService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

/** Allows pilot operators to suspend recall without changing access or approval records. */
final class InstitutaLessonRecallCommand extends Command
{
    protected $signature = 'instituta:lesson-recall {product : Product UUID} {state : on or off}';

    protected $description = 'Enable or suspend approved lesson recall for one product';

    public function handle(SettingsContract $settings): int
    {
        $productId = $this->argument('product');
        $state = $this->argument('state');
        if (! Str::isUuid($productId) || ! in_array($state, ['on', 'off'], true)) {
            $this->error('Provide a product UUID and either on or off.');

            return self::FAILURE;
        }

        $product = Product::query()->useWritePdo()->find($productId);
        $company = $product?->company;
        if ($product === null || $company === null) {
            $this->error('Product not found.');

            return self::FAILURE;
        }

        $settings->set([AgentLessonService::RECALL_ENABLED => $state === 'on'], ScopeRef::of('product', $product->id, $company->organisation_id));
        $this->info('Lesson recall is '.$state.' for the product.');

        return self::SUCCESS;
    }
}
