<?php

declare(strict_types=1);

use App\Actions\DeleteUserAction;
use App\Ai\Agents\AppAssistant;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\RoleEnum as AppRoleEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Policies\InstitutaConversationPolicy;
use App\Services\SessionPerimeterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Export\ConversationExporterService;
use Qiick\AiConversations\Models\ConversationContext;

/**
 * Assistant conversations follow the organisation perimeter (#439): one user who is a member of
 * two organisations sees, resumes and deletes in each only the history opened there; a history
 * without a context row is denied; erasure and the personal export cover every organisation.
 * Runs on SQLite, and in CI on MySQL and PostgreSQL too.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['ai.daily_prompt_limit' => 0, 'ai.daily_token_budget' => 0, 'ai.conversations.generate_title' => false]);
    setAiAssistantEnabled(true);

    $this->organisationA = Organisation::factory()->create();
    $this->organisationB = Organisation::factory()->create();
    $this->user = User::factory()->create();
    assignOrganisationRole($this->user, AppRoleEnum::Admin->value, $this->organisationA->id);
    assignOrganisationRole($this->user, AppRoleEnum::Admin->value, $this->organisationB->id);

    // The session perimeter comes from the user's first active person principal, one per
    // organisation: deactivating the other one moves the user's session into this organisation.
    $this->inOrganisation = function (Organisation $organisation) {
        $this->user->principals()->update(['deactivated_at' => now()]);
        $this->user->principals()->where('organisation_id', $organisation->id)->update(['deactivated_at' => null]);

        return $this->actingAs($this->user)->withSession([
            SessionPerimeterService::SESSION_SCOPE_TYPE => ScopeTypeEnum::Organisation->value,
            SessionPerimeterService::SESSION_SCOPE_ID => $organisation->id,
        ]);
    };
});

/**
 * A stored conversation with one message; with a context row unless `$organisation` is null.
 */
