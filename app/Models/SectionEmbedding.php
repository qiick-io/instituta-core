<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The most recently computed vector for one section and embedding model.
 *
 * @property string $id
 * @property string $item_section_id
 * @property string $embedding_model_id
 * @property string $content_hash
 * @property list<float> $vector
 * @property Carbon $embedded_at
 */
#[Fillable(['item_section_id', 'embedding_model_id', 'content_hash', 'vector', 'embedded_at'])]
class SectionEmbedding extends Model
{
    use HasUuids;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['vector' => 'array', 'embedded_at' => 'datetime'];
    }

    /** @return BelongsTo<EmbeddingVersion, $this> */
    public function modelVersion(): BelongsTo
    {
        return $this->belongsTo(EmbeddingVersion::class, 'embedding_model_id');
    }
}
