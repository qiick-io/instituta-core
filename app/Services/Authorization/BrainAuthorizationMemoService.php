<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Closure;
use Illuminate\Http\Request;

/** Reuses authorization inputs within the current HTTP request and local access epoch. */
final class BrainAuthorizationMemoService
{
    private const string ATTRIBUTE = 'instituta.brain_authorization_memo';

    private const int ENTRY_LIMIT = 128;

    private int $epoch = 0;

    /** @var array<string, mixed> */
    private array $entries = [];

    /**
     * @template TValue
     *
     * @param  array<mixed>  $identity
     * @param  Closure(): TValue  $resolve
     * @return TValue
     */
    public static function remember(array $identity, Closure $resolve): mixed
    {
        $request = app(Request::class);
        $memo = $request->attributes->get(self::ATTRIBUTE);
        if ($request->route() === null && ! $memo instanceof self) {
            return $resolve();
        }

        if (! $memo instanceof self) {
            $memo = new self;
            $request->attributes->set(self::ATTRIBUTE, $memo);
        }

        // Grant and credential validity windows are evaluated to the second.
        $key = serialize([$memo->epoch, now()->getTimestamp(), $identity]);
        if (array_key_exists($key, $memo->entries)) {
            /** @var TValue */
            return $memo->entries[$key];
        }

        if (count($memo->entries) >= self::ENTRY_LIMIT) {
            $memo->entries = [];
        }

        return $memo->entries[$key] = $resolve();
    }

    /**
     * Gives one worker operation the same memo lifetime as an HTTP request.
     * Each write transaction still advances the access epoch after acquiring its locks.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $operation
     * @return TValue
     */
    public static function forOperation(Closure $operation): mixed
    {
        $request = app(Request::class);
        $previous = $request->attributes->get(self::ATTRIBUTE);
        $request->attributes->set(self::ATTRIBUTE, new self);

        try {
            return $operation();
        } finally {
            $request->attributes->set(self::ATTRIBUTE, $previous);
        }
    }

    public static function advance(Request $request): void
    {
        $memo = $request->attributes->get(self::ATTRIBUTE);
        if ($memo instanceof self) {
            $memo->epoch++;
            $memo->entries = [];
        }
    }
}
