<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Config;
use SensitiveParameter;

/** Seals connector secrets to their tenant, row and storage slot using the app key ring. */
final readonly class ConnectorEncryptionService
{
    private const string VERSION = 'v1';

    public function __construct(private Encrypter $encrypter) {}

    public function seal(string $organisationId, string $table, string $rowId, string $field, ?string $authority, #[SensitiveParameter] string $secret): string
    {
        $keyId = $this->keyId($this->encrypter->getKey());
        $context = $this->context($keyId, $organisationId, $table, $rowId, $field, $authority);

        return $keyId.'.'.$this->encrypter->encryptString($context.$secret);
    }

    public function open(string $organisationId, string $table, string $rowId, string $field, ?string $authority, #[SensitiveParameter] string $envelope): string
    {
        [$keyId, $ciphertext] = array_pad(explode('.', $envelope, 2), 2, '');
        $context = $this->context($keyId, $organisationId, $table, $rowId, $field, $authority);

        foreach ($this->encrypter->getAllKeys() as $key) {
            if (hash_equals($this->keyId($key), $keyId)) {
                $plaintext = new Encrypter($key, Config::string('app.cipher'))->decryptString($ciphertext);
                if (str_starts_with($plaintext, $context)) {
                    return substr($plaintext, strlen($context));
                }

                break;
            }
        }

        throw new DecryptException('Connector credential could not be authenticated.');
    }

    private function keyId(#[SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'instituta.connector.encryption.key-id', $key);
    }

    private function context(string $keyId, string $organisationId, string $table, string $rowId, string $field, ?string $authority): string
    {
        $context = [self::VERSION, $keyId, $organisationId, $table, $rowId, $field];
        if ($authority !== null) {
            $context[] = $authority;
        }

        return json_encode($context, JSON_THROW_ON_ERROR)."\n";
    }
}
