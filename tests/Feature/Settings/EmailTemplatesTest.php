<?php

declare(strict_types=1);

use App\Enums\EmailTemplateTypeEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use App\Services\EmailTemplateService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

function emailTemplatesAdmin(): User
{
    return grantInstanceSuperAdmin(User::factory()->create());
}

it('exposes branded default templates for every type and locale', function (): void {
    $service = app(EmailTemplateService::class);

    foreach (EmailTemplateTypeEnum::cases() as $type) {
        foreach (['en', 'it', 'de'] as $locale) {
            $template = $service->defaultFor($type, $locale);

            expect($template->subject)->not->toBeEmpty()
                ->and($template->body)->toContain('{{app_name}}')
                ->and($template->actionLabel)->not->toBeEmpty();
        }
    }
});

it('shows the mail templates page to instance admins with defaults', function (): void {
    $this->actingAs(emailTemplatesAdmin())
        ->get(route('instance.mail.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/mail')
            ->has('templates.verification.en.subject')
            ->has('defaults.verification.en.subject')
            ->has('placeholders.verification')
            ->has('availableLocales'));
});

it('keeps the mail page from users who are not instance admins', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('instance.mail.edit'))
        ->assertForbidden();
});

it('saves email template overrides and keeps every previously empty locale field', function (): void {
    $payload = [
        'templates' => [],
    ];

    foreach (EmailTemplateTypeEnum::values() as $type) {
        foreach (['en', 'it', 'de'] as $locale) {
            $payload['templates'][$type][$locale] = [
                'subject' => $type === 'verification' && $locale === 'en' ? 'Please verify' : '',
                'body' => $type === 'verification' && $locale === 'en'
                    ? "Hello {{user_name}},\n\nConfirm on {{app_name}}."
                    : '',
                'action_label' => $type === 'verification' && $locale === 'en' ? 'Verify now' : '',
            ];
        }
    }

    $this->actingAs(emailTemplatesAdmin())
        ->put(route('instance.mail.update'), $payload)
        ->assertRedirect(route('instance.mail.edit'));

    $resolved = app(EmailTemplateService::class)->resolve(EmailTemplateTypeEnum::Verification, 'en');

    expect($resolved->subject)->toBe('Please verify')
        ->and($resolved->actionLabel)->toBe('Verify now');
});

it('uses saved overrides for invitation notifications', function (): void {
    Notification::fake();

    app(SettingsRepositoryService::class)->save([
        'email_templates' => [
            'invitation' => [
                'en' => [
                    'subject' => 'Join {{organization_name}} now',
                    'body' => 'Welcome to {{app_name}}.',
                    'action_label' => 'Open invite',
                ],
            ],
        ],
    ]);

    $org = Organisation::factory()->create(['name' => 'Acme Org']);
    $user = User::factory()->create();

    $user->notify(new OrganisationInvitationNotification($org, 'https://example.test/invite', 'en'));

    Notification::assertSentTo($user, OrganisationInvitationNotification::class, function (OrganisationInvitationNotification $notification) use ($user): bool {
        $mail = $notification->toMail($user);

        return $mail->subject === 'Join Acme Org now';
    });
});
