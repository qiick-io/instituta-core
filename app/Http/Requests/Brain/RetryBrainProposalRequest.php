<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use Illuminate\Foundation\Http\FormRequest;

/** Carries the failed attempt the reviewer saw on the proposal detail page. */
final class RetryBrainProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'attempt' => ['required', 'integer', 'min:0'],
        ];
    }

    public function failedAttempt(): int
    {
        return $this->integer('attempt');
    }
}
