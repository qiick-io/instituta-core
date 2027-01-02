<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainGraphService;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * Owner with a perimeter, three linked items (A→B→C), and a section on A for the side-card preview.
 *
 * @return array{user: User, org: Organisation, item: Item, neighbour: Item, far: Item}
 */
function graphBrowserSeed(): array
{
    $user = User::factory()->create();
    $org = Organisation::factory()->create(['name' => 'Graph Browser Org']);
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $source = Source::factory()->create([
        'organisation_id' => $org->id,
    ]);

    $item = Item::factory()->create([
        'organisation_id' => $org->id,
        'source_id' => $source->id,
        'title' => 'Alpha root',
        'area' => 'rules',
        'path' => 'rules/alpha.md',
        'stable_key' => 'rules/alpha',
        'visibility' => VisibilityEnum::Internal,
    ]);
    $neighbour = Item::factory()->create([
        'organisation_id' => $org->id,
        'source_id' => $source->id,
        'title' => 'Beta middle',
        'area' => 'notes',
        'path' => 'notes/beta.md',
        'stable_key' => 'notes/beta',
        'visibility' => VisibilityEnum::Internal,
    ]);
    $far = Item::factory()->create([
        'organisation_id' => $org->id,
        'source_id' => $source->id,
        'title' => 'Gamma end',
        'area' => 'notes',
        'path' => 'notes/gamma.md',
        'stable_key' => 'notes/gamma',
        'visibility' => VisibilityEnum::Internal,
    ]);

    ItemLink::factory()->create([
        'from_item_id' => $item->id,
        'to_item_id' => $neighbour->id,
        'organisation_id' => $org->id,
        'target' => $neighbour->stable_key,
        'relation' => 'related',
    ]);
    ItemLink::factory()->create([
        'from_item_id' => $neighbour->id,
        'to_item_id' => $far->id,
        'organisation_id' => $org->id,
        'target' => $far->stable_key,
        'relation' => 'related',
    ]);

    ItemSection::factory()->create([
        'item_id' => $item->id,
        'organisation_id' => $org->id,
        'anchor' => 'overview',
        'heading' => 'Overview',
        'level' => 2,
        'position' => 1,
        'body' => 'The root rule says keep paths short.',
        'markdown' => 'The root rule says keep paths short.',
    ]);

    return compact('user', 'org', 'item', 'neighbour', 'far');
}

/**
 * The graph page paints in light and dark: filter bar, View menu, canvas and legend (#281).
 * Runs in the `ui-quality` browser job, not in `php artisan test`.
 */
it('renders the graph in light and dark', function (string $mode): void {
    $seed = graphBrowserSeed();

    $this->actingAs($seed['user']);
    $start = visit(route('graph', absolute: false));
    $page = $mode === 'dark' ? $start->inDarkMode() : $start->inLightMode();

    $page->assertPresent('[data-slot="filter-bar"]')
        ->assertPresent('button[aria-label="View"]')
        ->assertPresent('canvas[role="img"]')
        ->assertSee('Rules')
        ->assertSee('Notes')
        ->assertNoAccessibilityIssues(1)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

/** Holds the second real response so each test can interact while a batch is pending. */
function pauseSecondGraphBatch(AwaitableWebpage|PendingAwaitablePage $page): void
{
    $page->script(<<<'JS'
        () => {
            const fetchPage = window.fetch;
            const state = window.graphBatchTest = { requests: 0, active: 0, maxActive: 0, aborted: 0 };
            window.fetch = async (input, options) => {
                if (typeof input !== 'string' || !input.startsWith('/graph/batch?')) {
                    return fetchPage(input, options);
                }

                const request = ++state.requests;
                state.maxActive = Math.max(state.maxActive, ++state.active);
                try {
                    const response = await fetchPage(input, options);
                    if (request === 2) {
                        await new Promise((resolve, reject) => {
                            options.signal.throwIfAborted();
                            options.signal.addEventListener('abort', () => reject(options.signal.reason), { once: true });
                            state.release = resolve;
                            document.documentElement.dataset.graphBatchHeld = '';
                        });
                    }

                    return response;
                } catch (error) {
                    if (options.signal.aborted) {
                        state.aborted++;
                    }

                    throw error;
                } finally {
                    state.active--;
                }
            };
        }
        JS);
}

function largeGraphBrowserSeed(): array
{
    $seed = graphBrowserSeed();
    Item::factory()->count(BrainGraphService::NODE_PAGE_SIZE - 1)
        ->sequence(fn (Sequence $sequence): array => ['path' => "notes/filler-{$sequence->index}.md"])
        ->create(['organisation_id' => $seed['org']->id, 'source_id' => $seed['item']->source_id, 'area' => 'notes']);
    Item::factory()->create([
        'id' => 'ffffffff-ffff-7fff-bfff-ffffffffffff',
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'title' => 'Unique distant result',
        'area' => 'notes',
    ]);

    return $seed;
}

it('opens an area and finds a result past the first batch', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);

    visit(route('graph', absolute: false))->inLightMode()
        ->assertPresent('header button[title="Load the whole brain. Area overview · 203 items"]')
        ->assertPresent('canvas[data-node-count="2"]')
        ->click('button:has-text("Notes")')
        ->assertQueryStringHas('area', 'notes')
        ->assertPresent('canvas[data-node-count="200"]')
        ->assertPresent('header button[title="Load the whole brain. Showing 200 of 203 items."]')
        ->fill('[placeholder="Find an item…"]', 'Unique distant result')
        ->assertQueryStringHas('search', 'Unique distant result')
        ->assertPresent('canvas[data-node-count="1"]')
        ->assertSee('Unique distant result')
        ->assertPresent('header button[title="Load the whole brain. Showing 1 of 203 items."]')
        ->assertQueryStringMissing('page')
        ->assertNoJavaScriptErrors();
});

