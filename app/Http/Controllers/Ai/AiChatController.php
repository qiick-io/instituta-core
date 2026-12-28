<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ai;

use App\Ai\Agents\AppAssistant;
use App\Brain\Data\PerimeterData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ai\SendAiChatMessageRequest;
use App\Models\User;
use App\Policies\InstitutaConversationPolicy;
use App\Services\Ai\AiActivityLoggerService;
use App\Services\Ai\AiConversationService;
use App\Services\Ai\AssistantSourceService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\ToolResult;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationTurnService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Streams the assistant's answer over SSE for the in-app chat (#203), copied from externa-core's
 * AiChatController without attachments, context pickers and tool approvals (the brain tools
 * only read). The agent works inside the user's session perimeter.
 *
 * ponytail: sync SSE holds the PHP worker for the whole tool loop; nginx/fastcgi_read_timeout is
 * the outer ceiling. A queued agent with broadcasting is the upgrade path.
 */
final class AiChatController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly AiConversationService $conversations,
        private readonly AiActivityLoggerService $activity,
        private readonly InstitutaConversationPolicy $conversationScope,
        private readonly ConversationTurnService $turns,
        private readonly AssistantSourceService $sources,
    ) {}

    public function __invoke(SendAiChatMessageRequest $request): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $perimeter = $this->sessions->requirePerimeter($request);
        $organisationId = $this->conversationScope->enterFromRequest($request, $perimeter);
        abort_if($organisationId === null, Response::HTTP_NOT_FOUND);

        $validated = $request->validated();
        $conversationId = isset($validated['conversation_id']) && is_string($validated['conversation_id']) ? $validated['conversation_id'] : null;

        if ($conversationId !== null) {
            $conversation = $this->conversations->findOwned($user, $conversationId);
            abort_if($conversation === null, Response::HTTP_NOT_FOUND);
            // The SDK sends the stored tool results to the provider again: only while the reader may still read them.
            abort_unless($this->conversations->isReadable($user, $conversation, $perimeter->forAgent()), response()->json([
                'message' => __('This conversation used brain content you can no longer read. Start a new conversation.'),
            ], Response::HTTP_CONFLICT));
            $conversationId = (string) $conversation->getKey();
        }

        if (! app()->runningUnitTests()) {
            @ini_set('max_execution_time', '0');
            set_time_limit(0);
        }

        $message = (string) $validated['message'];
        $agentPerimeter = $perimeter->forAgent();
        $agent = new AppAssistant($agentPerimeter);
        $conversationId !== null ? $agent->continue($conversationId, as: $user) : $agent->forUser($user);

        $stream = $agent->stream($message)->then(function (StreamedAgentResponse $response) use ($user, $organisationId): void {
            $this->activity->response(
                $user,
                $organisationId,
                $this->publicId($response->conversationId),
                $response->meta->provider ?? null,
                $response->meta->model ?? null,
            );
        });

        // Include both provider attempts per step, retry delays and local tool work.
        $leaseSeconds = $agent->maxSteps() * (2 * $agent->timeout() + 10) + 60;

        return $this->streamResponse($stream, $agentPerimeter, $user, $organisationId, $conversationId, $leaseSeconds);
    }

    /**
     * Emits the agent stream as SSE, then the sources the tools returned, the conversation id and `[DONE]`.
     */
    private function streamResponse(StreamableAgentResponse $stream, PerimeterData $perimeter, User $user, string $organisationId, ?string $conversationId, int $leaseSeconds): StreamedResponse
    {
        return response()->stream(function () use ($stream, $perimeter, $user, $organisationId, $conversationId, $leaseSeconds): void {
            if (! app()->runningUnitTests()) {
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
            }

            $emit = static function (array|string $payload): void {
                $data = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE);

                echo 'data: '.$data."\n\n";

                if (ob_get_level() > 0) {
                    ob_flush();
                }

                flush();
            };

            try {
                $toolResults = [];
                $this->turns->run($user, $conversationId, $leaseSeconds, function () use ($stream, $user, $organisationId, $conversationId, $emit, &$toolResults): void {
                    $this->activity->prompt($user, $organisationId, $this->publicId($conversationId), ['surface' => 'chat']);

                    foreach ($stream as $event) {
                        if ($event instanceof ToolResult) {
                            if ($event->successful && ! $event->preliminary) {
                                $toolResults[] = $event->toolResult->result;
                            }

                            // The browser shows a line per tool call; the brain content reaches it only as authorized sources.
                            $emit(array_diff_key($event->toArray(), ['result' => true]));

                            continue;
                        }

                        $emit((string) $event);
                    }
                });

                $emit(['type' => 'sources', 'sources' => $this->sources->fromToolResults($perimeter, $toolResults)]);

                if ($stream->conversationId !== null) {
                    $emit(['type' => 'conversation', 'conversation_id' => $stream->conversationId]);
                }

                $emit('[DONE]');
            } catch (Throwable $exception) {
                Log::warning('Assistant stream stopped.', ['exception' => $exception::class]);

                $emit(['type' => 'error', 'message' => __('The assistant stopped.')]);
                $emit('[DONE]');
            }
        }, headers: [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    private function publicId(?string $conversationId): ?string
    {
        if ($conversationId === null) {
            return null;
        }

        $publicId = ConversationContext::query()->useWritePdo()->where('conversation_id', $conversationId)->value('public_id');

        return is_string($publicId) ? $publicId : null;
    }
}
