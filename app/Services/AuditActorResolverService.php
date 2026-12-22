<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Qiick\Audit\Contracts\AuditActorResolverContract;
use Qiick\Audit\Data\AuditActorData;
use Qiick\Audit\Resolvers\RequestAttributeActorResolver;

/**
 * Names the verified API key or OAuth connection of the request in every audit row. The causer is
 * left out, so each event keeps the person or key it already records.
 */
final class AuditActorResolverService implements AuditActorResolverContract
{
    public function __construct(
        private readonly Container $container,
        private readonly RequestAttributeActorResolver $sessions,
    ) {}

    public function current(): AuditActorData
    {
        $key = $this->container->make(Request::class)->attributes->get('instituta.api_key');

        if (! $key instanceof ApiKey) {
            return $this->sessions->current();
        }

        // Export and erasure find the rows of a person, their agents and the keys they created by these ids.
        $key->loadMissing(['principal', 'creator']);

        return new AuditActorData(
            causer: null,
            actorKind: $key->oauth_client_id === null ? 'api_key' : 'oauth_grant',
            apiKeyId: $key->id,
            apiKeyPrefix: $key->key_prefix,
            apiKeyCreatedBy: $key->creator?->public_id,
            oauthClientId: $key->oauth_client_id,
            actorPrincipalPublicId: $key->owner_principal_id,
            ownerPrincipalPublicId: $key->principal?->owner_principal_id,
        );
    }
}
