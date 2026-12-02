<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PersonalDataExportService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/**
 * Settings → Profile → Export my data (fleet F37, GDPR Art. 15 / 20): the signed-in person's own
 * data as a JSON download. Only ever the current user; the route asks for the password again and
 * is throttled, because the file holds everything Instituta knows about them.
 */
class PersonalDataExportController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, PersonalDataExportService $exports): JsonResponse
    {
        $document = $exports->export($user, 'profile', $user);
        $filename = 'instituta-personal-data-'.now()->utc()->format('Y-m-d').'.json';

        return response()->json($document, 200, [
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
