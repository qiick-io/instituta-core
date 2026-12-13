<?php

declare(strict_types=1);

use App\Models\ApiKey;

it('matches an IPv4-mapped address on either side as its IPv4 form, without widening the mapped block', function (string $clientIp, array $allowlist, bool $isAllowed): void {
    $apiKey = new ApiKey;
    $apiKey->ip_allowlist = $allowlist;

    expect($apiKey->allowsIp($clientIp))->toBe($isAllowed);
})->with([
    // Stored before the form refused mapped entries: the same host arriving as native IPv4.
    'mapped entry, ipv4 client' => ['203.0.113.5', ['::ffff:203.0.113.5'], true],
    'mapped entry in hex, ipv4 client' => ['203.0.113.5', ['::ffff:cb00:7105'], true],
    'mapped /120, ipv4 client inside' => ['203.0.113.77', ['::ffff:203.0.113.0/120'], true],
    'mapped /120, ipv4 client outside' => ['198.51.100.7', ['::ffff:203.0.113.0/120'], false],
    'mapped entry, other ipv4 client' => ['203.0.113.6', ['::ffff:203.0.113.5'], false],
    'mapped client, ipv4 entry' => ['::ffff:203.0.113.5', ['203.0.113.5'], true],
    // The whole mapped block must not become IPv4 /0.
    'mapped /96, ipv4 client' => ['203.0.113.5', ['::ffff:0:0/96'], false],
    'mapped /96, mapped client keeps its raw match' => ['::ffff:203.0.113.5', ['::ffff:0:0/96'], true],
    'mapped /80, ipv4 client' => ['203.0.113.5', ['::ffff:0:0/80'], false],
    'ipv4-compatible entry, ipv4 client' => ['203.0.113.5', ['::203.0.113.5'], false],
    'plain ipv4 cidr' => ['203.0.113.5', ['203.0.113.0/24'], true],
    'plain ipv6 miss' => ['2001:db9::1', ['2001:db8::/32'], false],
    'empty allowlist' => ['203.0.113.5', [], true],
]);
