<?php

declare(strict_types=1);

namespace App\Http\Requests\Brain;

use App\Services\StepUp\InstitutaStepUpService;
use Illuminate\Foundation\Http\FormRequest;

/** The suspension identifies its target through the current review URL. */
final class SuspendAgentLessonRequest extends FormRequest
{
    public function authorize(InstitutaStepUpService $sessions): bool
    {
        return $sessions->allowsBrowserSession($this);
    }
}
