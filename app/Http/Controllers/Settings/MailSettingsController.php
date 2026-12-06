<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsInstanceSettingsUpdateTrait;
use App\Http\Requests\Settings\UpdateInstanceEmailTemplatesRequest;
use App\Services\EmailTemplateService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Instance → Mail: transactional email templates (and later SMTP/sender) for instance admins.
 */
final class MailSettingsController extends Controller
{
    use LogsInstanceSettingsUpdateTrait;

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly EmailTemplateService $emailTemplates,
    ) {}

    public function edit(Request $request): Response
    {
        $tab = $request->query('tab') === 'delivery' ? 'delivery' : 'templates';

        return Inertia::render('settings/mail', [
            'templates' => $this->emailTemplates->forEdit(),
            'defaults' => $this->emailTemplates->defaultsForEdit(),
            'placeholders' => $this->emailTemplates->placeholdersForEdit(),
            'availableLocales' => config('i18n.available_locales'),
            'tab' => $tab,
        ]);
    }

    public function update(UpdateInstanceEmailTemplatesRequest $request): RedirectResponse
    {
        $values = $request->settings();
        $this->settings->save($values);
        $this->logInstanceSettingsUpdate($request, 'email-templates', $values);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('instance.mail.edit');
    }
}