it('paints each graph batch while loading and keeps requests sequential', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inDarkMode();
    pauseSecondGraphBatch($page);

    $page->click('Load the whole brain')
        ->assertPresent('header [role="status"]')
        ->assertPresent('canvas[data-node-count="200"]')
        ->assertSeeIn('header [role="status"]', 'Loading 200 of 203')
        ->assertPresent('html[data-graph-batch-held]')
        ->assertScript('() => window.graphBatchTest.maxActive', 1);
    $page->script('() => window.graphBatchTest.release()');

    $page->assertPresent('canvas[data-node-count="203"]')
        ->assertPresent('header button[aria-label^="203 items · "]')
        ->assertSeeIn('header [role="status"]', '203 items · ')
        ->assertScript('() => window.graphBatchTest.requests', 2)
        ->assertQueryStringMissing('page')
        ->assertNoJavaScriptErrors();
});

it('stops the current graph request and resumes from the saved cursor', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    pauseSecondGraphBatch($page);

    $page->click('Load the whole brain')
        ->assertPresent('html[data-graph-batch-held]')
        ->click('header button[aria-busy="true"]')
        ->assertScript('() => window.graphBatchTest.aborted', 1)
        ->assertPresent('canvas[data-node-count="200"]')
        ->assertPresent('header button[aria-label="Continue loading (200 of 203)"]')
        ->assertScript('() => document.querySelector(\'header [role="status"]\').textContent', '')
        ->assertScript('() => window.graphBatchTest.requests', 2)
        ->click('header button[aria-label^="Continue loading"]')
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertScript('() => window.graphBatchTest.requests', 3)
        ->assertScript('() => window.graphBatchTest.maxActive', 1)
        ->assertNoJavaScriptErrors();
});

it('keeps graph actions and progress in the header without covering the canvas', function (int $width): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    $page->resize($width, 800);
    pauseSecondGraphBatch($page);

    $page->assertPresent('header button[title="Load the whole brain. Area overview · 203 items"]')
        ->assertScript(<<<'JS'
            () => {
                const load = document.querySelector('header button[aria-label="Load the whole brain"]');
                const add = [...document.querySelectorAll('header button')].find(button => button.textContent.trim() === 'Add source');
                return Boolean(load && add && (load.compareDocumentPosition(add) & Node.DOCUMENT_POSITION_FOLLOWING));
            }
            JS)
        ->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('html[data-graph-batch-held]')
        ->assertPresent('header button[aria-busy="true"]')
        ->assertPresent('canvas[data-node-count="200"]')
        ->assertScript(<<<'JS'
            () => {
                const summary = document.querySelector('[data-slot="page-header"]');
                const status = document.querySelector('header button[aria-busy="true"]');
                const canvas = document.querySelector('canvas[role="img"]');
                return status.getBoundingClientRect().bottom <= summary.getBoundingClientRect().top
                    && summary.getBoundingClientRect().bottom <= canvas.getBoundingClientRect().top;
            }
            JS)
        ->click('header button[aria-busy="true"]')
        ->assertPresent('header button[aria-label="Continue loading (200 of 203)"]');
})->with(['desktop' => 1440, 'phone' => 390]);

it('turns the load button into the progress and stop control', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    pauseSecondGraphBatch($page);

    $page->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('html[data-graph-batch-held]')
        ->assertNotPresent('header button[aria-label="Load the whole brain"]')
        ->assertPresent('header button[aria-busy="true"][aria-label="Loading 200 of 203, stop loading"]')
        ->assertSeeIn('header button[aria-busy="true"]', 'Loading 200 of 203')
        ->assertSeeIn('header [role="status"][aria-live="polite"]', 'Loading 200 of 203')
        ->assertPresent('header button[aria-busy="true"] [data-slot="graph-load-progress"]')
        ->assertScript(<<<'JS'
            () => {
                const buttons = [...document.querySelectorAll('header button')];
                const fill = document.querySelector('[data-slot="graph-load-progress"]');
                return buttons.filter(button => /Stop|Loading/.test(button.textContent)).length === 1
                    && fill.style.width.startsWith('98.5');
            }
            JS)
        ->assertNoAccessibilityIssues(1);

    // Keyboard activation stops the load like a click.
    $page->script('() => document.querySelector(\'header button[aria-busy="true"]\').focus()');
    $page->keys('header button[aria-busy="true"]', 'Enter')
        ->assertScript('() => window.graphBatchTest.aborted', 1)
        ->assertPresent('header button[aria-label="Continue loading (200 of 203)"]:not([aria-busy])')
        ->assertSeeIn('header button[aria-label="Continue loading (200 of 203)"]', 'Continue loading')
        ->assertNotPresent('[data-slot="graph-load-progress"]')
        ->assertNoJavaScriptErrors();
});

it('turns the load button into the item count and load time that refreshes', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    countGraphRequests($page);

    // The counts live in the button, not in lines above the graph.
    $page->assertDontSee('Area overview · 203 items');
    loadWholeGraph($page)
        ->assertDontSee('Showing 203 of 203 items.')
        ->assertSeeIn('header [role="status"][aria-live="polite"]', '203 items · ')
        ->assertScript(<<<'JS'
            () => {
                const button = document.querySelector('header button[aria-label^="203 items · "]');
                const text = button.textContent.trim();
                const time = text.replace('203 items · ', '');
                return /^\d{1,2}:\d{2}/.test(time)
                    && button.getAttribute('aria-label') === `${text}, loaded at ${time}, refresh`
                    && button.title === `Loaded at ${time}, click to refresh`;
            }
            JS)
        ->assertNoAccessibilityIssues(1);

    // Keyboard activation refreshes like a click.
    $page->script('() => document.querySelector(\'header button[aria-label^="203 items · "]\').focus()');
    $page->keys('header button[aria-label^="203 items · "]', 'Enter')
        ->assertScript('() => window.graphRequests.batch', 4)
        ->assertPresent('header button[aria-label^="203 items · "]')
        ->assertNoJavaScriptErrors();
});

