<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ApiKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Validator;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/** Erases personal data from credentials after the orchestrator has locked and revoked the owned keys. */
final class EraseUserApiKeysAction
{
    private const string TOMBSTONE = '*';

    /**
     * Owned credentials keep their IDs for audit. Other credentials stay with their owners and only
     * lose the erased person's attribution and exact identifiers.
     *
     * @param  list<string>  $ownedKeyIds
     * @param  list<string>  $publicIds  principals and keys belonging to the person
     * @param  list<string>  $contactIdentifiers  verified email and system-recorded IP addresses
     */
    public function execute(string $userId, string $userPublicId, array $ownedKeyIds, array $publicIds, #[SensitiveParameter] array $contactIdentifiers): void
    {
        $keys = ApiKey::query()->toBase();
        ApiKey::query()->whereIn('id', $ownedKeyIds)->update([
            'name' => 'Deleted key '.$userPublicId,
            'description' => null,
            'ip_allowlist' => null,
            'metadata' => null,
            'last_used_ip' => null,
            'last_used_user_agent' => null,
            'revocation_note' => null,
        ]);

        $ownedKeyLookup = array_fill_keys($ownedKeyIds, true);
        $publicIdLookup = array_fill_keys(array_map(strtolower(...), [$userPublicId, ...$publicIds]), true);
        $pattern = $this->identifierPattern($contactIdentifiers);
        $redact = static fn (array $match): string => isset($match['uuid']) && ! isset($publicIdLookup[strtolower($match['uuid'])])
            ? $match[0]
            : self::TOMBSTONE;

        $attributed = (clone $keys)->where(static fn (Builder $query) => $query->where('created_by', $userId)->orWhere('revoked_by', $userId));
        foreach ($attributed->lockForUpdate()->lazyById() as $key) {
            $updates = [];
            if ((string) $key->created_by === $userId) {
                $updates['created_by'] = null;
            }
            if ((string) $key->revoked_by === $userId) {
                $updates['revoked_by'] = null;
                $updates['revocation_note'] = null;
            }

            // Owned keys already lost their personal fields. Do not search their tombstone names.
            if (! isset($ownedKeyLookup[$key->id])) {
                foreach (['name', 'description', 'revocation_note'] as $column) {
                    if ($key->{$column} !== null && ! array_key_exists($column, $updates)) {
                        $redacted = $this->redact($pattern, $redact, $key->{$column});
                        if ($redacted !== $key->{$column}) {
                            $updates[$column] = $redacted;
                        }
                    }
                }

                if ($key->metadata !== null) {
                    $metadata = json_decode($key->metadata, flags: JSON_THROW_ON_ERROR);
                    $redacted = $this->redactMetadata($pattern, $redact, $metadata);
                    if ($redacted != $metadata) {
                        $updates['metadata'] = json_encode($redacted, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                    }
                }
            }

            try {
                (clone $keys)->where('id', $key->id)->update($updates);
            } catch (PDOException $exception) {
                // Query exceptions can include the remaining text from a shared key.
                throw new RuntimeException('Credential erasure could not complete a database operation.', (int) ($exception->errorInfo[1] ?? 0));
            }
        }
    }

    /** @param list<string> $contactIdentifiers */
    private function identifierPattern(#[SensitiveParameter] array $contactIdentifiers): string
    {
        // Match UUID shape once and check membership in the callback, even for an account with many agents.
        $patterns = ['(?<![\p{L}\p{M}\p{N}_\-])(?<uuid>[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})(?![\p{L}\p{M}\p{N}_\-])'];
        foreach ($contactIdentifiers as $identifier) {
            $isIp = filter_var($identifier, FILTER_VALIDATE_IP) !== false;
            if (! $isIp && Validator::make(['identifier' => $identifier], ['identifier' => 'required|email'])->fails()) {
                continue;
            }

            $literal = preg_quote($identifier, '~');
            $tokenCharacters = $isIp
                ? '\p{L}\p{M}\p{N}_%:/\-'
                : '\p{L}\p{M}\p{N}_@!#$%&\x27*+\/=?^\x60{|}\x7e\-';
            $patterns[] = '(?<!['.$tokenCharacters.'])(?<![\p{L}\p{M}\p{N}]\.)'.$literal.'(?!['.$tokenCharacters.']|\.[\p{L}\p{M}\p{N}])';
        }

        return '~'.implode('|', $patterns).'~iur';
    }

    /** @param callable(array<string|int, string>): string $replacement */
    private function redact(#[SensitiveParameter] string $pattern, callable $replacement, #[SensitiveParameter] string $text): string
    {
        return preg_replace_callback($pattern, $replacement, $text) ?? throw new RuntimeException('Erasure could not redact credential text.');
    }

    /** @param callable(array<string|int, string>): string $replacement */
    private function redactMetadata(#[SensitiveParameter] string $pattern, callable $replacement, #[SensitiveParameter] mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->redactMetadata($pattern, $replacement, $item), $value);
        }

        if ($value instanceof stdClass) {
            $redacted = new stdClass;
            foreach (get_object_vars($value) as $property => $item) {
                if ($this->redact($pattern, $replacement, (string) $property) === (string) $property) {
                    $redacted->{$property} = $this->redactMetadata($pattern, $replacement, $item);
                }
            }

            return $redacted;
        }

        return is_string($value) ? $this->redact($pattern, $replacement, $value) : $value;
    }
}
