<?php

declare(strict_types=1);

use App\Actions\CancelReviewDecisionsAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\NotifyPreparedDecisionsAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Jobs\SendWebPushJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Notifications\DecisionsPreparedNotification;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\InstitutaStepUpService;
use App\Services\WebPush\VapidKeyService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Enums\ProtocolVersion;

require_once __DIR__.'/../../Support/gap-review-helpers.php';
require_once __DIR__.'/../../Support/web-push-helpers.php';

/** An agent prepares decisions, and the phones of the person who must confirm them get one message. */
beforeEach(function (): void {
    skipUnlessKeywordSearchSupported();
    config(['instituta.mcp.enabled' => true]);
    configureWebPush();
    Queue::fake();
    Notification::fake();
    $this->withoutVite();

    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $this->owner = User::factory()->create(['first_name' => 'Ownerina']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner);
    $this->plain = gapKey();
});

function waitingNote(string $title = 'Quarterly layoffs'): Proposal
{
    return Proposal::query()->findOrFail(gapTool('instituta_propose', [
        'action' => 'create', 'target' => 'native', 'title' => $title, 'path' => Str::slug($title).'.md', 'body' => "# {$title}\n\nPlain text.",
    ])['id']);
}

/** @param array<string, string> $decisions By proposal ID. @return array<string, mixed> */
function prepareForPhone(array $decisions, ?string $key = null, array $headers = []): array
{
    return gapTool('instituta_review_prepare', ['decisions' => array_map(
        static fn (string $id, string $decision): array => ['proposal_id' => $id, 'decision' => $decision, 'note' => 'Agent words'],
        array_keys($decisions), $decisions,
    )], $key, $headers);
}

/** The person's browser, which does not carry the agent's key. */
function asPersonInBrowser(): void
{
    app('request')->attributes->remove('instituta.api_key');
    gapReviewer(test()->owner);
}

it('queues one message for each phone of the person, and only for a new set', function (): void {
    $phones = [registeredPhone($this->owner)->id, registeredPhone($this->owner, PHONE_ENDPOINT.'-2')->id];
    registeredPhone(User::factory()->create(), PHONE_ENDPOINT.'-other');
    $note = waitingNote();
    $headers = ['Idempotency-Key' => (string) Str::uuid7()];

    $prepared = prepareForPhone([$note->id => 'approve'], headers: $headers);

    expect($prepared)->toMatchArray(['notification' => 'queued', 'reference' => strtoupper(substr($prepared['decision_set_id'], -4))]);
    Queue::assertPushed(SendWebPushJob::class, 2);
    Queue::assertPushed(SendWebPushJob::class, fn (SendWebPushJob $job): bool => in_array($job->subscriptionId, $phones, true)
        && $job->decisionSetId === $prepared['decision_set_id']);

    // A retry returns the same set and sends nothing.
    expect(prepareForPhone([$note->id => 'approve'], headers: $headers))
        ->toMatchArray(['decision_set_id' => $prepared['decision_set_id'], 'reference' => $prepared['reference'], 'notification' => null]);
    // Neither does a refused set.
    $note->forceFill(['frontmatter_changes' => ['summary' => str_repeat('a', 1001)]])->save();
    expect(prepareForPhone([$note->id => 'approve']))->toMatchArray(['decision_set_id' => null, 'reference' => null, 'notification' => null]);
    Queue::assertPushed(SendWebPushJob::class, 2);
    Notification::assertSentToTimes($this->owner, DecisionsPreparedNotification::class, 1);
});

it('queues nothing before the set is committed, and nothing after a rollback', function (): void {
    registeredPhone($this->owner);
    prepareForPhone([waitingNote()->id => 'approve']);
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    Notification::fake();

    DB::beginTransaction();
    expect(app(NotifyPreparedDecisionsAction::class)->execute($set, $this->owner)->value)->toBe('queued');
    DB::rollBack();

    Queue::assertNothingPushed();
    Notification::assertNothingSent();
});

it('keeps the set when the queue is down', function (): void {
    registeredPhone($this->owner);
    $note = waitingNote();
    Bus::shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down.'));

    expect(prepareForPhone([$note->id => 'approve']))->toMatchArray(['state' => 'waiting', 'notification' => 'queued']);
});