it('keeps the status text readable inside the header button on a phone', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    $page->resize(390, 800);
    pauseSecondGraphBatch($page);

    // The text is shown, fits in the button and the viewport, and is shortened rather than cut off.
    $isReadable = <<<'JS'
        (expected) => {
            const text = document.querySelector('header [data-slot="graph-load-text"]');
            const button = text.closest('button');
            const box = text.getBoundingClientRect();
            const frame = button.getBoundingClientRect();
            const style = getComputedStyle(text);
            return text.textContent.startsWith(expected)
                && box.width >= 60
                && box.left >= frame.left && box.right <= frame.right
                && frame.left >= 0 && frame.right <= window.innerWidth
                && (text.scrollWidth <= text.clientWidth || style.textOverflow === 'ellipsis');
        }
        JS;

    $page->assertScript("() => ({$isReadable})('Load the whole brain')", true)
        ->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('html[data-graph-batch-held]')
        ->assertScript("() => ({$isReadable})('Loading 200 of 203')", true)
        ->click('header button[aria-busy="true"]')
        ->assertPresent('header button[aria-label^="Continue loading"]')
        ->assertScript("() => ({$isReadable})('Continue loading')", true);
    $page->script('() => window.graphBatchTest.release()');
    $page->click('header button[aria-label^="Continue loading"]')
        ->assertPresent('header button[aria-label^="203 items · "]')
        ->assertScript("() => ({$isReadable})('203 items · ')", true)
        // The loaded count and time fit in full.
        ->assertScript('() => { const text = document.querySelector(\'header [data-slot="graph-load-text"]\'); return text.scrollWidth <= text.clientWidth; }', true)
        ->assertNoJavaScriptErrors();
});

/** Counts graph reads so a return visit can prove it reused the kept graph. */
function countGraphRequests(AwaitableWebpage|PendingAwaitablePage $page): void
{
    $page->script(<<<'JS'
        () => {
            const fetchPage = window.fetch;
            const counts = window.graphRequests = { batch: 0, urls: [] };
            window.fetch = (input, options) => {
                if (typeof input === 'string' && input.startsWith('/graph/batch?')) {
                    counts.batch++;
                    counts.urls.push(input);
                }
                return fetchPage(input, options);
            };
        }
        JS);
}

it('shows the loaded brain again after leaving the graph and coming back', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    countGraphRequests($page);

    $page->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertPresent('header button[aria-label^="203 items · "]')
        ->assertScript('() => window.graphRequests.batch', 2)
        ->click('a[data-sidebar="menu-button"][href="/dashboard"][data-size="default"]')
        ->assertPathIs('/dashboard')
        ->click('a[data-sidebar="menu-button"][href="/graph"]')
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertPresent('header button[aria-label^="203 items · "]')
        ->assertPresent('header button[title^="Loaded at"]')
        ->assertNotPresent('header button[aria-label="Load the whole brain"]')
        ->assertScript('() => window.graphRequests.batch', 2);

    // Refresh reads the brain again through the batch endpoint and shows the new load time.
    $page->click('header button[title^="Loaded at"]')
        ->assertScript('() => window.graphRequests.batch', 4)
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertPresent('header button[aria-label^="203 items · "]')
        ->assertNoJavaScriptErrors();
});

it('loads the overview fresh once the kept graph expires', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    countGraphRequests($page);
    loadWholeGraph($page);

    // Eleven minutes later in the browser's clock.
    $page->script('() => { const now = Date.now; Date.now = () => now() + 11 * 60 * 1000; }');
    revisitGraph($page)
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertPresent('header button[title="Load the whole brain. Area overview · 203 items"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertNotPresent('header button[title^="Loaded at"]')
        ->assertScript('() => window.graphRequests.batch', 2)
        ->assertNoJavaScriptErrors();
});

it('keeps a stopped load and its cursor across navigation', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    pauseSecondGraphBatch($page);

    $page->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('html[data-graph-batch-held]')
        ->click('a[data-sidebar="menu-button"][href="/dashboard"][data-size="default"]')
        ->assertPathIs('/dashboard')
        ->assertScript('() => window.graphBatchTest.aborted', 1)
        ->click('a[data-sidebar="menu-button"][href="/graph"]')
        ->assertPresent('canvas[data-node-count="200"]')
        ->assertPresent('header button[aria-label="Continue loading (200 of 203)"]')
        ->click('header button[aria-label="Continue loading (200 of 203)"]')
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertScript('() => window.graphBatchTest.requests', 3)
        ->assertNoJavaScriptErrors();
});

