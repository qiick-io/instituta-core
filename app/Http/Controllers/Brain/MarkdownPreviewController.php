<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Http\Requests\Brain\PreviewMarkdownRequest;
use App\Services\SectionHtmlRendererService;
use Illuminate\Http\JsonResponse;

/** Renders the note editor's Markdown the way the reading view will show it (#343). Stores nothing. */
final class MarkdownPreviewController
{
    public function __invoke(PreviewMarkdownRequest $request, SectionHtmlRendererService $renderer): JsonResponse
    {
        // The renderer drops a section's own heading line; this stand-in keeps the note's first heading visible.
        return response()->json(['html' => $renderer->render("# Preview\n".$request->string('body')->toString())]);
    }
}
