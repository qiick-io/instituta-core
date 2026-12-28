<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\InstitutaConversationPolicy;
use App\Services\Ai\AiConversationService;
use App\Services\Ai\AssistantSourceService;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's assistant conversations (#203): list, open, delete. Only the user's own
 * conversations in the organisation of the session perimeter are ever found (#439).
 */
final class AiConversationController extends Controller
{
    public function __construct(
        private readonly AiConversationService $conversations,
        private readonly InstitutaConversationPolicy $conversationScope,
        private readonly AssistantSourceService $sources,
        private readonly SessionPerimeterService $sessions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['conversations' => $this->conversations->listFor($this->user($request))]);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $user = $this->user($request);
        $model = $this->conversations->findOwned($user, $conversation);
        abort_if($model === null, 404);
        $perimeter = $this->sessions->requirePerimeter($request)->forAgent();

        return response()->json([
            'id' => (string) $model->getKey(),
            'title' => $this->conversations->titleOf($model),
            'messages' => array_map(fn (array $message): array => [
                ...$message,
                'sources' => $message['role'] === 'assistant' ? $this->sources->fromStoredSteps($perimeter, $message['steps']) : [],
            ], $this->conversations->messagesOf($user, $model)),
        ]);
    }

    public function destroy(Request $request, string $conversation): JsonResponse
    {
        $user = $this->user($request);
        $model = $this->conversations->findOwned($user, $conversation);
        abort_if($model === null, 404);

        $this->conversations->delete($user, $conversation);

        return response()->json(['message' => __('Conversation deleted.')]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $this->conversationScope->enterFromRequest($request);

        return $user;
    }
}