it('sends nothing for a list the person prepares in the browser', function (): void {
    registeredPhone($this->owner);
    $note = waitingNote();
    asPersonInBrowser();

    $this->post(route('review.decisions.store'), ['decision' => 'approve', 'proposal_ids' => [$note->id]])->assertSessionHasNoErrors()->assertRedirect();

    expect(ReviewDecisionSet::query()->sole()->is_prepared_in_browser)->toBeTrue();
    Queue::assertNotPushed(SendWebPushJob::class);
    Notification::assertNotSentTo($this->owner, DecisionsPreparedNotification::class);
});

it('tells the agent why no message was sent', function (string $expected, Closure $arrange): void {
    $arrange($this->owner);
    $prepared = prepareForPhone([waitingNote()->id => 'approve']);

    expect($prepared)->toMatchArray(['notification' => $expected, 'state' => 'waiting'])->and($prepared['confirm_url'])->not->toBeNull();
    Queue::assertNotPushed(SendWebPushJob::class);
})->with([
    'no phone' => ['no_device', fn () => null],
    'turned off' => ['off', function (User $owner): void {
        registeredPhone($owner);
        app(SettingsRepositoryService::class)->setMany([SettingsRepositoryService::PUSH_ENABLED => false]);
    }],
    'unreadable keys' => ['off', function (User $owner): void {
        registeredPhone($owner);
        DB::table('settings')->where('key', VapidKeyService::SETTING_KEY)->update(['value' => json_encode('unreadable')]);
    }],
]);

it('limits the messages of a person across all their keys and still creates the set', function (): void {
    registeredPhone($this->owner);
    $note = waitingNote();
    $keys = [$this->plain, gapKey()];

    foreach (range(1, NotifyPreparedDecisionsAction::MAX_MESSAGES_PER_HOUR) as $number) {
        expect(prepareForPhone([$note->id => 'approve'], $keys[$number % 2])['notification'])->toBe('queued');
        ReviewDecisionSet::query()->delete();
    }

    expect(prepareForPhone([$note->id => 'approve'], $keys[1]))->toMatchArray(['notification' => 'limited', 'state' => 'waiting']);
    Queue::assertPushed(SendWebPushJob::class, NotifyPreparedDecisionsAction::MAX_MESSAGES_PER_HOUR);
    $this->travel(61)->minutes();
    ReviewDecisionSet::query()->delete();
    expect(prepareForPhone([$note->id => 'approve'], $keys[0])['notification'])->toBe('queued');
});

it('shows a locked phone numbers and the reference, never content', function (string $locale, string $title, string $body): void {
    $this->owner->update(['locale' => $locale]);
    $phone = registeredPhone($this->owner);
    $services = fakePushServices();
    $prepared = prepareForPhone([waitingNote()->id => 'approve', waitingNote('Salary of Mario')->id => 'approve', waitingNote('Secret merger')->id => 'reject']);

    app()->call([new SendWebPushJob($phone->id, $prepared['decision_set_id']), 'handle']);

    $services->assertSentCount(1);
    $services->assertSent(function (Request $request) use ($prepared, $title, $body): bool {
        // The message is exactly this: no title of a proposal, no note, no name, no key and no address.
        expect(readPushMessage($request))->toBe([
            'title' => $title, 'body' => str_replace('REF', $prepared['reference'], $body), 'id' => $prepared['decision_set_id'],
        ])->and((int) $request->header('TTL')[0])->toBeGreaterThan(1700)->toBeLessThanOrEqual(1800);

        return true;
    });
})->with([
    ['en', '3 decisions wait for you', 'Approve 2, reject 1. Reference REF.'],
    ['it', '3 decisioni ti aspettano', 'Approva 2, rifiuta 1. Riferimento REF.'],
    ['de', '3 Entscheidungen warten auf dich', '2 annehmen, 1 ablehnen. Referenz REF.'],
]);

