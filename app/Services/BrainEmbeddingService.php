<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Data\QueryEmbeddingData;
use App\Models\EmbeddingVersion;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\SectionEmbedding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use Laravel\Ai\Embeddings;
use RuntimeException;
use Throwable;

/**
 * Embeds live sections per model and asks the database to rank only authorized vectors.
 */
final class BrainEmbeddingService
{
    public const int SECTION_BATCH_SIZE = 100;

    /** Resolve the provider model used for both generation and vector lookup. */
    public function activeModel(): EmbeddingVersion
    {
        $dimensions = (int) config('ai.embeddings.dimensions', 8);

        $model = EmbeddingVersion::query()->firstOrCreate($this->configuredModel(), ['dimensions' => $dimensions]);

        if ($model->dimensions !== $dimensions) {
            throw new RuntimeException('Increment the embedding model version when changing its dimensions.');
        }

        return $model;
    }

    /** @return array{name: string, version: string} */
    public function configuredModel(): array
    {
        return [
            'name' => (string) config(
                'ai.providers.'.config('ai.default_for_embeddings').'.models.embeddings.default',
                config('ai.embeddings.model_name', 'local-embedding'),
            ),
            'version' => (string) config('ai.embeddings.model_version', '1'),
        ];
    }

    /**
     * Sends section text to the configured provider and stores its vector only if the
     * source text is still current when the response arrives.
     */
    public function embedSection(ItemSection $section): ItemSection
    {
        if (! config('ai.embeddings.enabled') || $section->lesson_revision_id !== null
            || ! $section->item()->useWritePdo()->whereNull('personal_data_consent_id')->exists()) {
            return $section;
        }

        $payload = $section->embeddingText();
        $hash = hash('sha256', $payload);
        $model = $this->activeModel();

        if ($section->embeddings()->where('embedding_model_id', $model->id)->where('content_hash', $hash)->exists()) {
            return $section;
        }

        $embedding = $this->generateVector($payload, $model);

        if ($embedding === null) {
            throw new RuntimeException('The embedding provider returned an invalid vector.');
        }

        return DB::transaction(function () use ($section, $hash, $model, $embedding): ItemSection {
            $current = ItemSection::query()->lockForUpdate()->find($section->id);

            if ($current === null || $current->embedding_input_hash !== $hash) {
                return $section;
            }

            $current->embeddings()->updateOrCreate(
                ['embedding_model_id' => $model->id],
                ['vector' => $embedding['vector'], 'content_hash' => $hash, 'embedded_at' => now()],
            );

            return $current;
        }, attempts: 3);
    }

    /**
     * Cosine-ranked sections from the active model. The same SQL query selects candidates,
     * rechecks authorization, orders by score and applies the limit.
     *
     * @param  list<string>|null  $allowedItemIds  Extra item restrictions from the search query.
     * @return list<array{section_id: string, item_id: string, anchor: string, heading: string, score: float}>
     */
    public function similar(PerimeterData $perimeter, string $query, int $limit = 10, ?array $allowedItemIds = null): array
    {
        if ($allowedItemIds === [] || ! config('ai.embeddings.enabled')) {
            return [];
        }

        $embedding = $this->embedQuery($query);

        return $embedding === null ? [] : $this->similarTo($perimeter, $embedding, $limit, $allowedItemIds);
    }

