<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoAgencySeeder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Collection;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Covers the overview pages with the demo grants and the same database transaction state as a web request. */
final class DemoOverviewPagesTest extends TestCase
{
    use DatabaseMigrations;

    public function createApplication(): Application
    {
        $environment = Env::getRepository();
        $previousConsoleMode = $environment->get('APP_RUNNING_IN_CONSOLE');
        $environment->set('APP_RUNNING_IN_CONSOLE', 'false');

        try {
            return parent::createApplication();
        } finally {
            if ($previousConsoleMode === null) {
                $environment->clear('APP_RUNNING_IN_CONSOLE');
            } else {
                $environment->set('APP_RUNNING_IN_CONSOLE', $previousConsoleMode);
            }
        }
    }

    #[Test]
    public function seeded_roles_can_open_the_overview_pages(): void
    {
        $this->withoutVite();
        config(['instituta.ingest.local_source_roots' => [database_path('demo')]]);
        $this->seed(DemoAgencySeeder::class);

        $this->assertFalse($this->app->runningInConsole());
        $this->assertSame(0, DB::transactionLevel());

        $isOwnerByEmail = [
            DemoAgencySeeder::OWNER_EMAIL => true,
            'marco@northwind.example' => false,
            'priya@northwind.example' => false,
            'giulia@northwind.example' => false,
        ];

        foreach ($isOwnerByEmail as $email => $isOwner) {
            $this->flushSession();
            $this->actingAs(User::query()->where('email', $email)->firstOrFail());

            $this->get(route('dashboard'))->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('dashboard')->where('hasPerimeter', true));
            $this->get(route('activity.index'))->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('activity/index')->where('is_owner', $isOwner));
            $this->get(route('activity.agent-calls'))->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('brain/session-replay')->where('is_owner', $isOwner));
            $this->get(route('repositories.index'))->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('brain/sources')
                    ->where('hasPerimeter', true)->where('canManage', $isOwner)
                    ->where('sources', fn (Collection $sources): bool => $sources->contains(
                        static fn (array $source): bool => $source['name'] === 'northwind-handbook'
                            && ($isOwner ? is_array($source['last_sync_report']) : $source['last_sync_report'] === null),
                    )));
        }
    }
}
