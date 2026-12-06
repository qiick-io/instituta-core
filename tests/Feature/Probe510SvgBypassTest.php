<?php

declare(strict_types=1);

// Round-2 probes: branding no longer accepts SVG, so every former bypass payload is rejected.

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

/**
 * True when the SVG fails the same raster-only mime rules as UpdateAppearanceSettingsRequest.
 */
function svgBrandingRejected(string $svg, string $encoding = 'UTF-8'): bool
{
    $path = tempnam(sys_get_temp_dir(), 'svgprobe');
    file_put_contents($path, $encoding === 'UTF-8' ? $svg : mb_convert_encoding($svg, $encoding, 'UTF-8'));
    $file = new UploadedFile($path, 'logo.svg', null, null, true);

    return Validator::make(
        ['project_logo' => $file],
        ['project_logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:1024']],
    )->fails();
}

dataset('unsafe svgs', [
    'plain script' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    'upper case' => ['<svg xmlns="http://www.w3.org/2000/svg"><SCRIPT>alert(1)</SCRIPT></svg>'],
    'namespaced script' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></svg>'],
    'entity-built script' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "&#60;script&#62;alert(1)&#60;/script&#62;">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>'],
    'entity-encoded javascript href' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="&#106;avascript:alert(1)"><rect width="9" height="9"/></a></svg>'],
    'tab in javascript href' => ['<svg xmlns="http://www.w3.org/2000/svg"><a href="java&#x09;script:alert(1)"><rect width="9" height="9"/></a></svg>'],
    'onload handler' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'],
    'foreignObject mixed case' => ['<svg xmlns="http://www.w3.org/2000/svg"><FOREIGNOBJECT><body xmlns="http://www.w3.org/1999/xhtml"/></FOREIGNOBJECT></svg>'],
    'xlink external' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="https://evil.test/x.png"/></svg>'],
    'protocol-relative href' => ['<svg xmlns="http://www.w3.org/2000/svg"><image href="//evil.test/x.png"/></svg>'],
    'data uri html' => ['<svg xmlns="http://www.w3.org/2000/svg"><a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=="><rect width="9" height="9"/></a></svg>'],
    'data uri svg in use' => ['<svg xmlns="http://www.w3.org/2000/svg"><use href="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+"/></svg>'],
    'css url in style attr' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect style="fill:url(https://evil.test/p)" width="9" height="9"/></svg>'],
    'css @import' => ['<svg xmlns="http://www.w3.org/2000/svg"><style>@import url(https://evil.test/a.css);</style></svg>'],
    'animate to javascript' => ['<svg xmlns="http://www.w3.org/2000/svg"><a><animate attributeName="href" values="javascript:alert(1)"/><rect width="9" height="9"/></a></svg>'],
    'iframe' => ['<svg xmlns="http://www.w3.org/2000/svg"><iframe src="x"/></svg>'],
]);

it('rejects every unsafe svg branding probe', function (string $svg): void {
    expect(svgBrandingRejected($svg))->toBeTrue();
})->with('unsafe svgs');

it('rejects a UTF-16 encoded scripted svg', function (): void {
    expect(svgBrandingRejected("\u{FEFF}".'<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'UTF-16LE'))->toBeTrue();
});

it('rejects a clean svg with an internal gradient reference', function (): void {
    expect(svgBrandingRejected('<svg xmlns="http://www.w3.org/2000/svg"><defs><linearGradient id="g"/></defs><rect fill="url(#g)" width="9" height="9"/></svg>'))->toBeTrue();
});
