<?php

declare(strict_types=1);

namespace App\Brain\Scanners;

/**
 * Minimal secret / PII scanner. On a match, the file is skipped and only the
 * reason is recorded — never the matched substring.
 */
final class SecretPiiScanner
{
    /** Reserved documentation and testing domains from RFC 2606. */
    private const string DOCUMENTATION_ROOT_DOMAIN = 'example\.(?:com|net|org)';

    private const string DOCUMENTATION_TLD = '(?:example|invalid|test)';

    private const string DOCUMENTATION_DOMAIN = '(?:[a-z0-9-]+\.)*(?:'.self::DOCUMENTATION_ROOT_DOMAIN.'|[a-z0-9-]+\.'.self::DOCUMENTATION_TLD.')';

    private const string EMAIL_DOMAIN_CHARACTER = '[\p{L}\p{M}\p{N}-]';

    private const string EMAIL_DOMAIN_LABEL = '[\p{L}\p{N}](?:'.self::EMAIL_DOMAIN_CHARACTER.'{0,61}[\p{L}\p{M}\p{N}])?';

    private const string EMAIL_DOMAIN_CONTINUATION = self::EMAIL_DOMAIN_CHARACTER.'|\.+'.self::EMAIL_DOMAIN_CHARACTER;

    private const string EMAIL_DOCUMENTATION_DOMAIN = '(?:'.self::EMAIL_DOMAIN_LABEL.'\.){0,126}'
        .'(?:'.self::DOCUMENTATION_ROOT_DOMAIN.'|'.self::EMAIL_DOMAIN_LABEL.'\.'.self::DOCUMENTATION_TLD.')';

    private const string URL_SCHEME = '[a-z][a-z0-9+.-]*://';

    private const int IBAN_PREFIX_LENGTH = 4;

    private const int IBAN_CHECKSUM_MODULUS = 97;

    /** @var array<string, int> Country lengths from the SWIFT IBAN Registry, release 103. */
    private const array IBAN_LENGTH_BY_COUNTRY = [
        'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28, 'BA' => 20,
        'BE' => 16, 'BG' => 22, 'BH' => 22, 'BI' => 27, 'BR' => 29, 'BY' => 28,
        'CH' => 21, 'CR' => 22, 'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DJ' => 27,
        'DK' => 18, 'DO' => 28, 'EE' => 20, 'EG' => 29, 'ES' => 24, 'FI' => 18,
        'FK' => 18, 'FO' => 18, 'FR' => 27, 'GB' => 22, 'GE' => 22, 'GI' => 23,
        'GL' => 18, 'GR' => 27, 'GT' => 28, 'HN' => 28, 'HR' => 21, 'HU' => 28,
        'IE' => 22, 'IL' => 23, 'IQ' => 23, 'IS' => 26, 'IT' => 27, 'JO' => 30,
        'KW' => 30, 'KZ' => 20, 'LB' => 28, 'LC' => 32, 'LI' => 21, 'LT' => 20,
        'LU' => 20, 'LV' => 21, 'LY' => 25, 'MC' => 27, 'MD' => 24, 'ME' => 22,
        'MK' => 19, 'MN' => 20, 'MR' => 27, 'MT' => 31, 'MU' => 30, 'NI' => 28,
        'NL' => 18, 'NO' => 15, 'OM' => 23, 'PK' => 24, 'PL' => 28, 'PS' => 29,
        'PT' => 25, 'QA' => 29, 'RO' => 24, 'RS' => 22, 'RU' => 33, 'SA' => 24,
        'SC' => 31, 'SD' => 18, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27,
        'SO' => 23, 'ST' => 25, 'SV' => 28, 'TL' => 23, 'TN' => 24, 'TR' => 26,
        'UA' => 29, 'VA' => 22, 'VG' => 24, 'XK' => 20, 'YE' => 30,
    ];

