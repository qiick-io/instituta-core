<?php

declare(strict_types=1);

namespace App\Enums;

/** Why an uploaded file was not saved. The web UI turns each value into a reason the person can act on. */
enum DocumentUploadRejectionEnum: string
{
    /** PDF and Office files: the person's own AI reads them and saves the text over MCP. */
    case ExtractWithAi = 'extract_with_ai';
    case UnsupportedType = 'unsupported_type';
    case TooLarge = 'too_large';
    case TextTooLong = 'text_too_long';
    case Unreadable = 'unreadable';
    case AlreadyWaiting = 'already_waiting';
    /** The same file, by its request ID, is still being saved. */
    case InProgress = 'in_progress';
    /** The current scope changed after the page showed its destination. */
    case ScopeChanged = 'scope_changed';
}
