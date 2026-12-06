<?php

declare(strict_types=1);

/**
 * Default Instituta transactional email copy (en).
 * Instance admins may override these per locale in Settings → Mail.
 */
return [

    'verification' => [
        'subject' => 'Verify your email address',
        'body' => 'Please click the button below to verify your email address on {{app_name}}.

If you did not create an account on {{app_name}}, you can ignore this email.',
        'action_label' => 'Verify email address',
    ],

    'reset' => [
        'subject' => 'Reset your password',
        'body' => 'You are receiving this email because we received a password reset request for your {{app_name}} account.

This password reset link will expire in {{expire_minutes}} minutes.

If you did not request a password reset on {{app_name}}, no further action is required.',
        'action_label' => 'Reset password',
    ],

    'invitation' => [
        'subject' => 'You are invited to {{organization_name}}',
        'body' => 'You have been invited to join the organisation {{organization_name}} on {{app_name}}.

This link expires. If you did not expect this email, you can ignore it.',
        'action_label' => 'Accept invitation',
    ],

];
