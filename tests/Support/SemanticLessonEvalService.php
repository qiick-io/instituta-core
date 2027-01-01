<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Enables the configured embedding endpoint only for the explicit offline recall comparison. */
final class SemanticLessonEvalService
{
    public static function isReporting(): bool
    {
        return is_string(getenv('INSTITUTA_LESSON_EVAL_REPORT'));
    }

    public static function prepare(): void
    {
        $floor = getenv('INSTITUTA_LESSON_EVAL_FLOOR');
        if (! self::isReporting() || ! is_numeric($floor)) {
            return;
        }

        $endpoint = rtrim(config()->string('ai.providers.openai-compatible.url'), '/');
        Http::allowStrayRequests([$endpoint.'/embeddings']);
        config([
            'ai.embeddings.enabled' => false,
            'ai.embeddings.lesson_recall_enabled' => true,
            'ai.embeddings.lesson_cosine_floor' => (float) $floor,
            'ai.default_for_embeddings' => 'openai-compatible',
        ]);

        if (Artisan::call('instituta:embed-lessons', ['--limit' => 100]) !== 0) {
            throw new RuntimeException('Embedding the approved fixtures failed. '.trim(Artisan::output()));
        }
    }

    /** @param  array<string, mixed>  $metrics */
    public static function report(string $dataset, array $metrics): void
    {
        $report = getenv('INSTITUTA_LESSON_EVAL_REPORT');
        if (is_string($report)) {
            file_put_contents($report, json_encode(['dataset' => $dataset, ...$metrics], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }
}
