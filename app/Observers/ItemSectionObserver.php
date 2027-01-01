<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\ItemSection;
use App\Services\SearchIndexWriterService;

/** Keeps the text index and embedding fingerprint up to date for live sections. */
final class ItemSectionObserver
{
    public function __construct(private readonly SearchIndexWriterService $writer) {}

    public function saving(ItemSection $section): void
    {
        $section->embedding_input_hash = hash('sha256', $section->embeddingText());
    }

    public function saved(ItemSection $section): void
    {
        if ($section->lesson_revision_id === null) {
            $this->writer->upsertSection($section);
        }
    }

    public function deleted(ItemSection $section): void
    {
        if ($section->lesson_revision_id === null) {
            $this->writer->deleteSection($section->id, $section->item_id);
        }
    }
}
