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
use App\Services\Ai\AssistantSourceService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\ToolResult;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Streams the assistant's answer to one question over SSE (#203). Each question stands alone:
 * no conversation is stored, continued or sent back to the provider, so an answer only ever
 * uses what the tools read now inside the user's session perimeter.
 *
 * shortcut: sync SSE holds the PHP worker for the whole tool loop; nginx/fastcgi_read_timeout is
 * the outer ceiling. A queued agent with broadcasting is the upgrade path.
 */
final class AiChatController extends Controller
{
    public function __construct(
        private readonly SessionPerimeterService $sessions,
        private readonly AiActivityLoggerService $activity,
        private readonly InstitutaConversationPolicy $conversationScope,
        private readonly AssistantSourceService $sources,
    ) {}

    public function __invoke(SendAiChatMessageRequest $request): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $perimeter = $this->sessions->requirePerimeter($request);
        $organisationId = $this->conversationScope->enterFromRequest($request, $perimeter);
        abort_if($organisationId === null, Response::HTTP_NOT_FOUND);

        if (! app()->runningUnitTests()) {
            @ini_set('max_execution_time', '0');
            set_time_limit(0);
        }

        $agentPerimeter = $perimeter->forAgent();
        $stream = (new AppAssistant($agentPerimeter))->stream((string) $request->validated('message'))
            ->then(function (StreamedAgentResponse $response) use ($user, $organisationId): void {
                $this->activity->response(
                    $user,
                    $organisationId,
                    $response->meta->provider ?? null,
                    $response->meta->model ?? null,
                    ['input' => $response->usage->inputTokens, 'output' => $response->usage->outputTokens],
                );
            });

        return $this->streamResponse($stream, $agentPerimeter, $user, $organisationId);
    }

    /**
     * Emits the agent stream as SSE, then the sources the tools returned and `[DONE]`.
     */
    private function streamResponse(StreamableAgentResponse $stream, PerimeterData $perimeter, User $user, string $organisationId): StreamedResponse
    {
        return response()->stream(function () use ($stream, $perimeter, $user, $organisationId): void {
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
                $this->activity->prompt($user, $organisationId, ['surface' => 'chat']);

                $toolResults = [];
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

                $emit(['type' => 'sources', 'sources' => $this->sources->fromToolResults($perimeter, $toolResults)]);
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
}
