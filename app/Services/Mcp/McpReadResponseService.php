<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Support\TokenEstimator;
use App\Exceptions\McpDatabaseTimeoutException;
use App\Services\AppBuildService;
use App\Services\AppVersionService;
use App\Services\BrainUsageTotalsService;
use App\Services\IndexedContractService;
use Closure;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Content\StructuredContentText;
use Throwable;

/**
 * Pairs the final structured payload with the handler's existing read audit.
 *
 * @phpstan-type ResponseMeasurement array{response_token_estimate: int, response_omitted_count: ?int, response_release: ?string}
 */
final class McpReadResponseService
{
    private const string ATTRIBUTE = 'instituta.read_response_measurement';

    public const string ESTIMATE = 'response_token_estimate';

    private const array LESSON_LOCK_BACKOFF_MILLISECONDS = [25, 75, 150];

    /** @var list<array{Closure(?ResponseMeasurement, bool): void, Closure(): void}> */
    private array $audits = [];

    /** @var ResponseMeasurement|null */
    private ?array $measurement = null;

    private ?int $lessonTransactionLevel = null;

    public static function active(): ?self
    {
        $service = request()->attributes->get(self::ATTRIBUTE);

        return $service instanceof self ? $service : null;
    }

    /** @param Closure(?ResponseMeasurement, bool): void $write */
    public function add(Closure $write, Closure $lockCredential): void
    {
        $queue = function () use ($write, $lockCredential): void {
            if (self::active() === $this) {
                $this->audits[] = [$write, $lockCredential];
            } else {
                $write($this->measurement, false);
            }
        };

        // A rolled back snapshot must not turn into a read audit when the handler unwinds.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($queue);
        } else {
            $queue();
        }
    }

    /** A claimed lesson must roll back if the completed response cannot pass audit and quota admission. */
    public function beginLessonDelivery(string $organisationId): bool
    {
        if ($this->lessonTransactionLevel !== null) {
            return true;
        }
        if ($this->audits === []) {
            return false;
        }

        // Brief contention can clear before the next attempt. Release any acquired locks between attempts.
        return retry(self::LESSON_LOCK_BACKOFF_MILLISECONDS, function () use ($organisationId): bool {
            $previousLevel = DB::transactionLevel();
            DB::beginTransaction();
            try {
                // Erasure locks credentials before the organisation and its lesson rows.
                foreach ($this->audits as [, $lockCredential]) {
                    $lockCredential();
                }
                // A failed lock must leave the audit outside the optional claim transaction.
                app(BrainUsageTotalsService::class)->shareOrganisation($organisationId, shouldWait: false);
            } catch (Throwable $failure) {
                DB::rollBack($previousLevel);

                throw $failure;
            }
            $this->lessonTransactionLevel = $previousLevel;

            return true;
        }, when: McpDatabaseTimeoutException::isLockBusy(...));
    }

    public function measure(Closure $handle): mixed
    {
        $attributes = request()->attributes;
        $attributes->set(self::ATTRIBUTE, $this);

        try {
            try {
                $response = $handle();
            } catch (Throwable $failure) {
                // A failed answer can still have an admitted read to audit.
                $this->writeWithoutMeasurement();

                throw $failure;
            }
            if (! $response instanceof ResponseFactory || ($payload = $response->getStructuredContent()) === null
                || $response->responses()->contains(static fn (Response $part): bool => $part->isError())) {
                $this->writeWithoutMeasurement();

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

            $this->measurement = [
                self::ESTIMATE => $estimate,
                'response_omitted_count' => ($payload['context_delta'] ?? null) !== 'omissions' && is_int($payload['omitted_count'] ?? null)
                    ? $payload['omitted_count'] : null,
                'response_release' => $this->release(),
            ];
            foreach ($this->audits as [$write]) {
                $write($this->measurement, $this->lessonTransactionLevel !== null);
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

    private function writeWithoutMeasurement(): void
    {
        if ($this->lessonTransactionLevel !== null && DB::transactionLevel() > $this->lessonTransactionLevel) {
            DB::rollBack($this->lessonTransactionLevel);
        }

        foreach ($this->audits as [$write]) {
            $write(null, false);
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
