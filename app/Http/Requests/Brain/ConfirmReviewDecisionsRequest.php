<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Actions\PrepareReviewDecisionsAction;
use App\Models\ReviewDecisionSet;
use Illuminate\Foundation\Http\FormRequest;

/** The entries a person left ticked. The decisions themselves come from the stored set. */
final class ConfirmReviewDecisionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $decisionSet = $this->route('decisionSet');
        abort_unless($decisionSet instanceof ReviewDecisionSet && $decisionSet->user_id === $this->user('web')?->id, 404);

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'entry_ids' => ['required', 'array', 'list', 'min:1', 'max:'.PrepareReviewDecisionsAction::MAX_ENTRIES],
            'entry_ids.*' => ['required', 'string', 'uuid', 'distinct:strict'],
        ];
    }
}
