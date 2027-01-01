<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\AgentLesson;
use RuntimeException;

/** Replays frozen input-only rewrites and lesson-only phrases in the focused recall harness. */
final class TriggerPhraseLessonEvalService
{
    private const string FIXTURES = __DIR__.'/../../evals/fixtures/llm-trigger-phrases';

    public static function isReporting(): bool
    {
        return is_string(getenv('INSTITUTA_LESSON_TRIGGER_VARIANT'));
    }

    /**
     * Attach the fixture phrases only after the actual lesson revision has been approved.
     *
     * @param  array<string, AgentLesson>  $approved
     * @param  array<string, string>  $sources
     */
    public static function prepare(array $approved, array $sources): void
    {
        if (! in_array(getenv('INSTITUTA_LESSON_TRIGGER_VARIANT'), ['a', 'a+b'], true)) {
            return;
        }

        /** @var array<string, list<string>> $phrases */
        $phrases = self::fixture('lesson-triggers.json');
        $byRevision = [];
        foreach ($approved as $label => $lesson) {
            $key = basename($sources[$label], '.yaml').'/'.$label;
            $revision = $lesson->native_revision_id ?? throw new RuntimeException("Lesson $key has no approved revision.");
            $byRevision[$revision] = $phrases[$key] ?? throw new RuntimeException("Missing trigger phrases for $key.");
        }

        config([
            'instituta.lesson_trigger_experiment.enabled' => true,
            'instituta.lesson_trigger_experiment.phrases_by_revision' => $byRevision,
        ]);
    }

    public static function query(?string $text): ?string
    {
        if ($text === null || ! in_array(getenv('INSTITUTA_LESSON_TRIGGER_VARIANT'), ['b', 'a+b'], true)) {
            return $text;
        }

        /** @var array<string, string>|null $rewrites */
        static $rewrites = null;
        $rewrites ??= self::fixture('query-rewrites.json');

        return $rewrites[$text] ?? throw new RuntimeException("Missing query rewrite for $text.");
    }

    /** @return array<string, mixed> */
    private static function fixture(string $filename): array
    {
        $contents = file_get_contents(self::FIXTURES.'/'.$filename);
        if ($contents === false) {
            throw new RuntimeException("Unable to read $filename.");
        }

        /** @var array<string, mixed> */
        return json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    }
}