it('moves overview nodes and runs beams along visible links unless reduced motion is requested', function (bool $shouldReduceMotion): void {
    $seed = graphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('dashboard', absolute: false))->inLightMode();
    if ($shouldReduceMotion) {
        $page->script(<<<'JS'
            () => {
                const matchMedia = window.matchMedia.bind(window);
                window.matchMedia = (query) => query === '(prefers-reduced-motion: reduce)'
                    ? Object.assign(new EventTarget(), { matches: true, media: query })
                    : matchMedia(query);
            }
            JS);
    }

    $page->click('a[data-sidebar="menu-button"][href="/graph"]')->assertPresent('canvas[data-node-count="2"]');
    $motion = $page->script(<<<'JS'
        () => new Promise(resolve => {
            const canvas = document.querySelector('canvas[data-node-count="2"]');
            const context = canvas.getContext('2d');
            const arc = context.arc.bind(context);
            const gradient = context.createLinearGradient.bind(context);
            const positions = new Set();
            let beams = 0;
            context.arc = (x, y, radius, ...rest) => {
                if (radius === 6) {
                    positions.add([x, y].join(','));
                }
                arc(x, y, radius, ...rest);
            };
            context.createLinearGradient = (...coordinates) => {
                beams++;
                return gradient(...coordinates);
            };
            // Sample after the one-time overview intro has settled.
            setTimeout(() => {
                positions.clear();
                beams = 0;
                canvas.dispatchEvent(new WheelEvent('wheel', { deltaY: 0, cancelable: true }));
                setTimeout(() => resolve({ moves: positions.size > 2, beams: beams > 0 }), 250);
            }, 1700);
        })
        JS);

    expect($motion)->toBe(['moves' => ! $shouldReduceMotion, 'beams' => ! $shouldReduceMotion]);
    $page->assertNoJavaScriptErrors();
})->with(['motion' => false, 'reduced motion' => true]);

it('keeps drifting with a stationary pointer and wakes on the next movement', function (): void {
    $seed = graphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit('/graph')->inLightMode()
        ->assertPresent('canvas[data-node-count="2"][data-layout-settled="true"]');

    $page->script(<<<'JS'
        () => {
            const canvas = document.querySelector('canvas[data-node-count="2"]');
            const context = canvas.getContext('2d');
            const clear = context.clearRect.bind(context);
            const arc = context.arc.bind(context);
            const gradient = context.createLinearGradient.bind(context);
            const { left, top } = canvas.getBoundingClientRect();
            const move = (offsetX, offsetY) => canvas.dispatchEvent(new PointerEvent('pointermove', {
                clientX: left + offsetX, clientY: top + offsetY, pointerType: 'mouse', bubbles: true,
            }));
            const motion = window.graphIdleTest = {
                paints: 0,
                beams: 0,
                positions: new Set(),
                move,
                stationary: setInterval(() => move(4, 4), 250),
            };

            context.clearRect = (...coordinates) => {
                motion.paints++;
                return clear(...coordinates);
            };
            context.arc = (x, y, radius, ...rest) => {
                if (radius === 6) motion.positions.add([x, y].join(','));
                return arc(x, y, radius, ...rest);
            };
            context.createLinearGradient = (...coordinates) => {
                motion.beams++;
                return gradient(...coordinates);
            };
        }
        JS);
    $page->wait(8);

    $idle = $page->script(<<<'JS'
        async () => {
            const motion = window.graphIdleTest;
            motion.paints = 0;
            motion.positions.clear();
            await new Promise(resolve => setTimeout(resolve, 600));
            clearInterval(motion.stationary);
            return { paints: motion.paints, keepsDrifting: motion.positions.size > 2 };
        }
        JS);
    $active = $page->script(<<<'JS'
        async () => {
            const motion = window.graphIdleTest;
            motion.paints = 0;
            motion.beams = 0;
            // Move over empty canvas so an ordinary hover redraw cannot account for waking.
            motion.move(28, 20);
            await new Promise(resolve => requestAnimationFrame(resolve));
            await new Promise(resolve => setTimeout(resolve, 0));
            const wakesOnNextFrame = motion.paints > 0;
            await new Promise(resolve => setTimeout(resolve, 250));
            return { paints: motion.paints, beams: motion.beams, wakesOnNextFrame };
        }
        JS);

    expect($idle['paints'])->toBeBetween(2, 5)
        ->and($idle['keepsDrifting'])->toBeTrue()
        ->and($active['wakesOnNextFrame'])->toBeTrue()
        ->and($active['paints'])->toBeGreaterThan($idle['paints'])
        ->and($active['beams'])->toBeGreaterThan($active['paints']);
    $page->assertNoJavaScriptErrors();
});

it('settles a dense graph using links and the streamed positions', function (): void {
    $seed = graphBrowserSeed();
    $items = Item::factory()->count(598)->create([
        'organisation_id' => $seed['org']->id,
        'source_id' => $seed['item']->source_id,
        'area' => 'notes',
    ]);
    $links = $items->map(function (Item $item, int $index) use ($items, $seed): array {
        $target = $items[($index + 120) % $items->count()];

        return [
            'id' => (string) Str::uuid7(),
            'from_item_id' => $item->id,
            'to_item_id' => $target->id,
            'organisation_id' => $seed['org']->id,
            'target' => $target->stable_key,
            'relation' => 'related',
        ];
    });
    foreach ($links->chunk(100) as $batch) {
        ItemLink::query()->insert($batch->values()->all());
    }

    $this->actingAs($seed['user']);
    $page = visit('/graph')->inLightMode()->assertPresent('canvas[data-node-count="2"]');
    $page->script(<<<'JS'
        () => {
            const post = Worker.prototype.postMessage;
            Worker.prototype.postMessage = function (request, ...rest) {
                if (request.nodes?.length === 601 && request.options.initialPositions) {
                    const index = new Map(request.nodes.map((node, i) => [node.id, i]));
                    const length = (positions) => request.edges.reduce((total, { from, to }) => {
                        const a = positions[index.get(from)];
                        const b = positions[index.get(to)];
                        return total + Math.hypot(a.x - b.x, a.y - b.y);
                    }, 0);
                    this.addEventListener('message', ({ data }) => {
                        if (data.id === request.id) {
                            window.graphLinkedDistanceRatio =
                                length(data.placed) / length(request.options.initialPositions);
                        }
                    });
                }
                return post.call(this, request, ...rest);
            };
        }
        JS);

    $page->click('Load the whole brain')
        ->assertPresent('canvas[data-node-count="601"][data-layout-settled="true"]')
        ->assertScript('() => window.graphLinkedDistanceRatio < 0.6', true)
        ->assertNoJavaScriptErrors();
});

