<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\DocumentReplacementData;
use App\Data\ProposeBrainChangeData;
use App\Enums\DocumentUploadRejectionEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Exceptions\ContractException;
use App\Exceptions\DocumentUploadRejectedException;
use App\Models\Proposal;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\NativeProposalIntakeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Turns one uploaded Markdown or text file into a native create or replacement (#338). Only the
 * normalised text is kept: it goes through the same screening, publishing rule and review as any
 * native proposal, and the uploaded bytes are deleted before the request ends, whatever the outcome.
 * File text is untrusted data: it is stored as Evidence only content and never read as instructions.
 */
final readonly class UploadNativeDocumentAction
{
    public const int MAX_FILE_BYTES = 20 * 1024 * 1024;

    /** Enforced by the web drop zone; the route's rate limit bounds what a script can send. */
    public const int MAX_FILES_PER_DROP = 10;

    public const array EXTENSIONS = ['md', 'markdown', 'txt'];

    /** Formats a person's own AI reads and saves as text over MCP until the app extracts them itself. */
    public const array EXTRACT_WITH_AI = ['pdf', 'docx', 'doc', 'pptx', 'xlsx', 'odt', 'rtf'];

    /** Bumped when the text normalisation changes, so revisions show which ones a newer version could redo. */
    public const int EXTRACTOR_VERSION = 1;

    private const string FOLDER = 'uploads';

    private const int MAX_SLUG_LENGTH = 100;

    public function __construct(
        private ProposeBrainChangeAction $propose,
        private ActivityEventLoggerService $activity,
    ) {}

    public function execute(PerimeterData $perimeter, User $actor, UploadedFile $file, ?DocumentReplacementData $replacement = null): Proposal
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $bytes = (int) $file->getSize();

        try {
            $markdown = $this->text($file, $extension, $bytes);
            $title = $replacement->title ?? $this->title($file->getClientOriginalName());
            $path = $replacement->path ?? self::FOLDER.'/'.$this->slug($title).'.md';

            if ($replacement === null && $this->isAlreadyWaiting($perimeter, $path)) {
                throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::AlreadyWaiting);
            }

            $proposal = $this->propose->execute($perimeter, null, new ProposeBrainChangeData(
                action: $replacement === null ? ProposalActionEnum::Create : ProposalActionEnum::Update,
                stableKey: $replacement->stableKey ?? '',
                title: $title,
                path: $path,
                area: null,
                body: $markdown,
                sourceId: $replacement?->sourceId,
                baseContentHash: $replacement?->baseContentHash,
                target: 'native',
                baseRevisionId: $replacement?->baseRevisionId,
                ingestMetadata: ['format' => $extension, 'bytes' => $bytes, 'extractor_version' => self::EXTRACTOR_VERSION],
            ), 'web', $actor);
        } catch (DocumentUploadRejectedException $exception) {
            $this->activity->documentUploadRejected($perimeter, $actor, $extension, $bytes, $exception->reason);

            throw $exception;
        } finally {
            // Nothing of the original is kept: the temporary upload goes now, not at the end of the request.
            if (is_file($file->getPathname())) {
                unlink($file->getPathname());
            }
        }

        $this->activity->documentUploaded($proposal, $actor, $extension, $bytes);

        return $proposal;
    }

    /** The file's text as Markdown: UTF-8 without a byte order mark, with Unix line ends. */
    private function text(UploadedFile $file, string $extension, int $bytes): string
    {
        if (in_array($extension, self::EXTRACT_WITH_AI, true)) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::ExtractWithAi);
        }
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::UnsupportedType);
        }
        if ($bytes > self::MAX_FILE_BYTES) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::TooLarge);
        }

        $contents = (string) file_get_contents((string) $file->getRealPath());
        $contents = str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::Unreadable);
        }

        $markdown = trim(str_replace(["\r\n", "\r"], "\n", $contents));
        if ($markdown === '') {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::Unreadable);
        }

        try {
            app(NativeProposalIntakeService::class)->assertBodySize($markdown);
        } catch (ContractException) {
            throw new DocumentUploadRejectedException(DocumentUploadRejectionEnum::TextTooLong);
        }

        return $markdown;
    }

    private function title(string $fileName): string
    {
        $title = trim(Str::limit(pathinfo($fileName, PATHINFO_FILENAME), 200, ''));

        return $title === '' ? 'Document' : $title;
    }

    private function slug(string $title): string
    {
        $slug = trim(Str::limit(Str::slug($title), self::MAX_SLUG_LENGTH, ''), '-');

        return $slug === '' ? 'document' : $slug;
    }

    /** A second submit of the same file while the first waits for review would open a duplicate. */
    private function isAlreadyWaiting(PerimeterData $perimeter, string $path): bool
    {
        return Proposal::query()->where('scope_type', $perimeter->scopeType)->where('scope_id', $perimeter->scopeId)
            ->where('proposed_by_principal_id', $perimeter->principalId)->where('action', ProposalActionEnum::Create)
            ->where('status', ProposalStatusEnum::Open)->where('path', $path)->exists();
    }
}