    /** The provider call can run before a search opens its consistent read transaction. */
    public function embedQuery(#[\SensitiveParameter] string $query, ?int $timeoutSeconds = null): ?QueryEmbeddingData
    {
        $model = $this->activeModel();
        try {
            $embedding = $this->generateVector($query, $model, $timeoutSeconds);
        } catch (Throwable $exception) {
            // Provider errors can contain submitted text. A keyword read remains available.
            Log::warning('brain.query_embedding_failed', ['exception_type' => $exception::class]);

            return null;
        }

        return $embedding === null ? null : new QueryEmbeddingData($model->id, $embedding['vector'],
            DB::connection()->getDriverName() === 'pgsql' && Schema::getColumnType('section_embeddings', 'vector') === 'vector');
    }

    /**
     * Rank a prepared vector using the current grant and content-hash constraints.
     *
     * @param  list<string>|null  $allowedItemIds
     * @return list<array{section_id: string, item_id: string, anchor: string, heading: string, score: float}>
     */
    public function similarTo(PerimeterData $perimeter, QueryEmbeddingData $embedding, int $limit, ?array $allowedItemIds): array
    {
        if ($allowedItemIds === []) {
            return [];
        }

        $items = Item::query()->withinPerimeter($perimeter)->select('id');

        if ($allowedItemIds !== null) {
            $items->whereIn('id', $allowedItemIds);
        }

        $ranked = $this->rankingQuery($embedding)->whereNull('item_sections.lesson_revision_id')
            ->whereIn('item_sections.item_id', $items)
            ->whereColumn('section_embeddings.content_hash', 'item_sections.embedding_input_hash')
            ->addSelect(['item_sections.id as section_id', 'item_sections.item_id', 'item_sections.anchor', 'item_sections.heading'])
            ->limit(max(1, min(50, $limit)))->toBase()->get();

        $results = [];

        foreach ($ranked as $match) {
            $results[] = [
                'section_id' => (string) $match->section_id,
                'item_id' => (string) $match->item_id,
                'anchor' => (string) $match->anchor,
                'heading' => (string) $match->heading,
                'score' => (float) $match->score,
            ];
        }

        return $results;
    }

    /**
     * Score only the already-permitted revisions and match the vector to the reviewed payload.
     *
     * @param  array<string, string>  $hashesByRevision
     * @return array<string, float>
     */
    public function lessonScores(QueryEmbeddingData $embedding, array $hashesByRevision, float $floor): array
    {
        if ($hashesByRevision === []) {
            return [];
        }

        $ranked = $this->rankingQuery($embedding)
            ->whereIn('item_sections.lesson_revision_id', array_keys($hashesByRevision))
            ->whereIn('section_embeddings.content_hash', array_values($hashesByRevision))
            ->addSelect(['item_sections.lesson_revision_id', 'section_embeddings.content_hash'])
            ->limit(count($hashesByRevision))->toBase()->get();

        $scores = [];
        foreach ($ranked as $match) {
            if ($match->content_hash === $hashesByRevision[$match->lesson_revision_id] && (float) $match->score >= $floor) {
                $scores[$match->lesson_revision_id] = (float) $match->score;
            }
        }

        return $scores;
    }

    /** @return Builder<SectionEmbedding> */
    private function rankingQuery(QueryEmbeddingData $embedding): Builder
    {
        return SectionEmbedding::query()->useWritePdo()
            ->join('item_sections', 'item_sections.id', '=', 'section_embeddings.item_section_id')
            ->where('section_embeddings.embedding_model_id', $embedding->modelId)
            ->selectRaw($this->scoreExpression($embedding->usesPgVector), [json_encode($embedding->vector, JSON_THROW_ON_ERROR)])
            ->orderByDesc('score')->orderBy('item_sections.id');
    }

    /**
     * Sections with a missing or outdated vector for the active model.
     *
     * @return LazyCollection<int, ItemSection>
     */
    public function sectionsNeedingEmbed(?string $sectionId = null): LazyCollection
    {
        $query = ItemSection::query()->whereHas('item', fn ($item) => $item->whereNull('personal_data_consent_id'))->orderBy('id');

        if ($sectionId !== null && $sectionId !== '') {
            return $query->whereKey($sectionId)->lazyById(self::SECTION_BATCH_SIZE);
        }

        $model = $this->activeModel();

        return $query->whereDoesntHave('embeddings', static fn ($embeddings) => $embeddings
            ->where('embedding_model_id', $model->id)
            ->whereColumn('section_embeddings.content_hash', 'item_sections.embedding_input_hash'))
            ->lazyById(self::SECTION_BATCH_SIZE);
    }

    /** @return array{vector: list<float>, input_tokens: int}|null */
    public function generateVector(#[\SensitiveParameter] string $text, EmbeddingVersion $model, ?int $timeoutSeconds = null): ?array
    {
        $pending = Embeddings::for([$text])->dimensions($model->dimensions);

        if ($timeoutSeconds !== null) {
            $pending->timeout($timeoutSeconds);
        }

        $response = $pending->generate(model: $model->name);
        $vector = array_map(static fn (mixed $value): float => (float) $value, array_values($response->first()));
        $norm = array_sum(array_map(static fn (float $coordinate): float => $coordinate ** 2, $vector));

        if (count($vector) !== $model->dimensions || $norm <= 0.0 || ! is_finite($norm)) {
            return null;
        }

        return ['vector' => $vector, 'input_tokens' => $response->usage->inputTokens];
    }

    /**
     * Exact cosine scoring, including the portable table layout when pgvector was
     * unavailable during installation. A future index must preserve permission-filtered recall.
     *
     * @return literal-string
     */
    private function scoreExpression(bool $usesPgVector): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => $usesPgVector
                ? '1 - (section_embeddings.vector <=> CAST(? AS vector)) AS score'
                : <<<'SQL'
                    (SELECT SUM(stored.coordinate::double precision * needle.coordinate::double precision)
                            / NULLIF(SQRT(SUM(stored.coordinate::double precision ^ 2)
                                * SUM(needle.coordinate::double precision ^ 2)), 0)
                    FROM jsonb_array_elements_text(section_embeddings.vector) WITH ORDINALITY AS stored(coordinate, dimension)
                    JOIN jsonb_array_elements_text(CAST(? AS jsonb)) WITH ORDINALITY AS needle(coordinate, dimension)
                        ON needle.dimension = stored.dimension) AS score
                    SQL,
            'mysql', 'mariadb' => <<<'SQL'
                (SELECT SUM(embedding_coordinates.coordinate * query_coordinates.coordinate)
                        / NULLIF(SQRT(SUM(embedding_coordinates.coordinate * embedding_coordinates.coordinate)
                            * SUM(query_coordinates.coordinate * query_coordinates.coordinate)), 0)
                FROM JSON_TABLE(section_embeddings.vector, '$[*]' COLUMNS (dimension FOR ORDINALITY, coordinate DOUBLE PATH '$')) AS embedding_coordinates
                JOIN JSON_TABLE(?, '$[*]' COLUMNS (dimension FOR ORDINALITY, coordinate DOUBLE PATH '$')) AS query_coordinates
                    ON query_coordinates.dimension = embedding_coordinates.dimension) AS score
                SQL,
            default => <<<'SQL'
                (SELECT SUM(stored.value * needle.value)
                        / NULLIF(SQRT(SUM(stored.value * stored.value) * SUM(needle.value * needle.value)), 0)
                FROM json_each(section_embeddings.vector) AS stored
                JOIN json_each(?) AS needle ON needle.key = stored.key) AS score
                SQL,
        };
    }
}