it('pauses overview beams and drift during zoom and drag and resumes after input', function (): void {
    $seed = graphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit('/graph')->inLightMode()->assertPresent('canvas[data-node-count="2"]');

    $result = $page->script(<<<'JS'
        async () => {
            const canvas = document.querySelector('canvas[data-node-count="2"]');
            const ctx = canvas.getContext('2d');
            const gradient = ctx.createLinearGradient.bind(ctx);
            const arc = ctx.arc.bind(ctx);
            const positions = new Set();
            let beams = 0;
            ctx.arc = (x, y, radius, ...rest) => {
                if (radius === 6) positions.add([x, y].join(','));
                return arc(x, y, radius, ...rest);
            };
            ctx.createLinearGradient = (...coordinates) => {
                beams++;
                return gradient(...coordinates);
            };

            const wait = (ms) => new Promise(resolve => setTimeout(resolve, ms));
            const bounds = canvas.getBoundingClientRect();
            const pointer = (type, x, id, pointerType = 'mouse') => canvas.dispatchEvent(
                new PointerEvent(type, {
                    pointerId: id, pointerType, button: 0, bubbles: true,
                    clientX: bounds.left + x, clientY: bounds.top + 10,
                }),
            );
            const sample = async (input, finish) => {
                const start = beams;
                positions.clear();
                for (let i = 0; i < 6; i++) {
                    input(i);
                    await wait(35);
                }
                const paused = beams === start && positions.size === 2;
                finish();
                await wait(260);
                return paused && beams > start && positions.size > 2;
            };

            await wait(1750);
            const wheel = await sample((i) => canvas.dispatchEvent(new WheelEvent('wheel', {
                deltaY: i % 2 ? 8 : -8, cancelable: true, ctrlKey: true,
                clientX: bounds.left + bounds.width / 2,
                clientY: bounds.top + bounds.height / 2,
            })), () => {});

            pointer('pointerdown', 5, 1);
            const drag = await sample(
                (i) => pointer('pointermove', 10 + i, 1),
                () => pointer('pointerup', 15, 1),
            );

            pointer('pointerdown', 15, 2, 'touch');
            pointer('pointerdown', 40, 3, 'touch');
            const pinch = await sample(
                (i) => pointer('pointermove', 42 + (i % 2), 3, 'touch'),
                () => {
                    pointer('pointerup', 42, 3, 'touch');
                    pointer('pointerup', 15, 2, 'touch');
                },
            );
            return { wheel, drag, pinch };
        }
        JS);

    expect($result)->toBe(['wheel' => true, 'drag' => true, 'pinch' => true]);
});

it('cancels the graph request on Inertia navigation', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inDarkMode();
    pauseSecondGraphBatch($page);

    $page->click('Load the whole brain')
        ->assertPresent('html[data-graph-batch-held]')
        ->click('a[data-sidebar="menu-button"][href="/explorer"]')
        ->assertPathIs('/explorer')
        ->assertScript('() => window.graphBatchTest.aborted', 1)
        ->assertScript('() => window.graphBatchTest.requests', 2)
        ->assertNoJavaScriptErrors();
});

it('retries the same graph batch after Retry-After', function (bool $shouldStop): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    $page->script(<<<'JS'
        () => {
            const fetchPage = window.fetch;
            const requests = window.graphThrottleTest = [];
            window.fetch = (input, options) => {
                if (typeof input === 'string' && input.startsWith('/graph/batch?')) {
                    requests.push({ url: input, time: Date.now() });
                    if (requests.length === 2) {
                        document.documentElement.dataset.graphBatchThrottled = '';
                        return Promise.resolve(new Response(null, { status: 429, headers: { 'Retry-After': '2' } }));
                    }
                }

                return fetchPage(input, options);
            };
        }
        JS);

    $page->click('Load the whole brain')
        ->assertPresent('html[data-graph-batch-throttled]')
        ->assertPresent('canvas[data-node-count="200"]');

    if ($shouldStop) {
        $page->click('header button[aria-busy="true"]')
            ->assertPresent('header button[aria-label="Continue loading (200 of 203)"]')
            ->assertScript('() => window.graphThrottleTest.length', 2)
            ->click('header button[aria-label^="Continue loading"]');
    }

    $page->assertPresent('canvas[data-node-count="203"]')
        ->assertScript('() => window.graphThrottleTest.length', 3)
        ->assertScript('() => window.graphThrottleTest[2].url === window.graphThrottleTest[1].url')
        ->assertScript('() => window.graphThrottleTest[2].time - window.graphThrottleTest[1].time >= 2000')
        ->assertNoJavaScriptErrors();
})->with(['automatically' => false, 'after Stop and Continue' => true]);

/**
 * `?focus=` opens the side card with the item title, preview section text and a linked neighbour.
 */
it('shows the focused item card with preview and linked items', function (): void {
    $seed = graphBrowserSeed();

    $this->actingAs($seed['user']);
    $page = visit(route('graph', [
        'focus' => $seed['item']->stable_key,
    ], absolute: false))->inLightMode();

    $page->assertSee('Alpha root')
        ->assertSee('Preview')
        ->assertSee('The root rule says keep paths short.')
        ->assertSee('Linked items')
        ->assertSee('Beta middle')
        ->assertNoJavaScriptErrors();
});

