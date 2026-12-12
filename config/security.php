<?php

declare(strict_types=1);

/**
 * Browser defense headers for the Inertia/web stack.
 *
 * There is no off switch: every web response carries these headers, and operators tune the
 * values below. HSTS belongs on the reverse proxy. The default script policy uses a response nonce
 * shared with Vite. SECURITY_CSP can use the {nonce} placeholder to keep that binding.
 * Copied from externa-core `config/security.php` (microphone self for parity;
 * no AI voice in Instituta yet).
 */
return [

    'x_frame_options' => env('SECURITY_X_FRAME_OPTIONS', 'DENY'),

    'referrer_policy' => env('SECURITY_REFERRER_POLICY', 'strict-origin-when-cross-origin'),

    /*
    | Restrict powerful browser features. Microphone stays allowed for self
    | to match externa-core defaults; set `microphone=()` via
    | SECURITY_PERMISSIONS_POLICY to turn it off.
    */
    'permissions_policy' => env(
        'SECURITY_PERMISSIONS_POLICY',
        'camera=(), microphone=(self), geolocation=(), payment=(), usb=()',
    ),

    /*
    | Full Content-Security-Policy. Use {nonce} in a custom nonce-source expression.
    */
    'csp' => env('SECURITY_CSP'),

];
