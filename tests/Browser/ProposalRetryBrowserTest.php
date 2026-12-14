<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('lets a reviewer submit retry with the keyboard and see the pending attempt', function (string $scheme): void {
    Queue::fake([MaterialiseProposalJob::class]);
    $account = User::factory()->create(['locale' => 'en']);
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $proposal = Proposal::factory()->accepted()->for($organisation)->create([
        'scope_id' => $organisation->id,
        'source_id' => Source::factory()->for($organisation)->create()->id,
        'proposed_by_principal_id' => $principal->id,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Failed,
    ]);
    $this->actingAs($account);

    $pending = visit(route('review.proposals.show', $proposal, absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $retry = 'button:has-text("Retry")';

    $page->assertVisible($retry)
        ->keys($retry, 'Enter')
        ->waitForText('Pending')
        ->assertMissing($retry);

    Queue::assertPushedTimes(MaterialiseProposalJob::class, 1);
})->with(['light', 'dark']);
