<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\Request;

/**
 * The organisation the assistant's conversations are read and written in for this request.
 *
 * Bound `scoped`, so every request (and queued job) starts with no organisation: nothing set means
 * every conversation is denied. The organisation comes from the session perimeter, never from the
 * conversation itself, so a member of two organisations only sees the history of the one in scope.
 */
final class AiConversationScopeService
{
    private ?string $organisationId = null;

    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly PerimeterScopeColumnsService $scopeColumns,
    ) {}

    /**
     * Enter the organisation of the request's session perimeter, or none when it has no perimeter.
     */
    public function enterFromRequest(Request $request): ?string
    {
        $perimeter = $this->sessions->optionalPerimeter($request);

        $this->organisationId = $perimeter === null ? null : $this->scopeColumns->columnsFor($perimeter)[0];

        return $this->organisationId;
    }

    public function organisationId(): ?string
    {
        return $this->organisationId;
    }
}