/**
 * `?focus=` + `?to=` on a three-item chain shows the Path card with two steps and titles in order.
 */
it('shows the path card for a three-item chain', function (): void {
    $seed = graphBrowserSeed();

    $this->actingAs($seed['user']);
    $page = visit(route('graph', [
        'focus' => $seed['item']->stable_key,
        'to' => $seed['far']->stable_key,
    ], absolute: false))->inLightMode();

    $page->assertSee('Path')
        ->assertSee('2 steps')
        ->assertSeeIn('ol li:nth-child(1)', 'Alpha root')
        ->assertSeeIn('ol li:nth-child(2)', 'Beta middle')
        ->assertSeeIn('ol li:nth-child(3)', 'Gamma end')
        ->assertNoJavaScriptErrors();
});

/**
 * `?area=` and `?layout=constellations` keep Constellations selected in the View menu.
 */
it('opens with an area filter and constellations layout selected', function (): void {
    $seed = graphBrowserSeed();

    $this->actingAs($seed['user']);
    $page = visit(route('graph', [
        'area' => 'rules',
        'layout' => 'constellations',
    ], absolute: false))->inLightMode();

    $page->assertPresent('[data-slot="filter-bar"]')
        ->click('button[aria-label="View"]')
        ->assertScript(
            "() => Array.from(document.querySelectorAll('[role=\"menuitemradio\"]')).some((element) => element.textContent.includes('Group the items by area') && element.dataset.state === 'checked')",
            true,
        )
        ->assertNoJavaScriptErrors();
});

/**
 * Keyboard: the first arrow on the focused canvas selects the biggest hub and opens its card,
 * Escape clears it (#285).
 */
it('walks the graph from the keyboard', function (): void {
    $seed = graphBrowserSeed();

    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();

    $page->assertPresent('canvas[role="img"]')
        ->keys('canvas[role="img"]', ['ArrowRight'])
        ->keys('canvas[role="img"]', ['Enter'])
        ->assertQueryStringHas('area', 'notes')
        ->assertPresent('canvas[data-node-count="2"]')
        ->keys('canvas[role="img"]', ['ArrowRight'])
        ->assertSee('Beta middle')
        ->assertSee('Preview')
        ->keys('canvas[role="img"]', ['Escape'])
        ->assertDontSee('Preview')
        ->assertNoJavaScriptErrors();
});

/**
 * Review signals and freshness (#287): an item with an open proposal shows it in its card, the
 * Review filter and the freshness colours come back from the query string with their legend.
 */
it('shows review signals and the freshness view', function (): void {
    $seed = graphBrowserSeed();
    $principal = Principal::query()->where('user_id', $seed['user']->id)->firstOrFail();
    Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'proposed_by_principal_id' => $principal->id,
        'stable_key' => $seed['item']->stable_key,
    ]);

    $this->actingAs($seed['user']);
    $page = visit(route('graph', [
        'focus' => $seed['item']->stable_key,
        'review' => 'proposals',
        'colour' => 'freshness',
    ], absolute: false))->inLightMode();

    $page->assertSee('Alpha root')
        ->assertSee('1 open proposal')
        ->assertSee('Open proposals')
        ->assertSee('Waiting for review')
        ->assertSee('Today')
        ->click('button[aria-label="View"]')
        ->assertScript(
            "() => Array.from(document.querySelectorAll('[role=\"menuitemradio\"]')).some((element) => element.textContent.includes('Colour the items by when they last changed') && element.dataset.state === 'checked')",
            true,
        )
        ->assertNoJavaScriptErrors();
});

/**
 * The view can be saved as a PNG (#290): the button is there and clicking it raises no error.
 */
it('offers to save the view as an image', function (): void {
    $seed = graphBrowserSeed();

    $this->actingAs($seed['user']);
    visit(route('graph', absolute: false))->inLightMode()
        ->assertPresent('button[aria-label="Save as image"]')
        ->click('button[aria-label="Save as image"]')
        ->assertNoJavaScriptErrors();
});

/** Leaves the graph and comes back through the sidebar, as an Inertia visit in the same document. */
function revisitGraph(AwaitableWebpage|PendingAwaitablePage $page): AwaitableWebpage|PendingAwaitablePage
{
    return $page->click('a[data-sidebar="menu-button"][href="/dashboard"][data-size="default"]')
        ->assertPathIs('/dashboard')
        ->click('a[data-sidebar="menu-button"][href="/graph"]')
        ->assertPathIs('/graph');
}

function loadWholeGraph(AwaitableWebpage|PendingAwaitablePage $page): AwaitableWebpage|PendingAwaitablePage
{
    return $page->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('canvas[data-node-count="203"]');
}

