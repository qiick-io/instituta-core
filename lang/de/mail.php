<?php

declare(strict_types=1);

/**
 * Default Instituta transactional email copy (de).
 * Instance admins may override these per locale in Settings → Mail.
 */
return [

    'verification' => [
        'subject' => 'E-Mail-Adresse bestätigen',
        'body' => 'Bitte klicken Sie auf die Schaltfläche unten, um Ihre E-Mail-Adresse auf {{app_name}} zu bestätigen.

Wenn Sie kein Konto auf {{app_name}} erstellt haben, können Sie diese E-Mail ignorieren.',
        'action_label' => 'E-Mail bestätigen',
    ],

    'reset' => [
        'subject' => 'Passwort zurücksetzen',
        'body' => 'Sie erhalten diese E-Mail, weil für Ihr {{app_name}}-Konto eine Passwortzurücksetzung angefordert wurde.

Dieser Link läuft in {{expire_minutes}} Minuten ab.

Wenn Sie keine Zurücksetzung auf {{app_name}} angefordert haben, ist keine weitere Aktion erforderlich.',
        'action_label' => 'Passwort zurücksetzen',
    ],

    'invitation' => [
        'subject' => 'Einladung zu {{organization_name}}',
        'body' => 'Sie wurden eingeladen, der Organisation {{organization_name}} auf {{app_name}} beizutreten.

Dieser Link läuft ab. Wenn Sie diese E-Mail nicht erwartet haben, können Sie sie ignorieren.',
        'action_label' => 'Einladung annehmen',
    ],

];