    /**
     * Consume only complete structured numbers before trying the phone rule.
     * Unlabelled numbers that could still be phone numbers stay subject to the scan.
     */
    private const string PHONE_PATTERN = <<<'REGEX'
        ~
        (?:
            \b\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])(?=T\d|\b)
            | \b(?:v|version\h*[:=]?\h*v?)\d{1,10}(?:\.\d{1,10}){2,3}\b(?!\.\d)
            | (?<![\w.])\d{1,10}(?:\.\d{1,10}){2,3}-(?:dev|alpha|beta|rc)(?:[.-]?\d{1,10})?\b
            | \b(?:DE\h+)?\**30\h+20(?:0[89]|[1-9]\d)\h+\d{3}\h*\d{3}\.\d\b(?!\.\d)
            | \b(?:(?:DPMA|Registernummer|registry\h+number)\h*[:=]\h*(?:DE\h+)?
                | DE\h+word\h+mark\h+[\w-]{1,64}\h+)
                \**30\h+20(?:0[89]|[1-9]\d)\h+\d{3}\h*\d{3}\b(?!\.\d)
            | \bviewBox(?:\h*=\h*["']|\h+`)\d+(?:\h+\d+){3}\b
            | (?<![\w.])(?:(?:25[0-5]|2[0-4]\d|1\d{2}|[1-9]?\d)\.){3}
                (?:25[0-5]|2[0-4]\d|1\d{2}|[1-9]?\d)(?!\w|\.\d)
            | (?<![\w.])(?:0[0-3][0-7]{2}\.){3}0[0-3][0-7]{2}(?!\w|\.\d)
        )(*SKIP)(*F)
        | (?<![\w+])(?:\+[1-9]\d{6,14}|00(?:39|49)(?:[.\h-]?\d){5,13})(?!\w)
        | (?<!\w)(?:\+\d{1,3}[\s.-])?(?:\(?\d{2,4}\)?[\s.-])\d{3,4}[\s.-]\d{3,4}(?!\w)
        ~ix
        REGEX;

    /**
     * @var list<array{reason: string, pattern: string}>
     */
    private array $rules = [
        ['reason' => 'private_key', 'pattern' => '/-----BEGIN (?:(?:RSA|EC|OPENSSH|ENCRYPTED) )?PRIVATE KEY-----/'],
        ['reason' => 'api_token', 'pattern' => '/\b(?:sk|pk|api|ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}\b/'],
        ['reason' => 'api_token', 'pattern' => '/\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{20,}\b/'],
        ['reason' => 'api_token', 'pattern' => '/\bgithub_pat_[A-Za-z0-9_]{20,}\b/'],
        ['reason' => 'api_token', 'pattern' => '/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/'],
        [
            'reason' => 'api_token',
            'pattern' => '~\b(?:aws[_ -]?)?secret[_ -]?access[_ -]?key["\']?\h*[:=]\h*["\']?[A-Za-z0-9/+=]{40}(?![A-Za-z0-9/+=])~i',
        ],
        [
            'reason' => 'api_token',
            'pattern' => '/\beyJ[A-Za-z0-9_-]++\.(?:[A-Za-z0-9_-]++\.[A-Za-z0-9_-]*+|\.[A-Za-z0-9_-]++\.[A-Za-z0-9_-]++\.[A-Za-z0-9_-]++)(?![A-Za-z0-9_-])/',
        ],
        ['reason' => 'env_assignment', 'pattern' => '/^(?:export\s+)?[A-Z][A-Z0-9_]*(?:SECRET|TOKEN|PASSWORD|API_KEY)\s*=\s*\S+/m'],
        [
            'reason' => 'password_in_url',
            'pattern' => '~'.self::URL_SCHEME
                .'(?:user:pass@'.self::DOCUMENTATION_DOMAIN.'(?::\d+)?(?=[/?#]|[\s`"\')>\]}]|\z)'
                .'|u:p@host/(?=[\s`"\')>\]}]|\z))(*SKIP)(*F)'
                .'|'.self::URL_SCHEME.'[^:/\s]*+:[^/\s]+@~i',
        ],
        [
            'reason' => 'email_address',
            'pattern' => '~(?<![\p{L}\p{M}\p{N}._%+-])[\p{L}\p{M}\p{N}._%+-]+@'
                .'(?!(?:'.self::EMAIL_DOCUMENTATION_DOMAIN.'|users\.noreply\.github\.com)(?!'.self::EMAIL_DOMAIN_CONTINUATION.'))'
                .'(?:'.self::EMAIL_DOMAIN_LABEL.'\.){1,126}(?:xn--[a-z0-9-]{1,59}|[\p{L}\p{M}]{2,63})'
                .'(?!'.self::EMAIL_DOMAIN_CONTINUATION.')~iur',
        ],
        ['reason' => 'phone_number', 'pattern' => self::PHONE_PATTERN],
    ];

    /**
     * Path hygiene rules (basename / path segment).
     *
     * @var list<string>
     */
    private array $pathRules = [
        'vendor/',
        'node_modules/',
        '.claude/',
        '.git/',
        '.env',
        '.env.local',
        '.env.production',
    ];

    public function skipReasonForPath(string $relativePath): ?string
    {
        $normalized = str_replace('\\', '/', strtolower($relativePath));

        foreach ($this->pathRules as $rule) {
            if ($normalized === rtrim($rule, '/') || str_contains($normalized, $rule) || str_ends_with($normalized, '/'.rtrim($rule, '/'))) {
                return 'path_hygiene:'.$rule;
            }
        }

        $basename = basename($normalized);
        if (str_starts_with($basename, '.') && str_contains($basename, 'env')) {
            return 'path_hygiene:.env';
        }

        return null;
    }

    /**
     * An incomplete scan withholds the file and reports only the rule's reason code.
     */
    public function skipReasonForContent(string $contents): ?string
    {
        foreach ($this->rules as $rule) {
            if (preg_match($rule['pattern'], $contents) !== 0) {
                return 'secret_pii:'.$rule['reason'];
            }
        }

        return $this->hasCompactIban($contents) ? 'secret_pii:iban' : null;
    }

    /**
     * The ISO 13616 MOD 97-10 check distinguishes compact account numbers from unrelated identifiers.
     */
    private function hasCompactIban(string $contents): bool
    {
        if (preg_match_all('/\b[A-Z]{2}\d{2}[A-Z0-9]{11,30}\b/i', $contents, $matches) === false) {
            return true;
        }

        foreach ($matches[0] as $candidate) {
            $candidate = strtoupper($candidate);
            $country = substr($candidate, 0, 2);

            if (strlen($candidate) !== (self::IBAN_LENGTH_BY_COUNTRY[$country] ?? null)) {
                continue;
            }

            $checkOrder = substr($candidate, self::IBAN_PREFIX_LENGTH).substr($candidate, 0, self::IBAN_PREFIX_LENGTH);
            $remainder = 0;

            foreach (str_split($checkOrder) as $character) {
                $value = (int) base_convert($character, 36, 10);
                $remainder = ($remainder * ($value < 10 ? 10 : 100) + $value) % self::IBAN_CHECKSUM_MODULUS;
            }

            if ($remainder === 1) {
                return true;
            }
        }

        return false;
    }
}