it('shows a kept graph at its settled places and camera without the seed spiral', function (bool $isGrouped): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('dashboard', absolute: false))->inLightMode();
    // Reduced motion draws without the float, so two frames of the same view are identical.
    $page->script(<<<'JS'
        () => {
            const matchMedia = window.matchMedia.bind(window);
            window.matchMedia = (query) => query === '(prefers-reduced-motion: reduce)'
                ? Object.assign(new EventTarget(), { matches: true, media: query })
                : matchMedia(query);
            const frames = window.graphFrames = [[]];
            const prototype = CanvasRenderingContext2D.prototype;
            const record = (name) => {
                const draw = prototype[name];
                prototype[name] = function (...args) {
                    const { a, d, e, f } = this.getTransform();
                    // Only the graph in world space; the minimap follows the canvas height.
                    if (e === 0 && f === 0) {
                        return draw.apply(this, args);
                    }
                    const numbers = [a, d, e, f, ...args.filter((arg) => typeof arg === 'number')];
                    frames.at(-1).push(name + numbers.map((value) => value.toFixed(2)).join(','));
                    return draw.apply(this, args);
                };
            };
            const clear = prototype.clearRect;
            prototype.clearRect = function (...args) {
                frames.push([]);
                return clear.apply(this, args);
            };
            record('arc');
            record('drawImage');
        }
        JS);

    $page->click('a[data-sidebar="menu-button"][href="/graph"]');
    loadWholeGraph($page)
        ->assertPresent('canvas[data-node-count="203"][data-layout-settled="true"]');
    if ($isGrouped) {
        $page->click('button[aria-label="View"]')
            ->click('[role="menuitemradio"]:has-text("Group the items by area")')
            ->assertNotPresent('[role="menuitemradio"]')
            ->wait(0.3)
            ->assertPresent('canvas[data-node-count="203"][data-layout-settled="true"]');
    }
    $page->click('button[aria-label="Zoom in"]')
        ->wait(0.5);
    $page->script('() => document.querySelector("canvas[data-node-count]").dispatchEvent(new WheelEvent("wheel", { deltaY: 0, cancelable: true }))');
    $page->wait(0.3);
    $before = $page->script('() => JSON.stringify(window.graphFrames.filter((frame) => frame.length > 0).at(-1))');

    $page->click('a[data-sidebar="menu-button"][href="/dashboard"][data-size="default"]')
        ->assertPathIs('/dashboard');
    $page->script('() => { window.graphFrames.length = 0; window.graphFrames.push([]); }');
    $page->click('a[data-sidebar="menu-button"][href="/graph"]')
        ->assertPresent('canvas[data-node-count="203"][data-layout-settled="true"]')
        ->assertPresent('header button[title^="Loaded at"]')
        ->wait(1.5);

    $restored = $page->script('() => window.graphFrames.filter((frame) => frame.length > 0).map((frame) => JSON.stringify(frame))');

    expect($restored)->not->toBeEmpty()
        ->and(array_unique($restored))->toBe([$before]);
    // The View menu agrees with the layout on screen.
    $page->click('button[aria-label="View"]')
        ->assertPresent('[role="menuitemradio"][data-state="checked"]');
    $checked = $page->script("() => Array.from(document.querySelectorAll('[role=\"menuitemradio\"][data-state=\"checked\"]')).map((element) => element.textContent.trim())");
    expect(in_array('Group the items by area', $checked, true))->toBe($isGrouped);
    $page->assertNoJavaScriptErrors();
})->with(['free layout' => false, 'grouped layout' => true]);

it('never replaces a focused view with the kept graph', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    countGraphRequests($page);
    loadWholeGraph($page);

    // Back reloads private pages from the server, so reach the focused link by Inertia visits.
    $page->click('a[data-sidebar="menu-button"][href="/explorer"]')
        ->assertPathIs('/explorer')
        ->fill('[placeholder="Find a file…"]', 'beta')
        ->click('Beta middle')
        ->click('a[href="/graph?focus='.urlencode($seed['neighbour']->stable_key).'"]')
        ->assertQueryStringHas('focus', $seed['neighbour']->stable_key)
        ->assertPresent('canvas[data-node-count="3"]')
        ->wait(0.5)
        ->assertPresent('canvas[data-node-count="3"]')
        ->assertNotPresent('header button[title^="Loaded at"]')
        ->click('a[data-sidebar="menu-button"][href="/graph"]')
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertScript('() => window.graphRequests.batch', 2)
        ->assertNoJavaScriptErrors();
});

/** Real sign-in with database sessions, so sign-out and expiry end the browser session. */
function signInForGraphSessionTest(User $user): AwaitableWebpage|PendingAwaitablePage
{
    config(['session.driver' => 'database']);
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });

    return visit('/login')->inLightMode()
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs('/dashboard');
}

function signInAgainForGraphSessionTest(AwaitableWebpage|PendingAwaitablePage $page, User $user): AwaitableWebpage|PendingAwaitablePage
{
    return $page->assertPathIs('/login')
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs('/dashboard')
        ->click('a[data-sidebar="menu-button"][href="/graph"]');
}

it('forgets the graph when signing out with a load in flight', function (): void {
    $seed = largeGraphBrowserSeed();
    $page = signInForGraphSessionTest($seed['user'])
        ->click('a[data-sidebar="menu-button"][href="/graph"]');
    pauseSecondGraphBatch($page);
    $page->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('html[data-graph-batch-held]')
        ->click('[data-test="sidebar-menu-button"]')
        ->click('[data-test="logout-button"]');

    signInAgainForGraphSessionTest($page, $seed['user'])
        ->assertPresent('header button[title="Load the whole brain. Area overview · 203 items"]')
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertNoJavaScriptErrors();
});

it('forgets the graph when the session expires', function (): void {
    $seed = largeGraphBrowserSeed();
    $page = signInForGraphSessionTest($seed['user'])
        ->click('a[data-sidebar="menu-button"][href="/graph"]');
    loadWholeGraph($page);

    DB::table('sessions')->where('user_id', $seed['user']->getKey())->update([
        'last_activity' => now()->subMinutes((int) config('session.lifetime') + 1)->timestamp,
    ]);
    $page->click('a[data-sidebar="menu-button"][href="/dashboard"][data-size="default"]');

    signInAgainForGraphSessionTest($page, $seed['user'])
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertNoJavaScriptErrors();
});

