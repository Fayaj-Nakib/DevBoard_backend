<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\Record;
use App\Models\RecordChange;
use App\Models\RecordField;
use App\Models\RecordLink;
use App\Models\RecordType;
use App\Models\SavedView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\BuildsTrackers;
use Tests\TestCase;

/**
 * Every tracker route, walked automatically (new routes are covered without editing this
 * test): outsiders, guests and members of another workspace mixing ids get no data and change
 * nothing; private saved views stay private.
 */
class TrackerIsolationTest extends TestCase
{
    use BuildsTrackers, RefreshDatabase;

    private Workspace $mine;

    private Workspace $theirs;

    private User $me;

    private User $them;

    private User $guest;

    private RecordType $theirType;

    private RecordType $myType;

    private array $theirIds;

    private array $myIds;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->theirs, $u] = $this->workspaceWith(['owner', 'guest']);
        $this->them = $u['owner'];
        $this->guest = $u['guest'];
        [$this->mine, $m] = $this->workspaceWith(['owner']);
        $this->me = $m['owner'];

        $this->theirType = $this->jobTracker($this->theirs, $this->them);
        $this->app['auth']->forgetGuards();
        $this->myType = $this->jobTracker($this->mine, $this->me);

        $this->theirIds = $this->fixtures($this->theirs, $this->theirType, $this->them);
        $this->myIds = $this->fixtures($this->mine, $this->myType, $this->me);
    }

    private function fixtures(Workspace $ws, RecordType $type, User $owner): array
    {
        $this->app['auth']->forgetGuards();
        $record = $this->addRecord($ws, $type, $owner, ['company' => "Secret {$ws->name}", 'stage' => 'opt_offer']);
        $view = $this->actingAs($owner)->postJson($this->base($ws, $type, '/views'), ['name' => 'Private'])->assertCreated();
        $other = $this->addRecord($ws, $type, $owner, ['company' => "Other {$ws->name}"]);
        $link = $this->actingAs($owner)->postJson($this->base($ws, $type, "/records/{$record['id']}/links"), ['target_record_id' => $other['id']])->assertCreated();
        $import = $this->actingAs($owner)->post($this->base($ws, $type, '/imports'), [
            'file' => UploadedFile::fake()->createWithContent('jobs.csv', "Company,Role\nImported {$ws->name},Analyst\n"),
        ], ['Accept' => 'application/json'])->assertCreated();

        return [
            'workspace' => $ws->id, 'recordType' => $type->id, 'record' => $record['id'],
            'recordField' => $type->fields->firstWhere('key', 'role')->id, 'savedView' => $view->json('id'),
            'recordLink' => $link->json('id'),
            'importBatch' => $import->json('id'),
        ];
    }

    /** @return list<array{string, string, RoutingRoute}> method, uri template, route */
    private function trackerRoutes(): array
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/workspaces/{workspace}/record-types')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $routes[] = [$method, $route->uri(), $route];
                }
            }
        }
        $this->assertGreaterThanOrEqual(27, count($routes));

        return $routes;
    }

    private function url(string $uri, array $ids): string
    {
        foreach ($ids as $name => $id) {
            $uri = str_replace('{'.$name.'}', $id, $uri);
        }

        return '/'.$uri;
    }

    private function snapshot(): array
    {
        return [
            'types' => RecordType::orderBy('id')->get(['id', 'name', 'archived_at', 'dedup_fields', 'title_field_key'])->toArray(),
            'fields' => RecordField::orderBy('id')->get(['id', 'label', 'type', 'config', 'position', 'archived_at'])->toArray(),
            'records' => Record::orderBy('id')->get(['id', 'values', 'version', 'archived_at'])->toArray(),
            'views' => SavedView::orderBy('id')->get(['id', 'name', 'is_shared'])->toArray(),
            'changes' => RecordChange::count(),
            'links' => RecordLink::orderBy('id')->get(['id', 'record_id', 'target_record_id', 'task_id'])->toArray(),
            'imports' => ImportBatch::orderBy('id')->get(['id', 'undone_at', 'created_count'])->toArray(),
        ];
    }

    private function assertNoLeak(string $body, string $what): void
    {
        $this->assertStringNotContainsString('Secret '.$this->theirs->name, $body, "{$what} leaked their record");
        $this->assertStringNotContainsString($this->theirIds['savedView'], $body, "{$what} leaked their view");
    }

    public function test_outsiders_and_guests_are_refused_on_every_tracker_route(): void
    {
        $before = $this->snapshot();

        foreach (['outsider' => $this->me, 'guest' => $this->guest] as $who => $user) {
            $this->app['auth']->forgetGuards();
            foreach ($this->trackerRoutes() as [$method, $uri]) {
                $response = $this->actingAs($user)->json($method, $this->url($uri, $this->theirIds), [
                    'name' => 'Hacked', 'label' => 'Hacked', 'type' => 'text', 'values' => ['company' => 'Hacked'],
                    'confirm_name' => 'Job Applications', 'ids' => [$this->theirIds['record']], 'action' => 'archive',
                ]);
                $this->assertContains($response->status(), [403, 404], "{$who}: {$method} {$uri} returned {$response->status()}");
                $this->assertNoLeak((string) $response->getContent(), "{$who}: {$method} {$uri}");
            }
        }

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_ids_from_another_workspace_are_not_found_through_my_workspace(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->me);

        // My workspace in the URL with each of their ids in turn, then all of them at once.
        foreach ($this->trackerRoutes() as [$method, $uri, $route]) {
            $params = array_diff($route->parameterNames(), ['workspace']);
            $variants = array_map(fn ($p) => [$p => $this->theirIds[$p]], $params);
            if (count($params) > 1) {
                $variants[] = array_intersect_key($this->theirIds, array_flip($params));
            }
            foreach ($variants as $foreign) {
                $response = $this->json($method, $this->url($uri, $foreign + $this->myIds), [
                    'name' => 'Hacked', 'values' => ['company' => 'Hacked'], 'ids' => [$this->theirIds['record']], 'action' => 'archive',
                ]);
                $this->assertSame(404, $response->status(), "{$method} {$uri} with their ".implode(', ', array_keys($foreign)).' returned '.$response->status());
                $this->assertNoLeak((string) $response->getContent(), "{$method} {$uri}");
            }
        }

        // Bulk with a foreign record id in my own tracker: refused, nothing changes.
        $this->postJson($this->base($this->mine, $this->myType, '/records/bulk'), ['action' => 'archive', 'ids' => [$this->theirIds['record']]])
            ->assertUnprocessable();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_private_views_stay_private_within_a_workspace(): void
    {
        $colleague = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->theirs->id, 'user_id' => $colleague->id, 'role' => 'admin']);
        $this->actingAs($colleague);
        $views = $this->base($this->theirs, $this->theirType, '/views');

        $this->getJson($views)->assertOk()->assertJsonCount(0);
        $this->patchJson("{$views}/{$this->theirIds['savedView']}", ['name' => 'x'])->assertNotFound();
        $this->deleteJson("{$views}/{$this->theirIds['savedView']}")->assertNotFound();
        $this->putJson("{$views}/{$this->theirIds['savedView']}/default")->assertNotFound();
    }

    public function test_tracker_data_never_appears_in_other_workspaces_lists(): void
    {
        $this->actingAs($this->me);
        $this->getJson($this->base($this->mine))->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $this->myType->id);
        $body = $this->getJson($this->base($this->mine, $this->myType, '/records').'?archived=include&q=Secret')->assertOk();
        $this->assertSame(1, $body->json('meta.total'));
        $this->assertNoLeak((string) $body->getContent(), 'my records list');
    }
}
