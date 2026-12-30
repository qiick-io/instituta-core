<?php

declare(strict_types=1);

namespace App\Brain\Scanners;

use App\Brain\Data\SensitiveContentData;

/**
 * Detects secrets and personal data independently so source approval can only affect the latter.
 * Only rule codes leave the scanner.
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
            | \b[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\b
            | \b(?:v|version\h*[:=]?\h*v?)\d{1,10}(?:\.\d{1,10}){2,3}\b(?!\.\d)
            | (?<![\w.])\d{1,10}(?:\.\d{1,10}){2,3}-(?:dev|alpha|beta|rc)(?:[.-]?\d{1,10})?\b
            | \bviewBox(?:\h*=\h*["']|\h+`)\d+(?:\h+\d+){3}\b
            | (?<![\w.])(?:(?:25[0-5]|2[0-4]\d|1\d{2}|[1-9]?\d)\.){3}
                (?:25[0-5]|2[0-4]\d|1\d{2}|[1-9]?\d)(?!\w|\.\d)
            | (?<![\w.])(?:0[0-3][0-7]{2}\.){3}0[0-3][0-7]{2}(?!\w|\.\d)
        )(*SKIP)(*F)
        | (?<![\w+])(?:\+[1-9]\d{6,14}|00(?:39|49)(?:[.\h-]?\d){5,13})(?!\w)
        | (?<!\w)(?:\+\d{1,3}[\s.-])?(?:\(?\d{2,4}\)?[\s.-])\d{3,4}[\s.-]\d{3,4}(?!\w)
        ~ix
        REGEX;

    private const string TRADEMARK_NUMBER = '\b30\h+20(?:0[89]|[1-9]\d)\h+\d{3}\h*\d{3}';

    private const string TRADEMARK_CONTEXT = '~\b(?:trade\h*marks?|word\h+marks?|dpma|registernummer|registry\h+number|markenregister)\b~i';

    private const string PHONE_CONTEXT = '~(?<![\p{L}\p{N}])(?:tel|telephone|téléphone|telefono|telefon(?:nummer|nr)?|phone|ph|fax|mobil(?:e)?|cell(?:ulare)?|call|dial|sms|handy(?:nummer)?|rufnummer|kontakt|contact|office|whatsapp)(?![\p{L}\p{N}])~iu';

    /**
     * @var list<array{reason: string, pattern: string}>
     */
    private const array SECRET_RULES = [
        ['reason' => 'private_key', 'pattern' => '/-----BEGIN (?:(?:RSA|DSA|EC|OPENSSH|ENCRYPTED|PGP) )?PRIVATE KEY(?: BLOCK)?-----/'],
        ['reason' => 'api_token', 'pattern' => '/\b(?:sk|pk|api|ek|excubia|ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}\b/'],
        ['reason' => 'api_token', 'pattern' => '/\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{20,}\b/'],
        // Keys of every qiick product (ins, exc, sig, ext) and of an instance with its own prefix. The rule above has the older ek_ and excubia_ tokens.
        ['reason' => 'api_token', 'pattern' => '/(?<![A-Za-z0-9])[a-z][a-z0-9]{1,15}_(?:live|test)_[A-Za-z0-9]{32,}(?![A-Za-z0-9])/i'],
        ['reason' => 'api_token', 'pattern' => '/\b(?:sk-(?:ant|proj)|xox[a-z]|xapp|glpat)-(?=[A-Za-z_-]*\d)[A-Za-z0-9_-]{16,}/'],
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
        ['reason' => 'env_assignment', 'pattern' => '/^\h*(?:export\h+)?(?:[A-Z][A-Z0-9_]*)?(?:SECRET|TOKEN|PASSWORD|API_KEY)\h*=\h*\S+/im'],
        [
            'reason' => 'credential_assignment',
            'pattern' => '~(?:^\h*(?:(?:[-+*]|\d+[.)])\h+)?|[,{]\h*)'
                .'(?:(?:const|let|var|export)\h+)?(?:\*\*|__)?[$"\x27]?'
                .'(?:password|passwd|api[_-]?key|access[_-]?token|client[_-]?secret)["\x27]?'
                .'(?:\*\*|__)?\h*[:=](?:\*\*|__)?\h*["\x27]?[^\s"\x27,}]+~im',
        ],
        ['reason' => 'authorization_header', 'pattern' => '~\bauthorization["\x27]?\h*:\h*["\x27]?(?:basic|bearer)\h+[a-z0-9._\~+/-]+~im'],
        [
            'reason' => 'password_in_url',
            'pattern' => '~'.self::URL_SCHEME
                .'(?:user:pass@'.self::DOCUMENTATION_DOMAIN.'(?::\d+)?(?=[/?#]|[\s`"\')>\]}]|\z)'
                .'|u:p@host/(?=[\s`"\')>\]}]|\z))(*SKIP)(*F)'
                .'|'.self::URL_SCHEME.'[^:/\s]*+:[^/\s]+@'
                .'|https?://[^:/\s?#]+@~i',
        ],
    ];

    /**
     * Credentials anywhere in a sentence. A masked value or a plain status such as "password: missing" passes.
     */
    private const string INLINE_CREDENTIAL = <<<'REGEX'
        ~
        (?:
            (?:pass(?:word|wd|phrase|wort)|pwd|kennwort|secret|token|credentials?|cookie|(?:session|sess)[_-]?id
                | (?:api|access|private|secret|signing|encryption|app|master)[\h_-]?key | api[\h_-]?schlüssel | chiave\h+api)
            | (?<![\p{L}\p{N}])(?:[\p{L}\p{N}]+_)?pass(?=["'\h]*=)
            | (?<![\p{L}\p{N}])(?-i:[A-Z][A-Z0-9_]*_KEYS?)
        )
        ["'*_)\]]*\h*(?:=>|:=|[:=])\h*["'*_(\[]*
        (?!(?:\*{3,}|x{3,}|redacted|masked|hidden|removed|required|missing|invalid|expired|empty|unset|null|none|not\h+set)(?![\p{L}\p{N}_-]))
        [^\s"'*_(\[)\],;.]
        | (?<![\p{L}\p{N}])(?:bearer|basic|password|passwd|passwort|secret|token|api[\h_-]?key)\h+(?:(?:is|was|ist|war|è|era)\h+)?["']?
          (?:(?=[^\s]*\p{N})(?=[^\s]*\p{L})[^\s"']{8,} | (?-i:(?=[^\s]*[a-z][^\s]*[A-Z]))[A-Za-z0-9+/_.=-]{12,})
        | (?<![\p{L}\p{N}])base64:[a-z0-9+/]{16,}
        | (?<![\p{L}\p{N}])bearer\h+[a-z0-9+/_.\~=-]{16,}
        ~ixu
        REGEX;

    /** @var list<array{reason: string, pattern: string}> */
    private const array PERSONAL_DATA_RULES = [
        [
            'reason' => 'email_address',
            'pattern' => '~(?<![\p{L}\p{M}\p{N}._%+-])[\p{L}\p{M}\p{N}._%+-]+@'
                .'(?!(?:'.self::EMAIL_DOCUMENTATION_DOMAIN.'|users\.noreply\.github\.com)(?!'.self::EMAIL_DOMAIN_CONTINUATION.'))'
                .'(?:'.self::EMAIL_DOMAIN_LABEL.'\.){1,126}(?:xn--[a-z0-9-]{1,59}|[\p{L}\p{M}]{2,63})'
                .'(?!'.self::EMAIL_DOMAIN_CONTINUATION.')~iur',
        ],
        ['reason' => 'phone_number', 'pattern' => self::PHONE_PATTERN],
        [
            'reason' => 'postal_address',
            'pattern' => '~\b(?:'
                .'\d{1,6}\h+(?!(?-i:the\h+(?:other|same)\h+way)\b)(?:[\p{L}][\p{L}\x27.-]*\h+){1,6}(?:street|st|road|rd|avenue|ave|lane|ln|drive|dr|boulevard|blvd|court|ct|way)\b'
                // English prose uses “via” as a preposition before version numbers and durations.
                .'|via\h+(?!(?-i:the)\h)(?:(?!(?-i:or|from|up\h+to)\h)[\p{L}][\p{L}\x27.-]*\h+){1,6}\d{1,6}\b'
                .'|(?:viale|piazza|corso|rue)\h+(?:[\p{L}][\p{L}\x27.-]*\h+){1,6}\d{1,6}\b'
                .'|[\p{L}]+(?:straße|strasse|weg|platz)\h+\d{1,6}\p{L}?\b'
                .')~iu',
        ],
    ];

    /**
     * Folders where editors keep settings, plugin data and deleted notes. Plugin data can hold keys and tokens.
     */
    public const array TOOL_FOLDERS = ['.vscode', '.idea', '.vs', '.fleet', '.zed', '.history'];

    /** Tool folders whose name can continue, such as `.obsidian-mobile` and `.Trash-1000`. */
    public const array TOOL_FOLDER_PREFIXES = ['.obsidian', '.trash'];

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

        foreach (array_slice(explode('/', $normalized), 0, -1) as $folder) {
            $toolFolder = in_array($folder, self::TOOL_FOLDERS, true) ? $folder
                : array_find(self::TOOL_FOLDER_PREFIXES, static fn (string $prefix): bool => str_starts_with($folder, $prefix));
            if ($toolFolder !== null) {
                return 'path_hygiene:'.$toolFolder.'/';
            }
        }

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

    /** A failed scan counts as a match. */
    public function hasInlineCredential(#[\SensitiveParameter] string $contents): bool
    {
        return preg_match(self::INLINE_CREDENTIAL, $contents) !== 0;
    }

    /**
     * An incomplete scan withholds the file and reports only the rule's reason code.
     */
    public function skipReasonForContent(string $contents): ?string
    {
        return $this->classify($contents)->skipReason();
    }

    public function classify(string $contents): SensitiveContentData
    {
        $secrets = $this->matchRules($contents, self::SECRET_RULES);
        $personalData = $this->matchRules($contents, self::PERSONAL_DATA_RULES);
        $hasIban = $this->hasIban($contents);

        if ($hasIban === true) {
            $personalData[] = 'iban';
        }

        if ($hasIban === null || in_array('scan_failed', $personalData, true)) {
            $secrets[] = 'scan_failed';
            $personalData = array_values(array_diff($personalData, ['scan_failed']));
        }

        return new SensitiveContentData(array_values(array_unique($secrets)), $personalData);
    }

    /**
     * @param  list<array{reason: string, pattern: string}>  $rules
     * @return list<string>
     */
    private function matchRules(string $contents, array $rules): array
    {
        $matches = [];

        foreach ($rules as $rule) {
            $subject = $rule['reason'] === 'phone_number' ? $this->withoutTrademarkNumbers($contents) : $contents;
            $result = preg_match($rule['pattern'], $subject);

            if ($result !== 0) {
                $matches[] = $result === 1 ? $rule['reason'] : 'scan_failed';
            }
        }

        return array_values(array_unique($matches));
    }

    /** Keep contact lines intact and remove only the registration token from the phone scan. */
    private function withoutTrademarkNumbers(#[\SensitiveParameter] string $contents): string
    {
        // A note names the register once and cites the number with its country code on other lines.
        $isAboutTrademarks = preg_match(self::TRADEMARK_CONTEXT, $contents) === 1;

        return preg_replace_callback('~^[^\r\n]*'.self::TRADEMARK_NUMBER.'[^\r\n]*~m', static function (array $match) use ($isAboutTrademarks): string {
            $line = $match[0];
            if (preg_match(self::PHONE_CONTEXT, $line) !== 0) {
                return $line;
            }

            $number = self::TRADEMARK_NUMBER.'\.\d';
            if ($isAboutTrademarks) {
                $number .= '|\bDE\h+\**'.self::TRADEMARK_NUMBER;
            }
            if (preg_match(self::TRADEMARK_CONTEXT, $line) === 1) {
                $number .= '|\bDE\h+word\h+mark\h+[\w-]{1,64}\h+\**'.self::TRADEMARK_NUMBER
                    .'|\b(?:DPMA|Registernummer|registry\h+number)\h*[:=]\h*\**'.self::TRADEMARK_NUMBER;
            }

            // Leave international numbers intact for PHONE_PATTERN, even with a check-digit-shaped suffix.
            $international = '(?:\+[1-9]\d{0,2}|\b00[1-9]\d{0,2})[\h./-]+(?:\(\h*)?(?:DE\h+)?\**'.self::TRADEMARK_NUMBER;

            return preg_replace('~'.$international.'\b(*SKIP)(*F)|(?:'.$number.')\b(?![.\h]\d)~i', '[registration]', $line) ?? $line;
        }, $contents) ?? $contents;
    }

    /**
     * The ISO 13616 MOD 97-10 check distinguishes compact account numbers from unrelated identifiers.
     */
    private function hasIban(string $contents): ?bool
    {
        if (preg_match_all('/\b[A-Z]{2}\d{2}(?:[A-Z0-9]{11,30}|(?:\h+[A-Z0-9]{4}){3,7}(?:\h+[A-Z0-9]{1,3})?)\b/i', $contents, $matches) === false) {
            return null;
        }

        foreach ($matches[0] as $candidate) {
            $candidate = strtoupper((string) preg_replace('/\h+/', '', $candidate));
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
