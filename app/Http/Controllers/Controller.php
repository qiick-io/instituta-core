<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    /**
     * Two requests can both pass the unique rule before either is stored. The one that comes second
     * gets the message of the rule instead of an error page.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @return TResult
     *
     * @throws ValidationException
     */
    protected function refusingTaken(string $field, string $table, Closure $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getSql(), $table)) {
                throw $exception;
            }

            throw ValidationException::withMessages([$field => __('validation.unique', ['attribute' => $field])]);
        }
    }
}