it('forgets the graph when the scope changes with a load in flight', function (): void {
    $seed = largeGraphBrowserSeed();
    Company::factory()->client()->create(['organisation_id' => $seed['org']->id, 'name' => 'Acme Client']);
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    pauseSecondGraphBatch($page);

    $page->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('html[data-graph-batch-held]')
        ->click('[data-test="scope-switcher"]')
        ->click('[role="menuitemradio"]:has-text("Acme Client")')
        ->assertSeeIn('[data-test="scope-switcher"]', 'Acme Client')
        ->click('[data-test="scope-switcher"]')
        ->click('[role="menuitemradio"][aria-label="All companies"]')
        ->assertSeeIn('[data-test="scope-switcher"]', 'All companies');

    revisitGraph($page)
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertScript('() => window.graphBatchTest.aborted', 1)
        ->assertNoJavaScriptErrors();
});

it('drops the streamed graph when a batch rejects the session or scope', function (int $status): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    $page->script(<<<JS
        () => {
            const fetchPage = window.fetch;
            const state = window.graphRejectTest = { batches: 0 };
            window.fetch = (input, options) => {
                if (typeof input === 'string' && input.startsWith('/graph/batch?') && ++state.batches === 2) {
                    return Promise.resolve(new Response('{}', { status: {$status} }));
                }

                return fetchPage(input, options);
            };
        }
        JS);

    $page->click('header button[aria-label="Load the whole brain"]')
        ->assertScript('() => window.graphRejectTest.batches', 2)
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertPresent('header button[title="Load the whole brain. Area overview · 203 items"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertNotPresent('header button[aria-label^="Continue loading"]');

    revisitGraph($page)
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertNoJavaScriptErrors();
})->with(['scope changed' => 409, 'signed out' => 401, 'no perimeter' => 404, 'access withdrawn' => 403]);

it('drops a snapshot on screen when it expires while the page stays open', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    loadWholeGraph($page);

    // Come back a second and a half before the snapshot expires, then stay on the page.
    $page->script('() => { const now = Date.now; Date.now = () => now() + 10 * 60 * 1000 - 1500; }');
    revisitGraph($page)
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertPresent('header button[title^="Loaded at"]')
        ->wait(2.5)
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertNotPresent('header button[title^="Loaded at"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertNoJavaScriptErrors();
});

it('drops a snapshot on screen when another tab signs out or invalidates it', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    loadWholeGraph($page);
    revisitGraph($page)->assertPresent('canvas[data-node-count="203"]')->assertPresent('header button[title^="Loaded at"]');

    // Another tab of this browser announces that the kept graph must go; no graph data travels.
    $page->script("() => new BroadcastChannel('instituta-graph-session').postMessage('clear')");
    $page->assertPresent('canvas[data-node-count="2"]')
        ->assertNotPresent('header button[title^="Loaded at"]');
    revisitGraph($page)
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertNoJavaScriptErrors();
});

it('rereads the first product batch on Refresh instead of continuing from the old cursor', function (): void {
    $seed = graphBrowserSeed();
    $company = Company::factory()->client()->create(['organisation_id' => $seed['org']->id, 'name' => 'Acme Client']);
    $product = Product::factory()->create(['company_id' => $company->id, 'name' => 'Portal', 'inherits_from_parent' => false]);
    $scope = ['organisation_id' => $seed['org']->id, 'company_id' => $company->id, 'product_id' => $product->id];
    $source = Source::factory()->create([...$scope, 'scope_type' => ScopeTypeEnum::Product]);
    Item::factory()->count(BrainGraphService::NODE_PAGE_SIZE + 3)
        ->sequence(fn (Sequence $sequence): array => ['path' => "portal/item-{$sequence->index}.md"])
        ->create([...$scope, 'source_id' => $source->id, 'area' => 'notes']);
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode()
        ->click('[data-test="scope-switcher"]')
        ->click('[role="menuitemradio"]:has-text("Portal")')
        ->assertPresent('canvas[data-node-count="200"]');
    countGraphRequests($page);

    $page->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertScript('() => window.graphRequests.batch', 1);
    revisitGraph($page)
        ->assertPresent('canvas[data-node-count="203"]')
        ->click('header button[title^="Loaded at"]')
        ->assertScript('() => window.graphRequests.batch', 3)
        ->assertPresent('canvas[data-node-count="203"]')
        ->assertScript("() => !new URL(window.graphRequests.urls[1], location.origin).searchParams.get('after')")
        ->assertScript("() => Boolean(new URL(window.graphRequests.urls[2], location.origin).searchParams.get('after'))")
        ->assertNoJavaScriptErrors();
});

it('keeps a partial graph off screen after an invalidation during an active load', function (): void {
    $seed = largeGraphBrowserSeed();
    $this->actingAs($seed['user']);
    $page = visit(route('graph', absolute: false))->inLightMode();
    pauseSecondGraphBatch($page);

    $page->click('header button[aria-label="Load the whole brain"]')
        ->assertPresent('html[data-graph-batch-held]')
        ->assertPresent('canvas[data-node-count="200"]');

    // Invalidate while the second batch is in flight: its abort and final publish must not bring the 200 back.
    $page->script("() => new BroadcastChannel('instituta-graph-session').postMessage('clear')");
    $page->assertScript('() => window.graphBatchTest.aborted', 1)
        ->wait(1)
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertPresent('header button[title="Load the whole brain. Area overview · 203 items"]')
        ->assertPresent('header button[aria-label="Load the whole brain"]')
        ->assertNotPresent('header button[aria-label^="Continue loading"]');

    revisitGraph($page)
        ->assertPresent('canvas[data-node-count="2"]')
        ->assertNoJavaScriptErrors();
});
