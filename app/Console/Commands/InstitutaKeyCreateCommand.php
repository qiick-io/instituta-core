<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Principal;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

class InstitutaKeyCreateCommand extends Command
{
    protected $signature = 'instituta:key:create
        {principal : Principal UUID}
        {--name= : Key display name}
        {--scope-type=organisation : organisation|company|product}
        {--scope-id= : Scope UUID}
        {--role=member : owner|member|guest}
        {--max-visibility=internal : public|internal|restricted}
        {--owner-equivalent : Follow the verified human owner grants within this scope}
        {--lesson-activity= : Restrict lesson recall on a product key to one supported activity}
        {--expires-at= : ISO-8601 expiry, defaults to 90 days within the configured maximum}';

    protected $description = 'Create an API key (plain secret shown once)';

    public function handle(CreateApiKeyAction $createApiKey): int
    {
        $principalId = $this->argument('principal');
        $principal = Str::isUuid($principalId) ? Principal::query()->find($principalId) : null;
        if ($principal === null) {
            $this->error('Principal not found.');

            return self::FAILURE;
        }

        $name = $this->option('name');
        $scopeId = $this->option('scope-id');
        if (! is_string($name) || $name === '' || ! is_string($scopeId) || $scopeId === '') {
            $this->error('--name and --scope-id are required.');

            return self::FAILURE;
        }

        try {
            $scopeType = ScopeTypeEnum::from((string) $this->option('scope-type'));
            $role = RoleEnum::from((string) $this->option('role'));
            $visibility = VisibilityEnum::from((string) $this->option('max-visibility'));
            $expires = $this->option('expires-at');
            $lessonActivity = $this->option('lesson-activity');
            $result = $createApiKey->execute(
                principal: $principal,
                name: $name,
                scopeType: $scopeType,
                scopeId: $scopeId,
                role: $role,
                maxVisibility: $visibility,
                expiresAt: is_string($expires) && $expires !== '' ? new \DateTimeImmutable($expires) : null,
                isOwnerEquivalent: (bool) $this->option('owner-equivalent'),
                lessonActivity: is_string($lessonActivity) ? $lessonActivity : null,
            );
        } catch (InvalidArgumentException|\ValueError $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('API key created. Store the plain secret; it will not be shown again.');
        $this->line('id: '.$result['key']->id);
        $this->line('key_prefix: '.$result['key']->key_prefix);
        $this->line('plain: '.$result['plain']);

        return self::SUCCESS;
    }
}
