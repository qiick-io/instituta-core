<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Support\TokenEstimator;
use App\Services\AppBuildService;
use App\Services\AppVersionService;
use App\Services\IndexedContractService;
use Closure;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Content\StructuredContentText;
use Throwable;

/** Pairs the final structured payload with the handler's existing read audit. */
final class McpReadResponseService
{
    private const string ATTRIBUTE = 'instituta.read_response_measurement';

    public const string ESTIMATE = 'response_token_estimate';

    /** @var list<array{Closure(?array{response_token_estimate: int, response_omitted_count: ?int, response_release: ?string}, bool): void, Closure(): void}> */
    private array $audits = [];

    private ?int $lessonTransactionLevel = null;

    public static function active(): ?self
    {
        $service = request()->attributes->get(self::ATTRIBUTE);

        return $service instanceof self ? $service : null;
    }

    /** @param Closure(?array{response_token_estimate: int, response_omitted_count: ?int, response_release: ?string}, bool): void $write */
    public function add(Closure $write, Closure $lockCredential): void
    {
        $this->audits[] = [$write, $lockCredential];
    }

    /** A claimed lesson must roll back if the completed response cannot pass audit and quota admission. */
    public function beginLessonDelivery(): void
    {
        if ($this->lessonTransactionLevel !== null || $this->audits === []) {
            return;
        }

        $previousLevel = DB::transactionLevel();
        DB::beginTransaction();
        try {
            // Erasure locks credentials before the organisation and its lesson rows.
            foreach ($this->audits as [, $lockCredential]) {
                $lockCredential();
            }
        } catch (Throwable $failure) {
            DB::rollBack($previousLevel);

            throw $failure;
        }
        $this->lessonTransactionLevel = $previousLevel;
    }

    public function measure(Closure $handle): mixed
    {
        $attributes = request()->attributes;
        $attributes->set(self::ATTRIBUTE, $this);

        try {
            $response = $handle();
            if (! $response instanceof ResponseFactory || ($payload = $response->getStructuredContent()) === null
                || $response->responses()->contains(static fn (Response $part): bool => $part->isError())) {
                if ($this->lessonTransactionLevel === null) {
                    foreach ($this->audits as [$write]) {
                        $write(null, false);
                    }
                } else {
                    DB::rollBack($this->lessonTransactionLevel);
                }

                return $response;
            }

            $estimate = $payload[self::ESTIMATE] ?? null;
            if (! is_int($estimate)) {
                $structured = $response->responses()->first()?->content();
                $estimate = $structured instanceof StructuredContentText
                    ? TokenEstimator::forText((string) $structured)
                    : IndexedContractService::responseTokens($payload);
                $measured = Response::structured([...$payload, self::ESTIMATE => $estimate]);
                if (($meta = $response->getMeta()) !== null) {
                    $measured->withMeta($meta);
                }
                $response = $measured;
            }

            foreach ($this->audits as [$write]) {
                $write([
                    self::ESTIMATE => $estimate,
                    'response_omitted_count' => ($payload['context_delta'] ?? null) !== 'omissions' && is_int($payload['omitted_count'] ?? null)
                        ? $payload['omitted_count'] : null,
                    'response_release' => $this->release(),
                ], $this->lessonTransactionLevel !== null);
            }
            if ($this->lessonTransactionLevel !== null) {
                DB::commit();
            }

            return $response;
        } catch (Throwable $failure) {
            if ($this->lessonTransactionLevel !== null && DB::transactionLevel() > $this->lessonTransactionLevel) {
                DB::rollBack($this->lessonTransactionLevel);
            }

            throw $failure;
        } finally {
            $attributes->remove(self::ATTRIBUTE);
        }
    }

    private function release(): ?string
    {
        $version = app(AppVersionService::class)->current();
        $build = app(AppBuildService::class)->current()['id'] ?? null;
        $label = implode(' / ', array_filter([$version, $build]));

        return $label === '' ? null : mb_substr($label, 0, 80);
    }
}