function storedConversation(User $user, ?Organisation $organisation, string $title = 'Brand questions'): string
{
    $conversationId = (string) Str::uuid7();
    Conversation::query()->create(['id' => $conversationId, 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->id, 'title' => $title]);
    ConversationMessage::query()->create([
        'id' => (string) Str::uuid7(), 'conversation_id' => $conversationId, 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->id,
        'agent' => AppAssistant::class, 'role' => 'user', 'content' => 'Which colour is primary?', 'attachments' => [], 'steps' => [], 'usage' => [], 'meta' => [], 'status' => 'completed',
    ]);

    if ($organisation !== null) {
        DB::table(ConversationContext::TABLE)->insert([
            'public_id' => (string) Str::uuid7(), 'conversation_id' => $conversationId, 'organisation_id' => $organisation->id,
            'schema_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $conversationId;
}

it('records the organisation of a new conversation and keeps it out of the other organisation', function (): void {
    AppAssistant::fake(['Teal is the primary colour.']);

    ($this->inOrganisation)($this->organisationA)->post(route('ai.chat'), ['message' => 'Which colour is primary?'])->assertOk()->streamedContent();

    $conversationId = (string) Conversation::query()->sole()->getKey();
    $context = DB::table(ConversationContext::TABLE)->sole();
    expect($context->conversation_id)->toBe($conversationId)
        ->and($context->organisation_id)->toBe($this->organisationA->id)
        ->and(Str::isUuid($context->public_id))->toBeTrue();

    ($this->inOrganisation)($this->organisationA)->getJson(route('ai.conversations.index'))->assertJsonPath('conversations.0.id', $conversationId);
    ($this->inOrganisation)($this->organisationA)->getJson(route('ai.conversations.show', $conversationId))->assertOk();

    ($this->inOrganisation)($this->organisationB)->getJson(route('ai.conversations.index'))->assertJsonPath('conversations', []);
    ($this->inOrganisation)($this->organisationB)->getJson(route('ai.conversations.show', $conversationId))->assertNotFound();
    ($this->inOrganisation)($this->organisationB)->postJson(route('ai.chat'), ['message' => 'Go on', 'conversation_id' => $conversationId])->assertNotFound();
    ($this->inOrganisation)($this->organisationB)->deleteJson(route('ai.conversations.destroy', $conversationId))->assertNotFound();
    expect(Conversation::query()->find($conversationId))->not->toBeNull();
});

it('resumes a conversation in its own organisation', function (): void {
    $conversationId = storedConversation($this->user, $this->organisationA);
    AppAssistant::fake(['Still teal.']);

    ($this->inOrganisation)($this->organisationA)
        ->post(route('ai.chat'), ['message' => 'Go on', 'conversation_id' => $conversationId])
        ->assertOk()
        ->streamedContent();

    expect(ConversationMessage::query()->where('conversation_id', $conversationId)->count())->toBe(3)
        ->and(DB::table(ConversationContext::TABLE)->count())->toBe(1);
});

it('denies a conversation that has no context row, even to its owner', function (): void {
    $conversationId = storedConversation($this->user, null);

    ($this->inOrganisation)($this->organisationA)->getJson(route('ai.conversations.index'))->assertJsonPath('conversations', []);
    ($this->inOrganisation)($this->organisationA)->getJson(route('ai.conversations.show', $conversationId))->assertNotFound();
    ($this->inOrganisation)($this->organisationA)->postJson(route('ai.chat'), ['message' => 'Go on', 'conversation_id' => $conversationId])->assertNotFound();
    ($this->inOrganisation)($this->organisationA)->deleteJson(route('ai.conversations.destroy', $conversationId))->assertNotFound();
});

it('scopes the SDK store itself to the organisation of the request', function (): void {
    $conversationInA = storedConversation($this->user, $this->organisationA);
    $conversationInB = storedConversation($this->user, $this->organisationB);
    $store = app(ConversationStore::class);
    $enter = function (?Organisation $organisation): void {
        app()->forgetScopedInstances();

        if ($organisation === null) {
            return;
        }

        ($this->inOrganisation)($organisation);
        $request = Request::create('/');
        $request->setUserResolver(fn (): User => $this->user);
        $request->setLaravelSession(app('session.store'));
        $request->session()->put(SessionPerimeterService::SESSION_SCOPE_TYPE, ScopeTypeEnum::Organisation->value);
        $request->session()->put(SessionPerimeterService::SESSION_SCOPE_ID, $organisation->id);
        app(InstitutaConversationPolicy::class)->enterFromRequest($request);
    };

    $enter($this->organisationB);
    expect($store->latestConversationId($this->user->getMorphClass(), $this->user->id, AppAssistant::class))->toBe($conversationInB)
        ->and($store->getLatestConversationMessages($conversationInB, 10))->toHaveCount(1)
        ->and($store->conversationBelongsTo($conversationInA, $this->user->getMorphClass(), $this->user->id))->toBeFalse()
        ->and(fn () => $store->getLatestConversationMessages($conversationInA, 10))->toThrow(AuthorizationException::class);

    $enter(null);
    expect($store->latestConversationId($this->user->getMorphClass(), $this->user->id, AppAssistant::class))->toBeNull()
        ->and(fn () => $store->getLatestConversationMessages($conversationInB, 10))->toThrow(AuthorizationException::class)
        ->and(fn () => $store->storeConversation($this->user->getMorphClass(), $this->user->id, 'Unattributed'))->toThrow(AuthorizationException::class);
});

it('erases the conversations of every organisation with the user and keeps other users\' ones', function (): void {
    storedConversation($this->user, $this->organisationA);
    storedConversation($this->user, $this->organisationB);
    storedConversation($this->user, null);
    $other = assignOrganisationRole(User::factory()->create(), AppRoleEnum::Admin->value, $this->organisationA->id);
    $othersConversation = storedConversation($other, $this->organisationA);

    app(DeleteUserAction::class)->execute($this->user);

    expect(Conversation::query()->pluck('id')->all())->toBe([$othersConversation])
        ->and(ConversationMessage::query()->pluck('conversation_id')->all())->toBe([$othersConversation])
        ->and(DB::table(ConversationContext::TABLE)->pluck('conversation_id')->all())->toBe([$othersConversation]);
});

it('exports the conversations of every organisation for the person', function (): void {
    $conversationInA = storedConversation($this->user, $this->organisationA, 'In A');
    $conversationInB = storedConversation($this->user, $this->organisationB, 'In B');
    storedConversation(User::factory()->create(), $this->organisationA, 'Someone else');

    $export = app(ConversationExporterService::class)->export($this->user);

    expect(collect($export[ConversationContext::TABLE]['rows'])->pluck('organisation_id', 'conversation_id')->all())->toEqual([
        $conversationInA => $this->organisationA->id,
        $conversationInB => $this->organisationB->id,
    ])
        ->and($export['agent_conversation_messages']['rows'])->toHaveCount(2)
        ->and($export['agent_conversation_messages']['rows'][0])->toMatchArray(['basis' => 'provided', 'role' => 'user', 'content' => 'Which colour is primary?']);
});

it('resolves a context public ID only inside the active organisation', function (): void {
    $conversation = storedConversation($this->user, $this->organisationA);
    $publicId = ConversationContext::query()->where('conversation_id', $conversation)->sole()->public_id;

    ($this->inOrganisation)($this->organisationA)->getJson(route('ai.conversations.show', $publicId))
        ->assertOk()->assertJsonPath('id', $conversation);
    ($this->inOrganisation)($this->organisationB)->getJson(route('ai.conversations.show', $publicId))->assertNotFound();
});