it('sends nothing for a set that no longer waits or belongs to someone else', function (Closure $change): void {
    $phone = registeredPhone($this->owner);
    $services = fakePushServices();
    $setId = prepareForPhone([waitingNote()->id => 'approve'])['decision_set_id'];
    $change(ReviewDecisionSet::query()->findOrFail($setId), $phone);

    app()->call([new SendWebPushJob($phone->id, $setId), 'handle']);

    $services->assertNothingSent();
})->with([
    'confirmed' => [fn (ReviewDecisionSet $set) => $set->forceFill(['state' => ReviewDecisionSetStateEnum::Confirmed])->save()],
    'stale' => [fn (ReviewDecisionSet $set) => $set->forceFill(['state' => ReviewDecisionSetStateEnum::Stale])->save()],
    'cancelled' => [fn (ReviewDecisionSet $set) => app(CancelReviewDecisionsAction::class)->execute($set, test()->owner)],
    'expired' => [fn () => test()->travel(31)->minutes()],
    'deleted' => [fn (ReviewDecisionSet $set) => $set->delete()],
    'the phone of another person' => [fn ($set, $phone) => $phone->forceFill(['user_id' => User::factory()->create()->id])->save()],
]);

it('lets the person stop a set they did not ask for, without step-up', function (): void {
    $note = waitingNote();
    $prepared = prepareForPhone([$note->id => 'approve']);
    $set = ReviewDecisionSet::query()->sole();
    $entryIds = ReviewDecisionEntry::query()->pluck('id')->all();

    $this->post(route('review.decisions.cancel', $set), [], ['Authorization' => 'Bearer '.$this->plain]);
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Waiting);

    asPersonInBrowser();
    $this->post(route('review.decisions.cancel', $set))->assertRedirect(route('review.decisions.show', $set));

    $this->get(route('review.decisions.show', $set))->assertInertia(fn (Assert $page) => $page
        ->where('decisionSet.state', 'cancelled')->where('decisionSet.revoke_in', 'api_keys')->where('decisionSet.reference', $prepared['reference']));
    // Confirming afterwards applies nothing, and the agent reads why.
    $this->post(route('review.decisions.confirm', $set), ['entry_ids' => $entryIds]);
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Cancelled)->and($note->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and(Activity::query()->where('event', 'review.decisions_cancelled')->sole()->properties['prepared_by'])->toBe(ApiKey::query()->sole()->id);
    expect(gapTool('instituta_reviews', ['decision_set_id' => $set->id])['decision_set']['state'])->toBe('cancelled');
});

it('keeps a confirmed set confirmed and hides the cancellation from anyone else', function (): void {
    prepareForPhone([waitingNote()->id => 'approve']);
    $set = ReviewDecisionSet::query()->sole();
    app('request')->attributes->remove('instituta.api_key');
    $this->actingAs(User::factory()->create())->post(route('review.decisions.cancel', $set))->assertNotFound();
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Waiting);

    $set->forceFill(['state' => ReviewDecisionSetStateEnum::Confirmed])->save();
    asPersonInBrowser();
    $this->post(route('review.decisions.cancel', $set))->assertRedirect();
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed);
});

it('refuses an impersonated session', function (): void {
    prepareForPhone([waitingNote()->id => 'approve']);
    $set = ReviewDecisionSet::query()->sole();
    asPersonInBrowser();

    $this->withSession([InstitutaStepUpService::IMPERSONATOR_SESSION_KEY => 1])->post(route('review.decisions.cancel', $set))->assertForbidden();
    $this->post(route('phones.store'), phonePayload())->assertForbidden();
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Waiting);
});

it('tells a client that opened the link first what became of the message', function (): void {
    registeredPhone($this->owner);
    $note = waitingNote();
    $call = fn (array $parameters = []) => gapMcp('tools/call', [
        'name' => 'instituta_review_prepare', 'arguments' => ['decisions' => [['proposal_id' => $note->id, 'decision' => 'approve']]], ...$parameters,
        '_meta' => [MetaKey::PROTOCOL_VERSION->value => ProtocolVersion::LATEST->value, MetaKey::CLIENT_CAPABILITIES->value => ['elicitation' => ['url' => new stdClass]]],
    ], null, ['MCP-Protocol-Version' => ProtocolVersion::LATEST->value, 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'instituta_review_prepare']);

    $offer = $call()->assertJsonPath('result.resultType', 'input_required')->json('result');
    $call(['requestState' => $offer['requestState'], 'inputResponses' => ['confirm_decisions' => ['action' => 'accept']]])
        ->assertJsonPath('result.structuredContent.notification', 'queued');
    Queue::assertPushed(SendWebPushJob::class, 1);
});
