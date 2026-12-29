<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A malformed id must never reach Postgres as uuid text (which fails with a 500). In a URL it
 * is a 404; in request data it is a 422. Every API route is checked automatically.
 */
class MalformedIdTest extends TestCase
{
    use RefreshDatabase;

    /** Route parameters that are not model ids. */
    /** Route parameters that are not ids: a file path, and a template's slug (its own [a-z_] pattern). */
    private const NOT_IDS = ['path', 'templateKey'];

    private User $me;

    private Workspace $workspace;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->me = User::factory()->create();
        $this->workspace = Workspace::factory()->create(['owner_id' => $this->me->id]);
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->me->id, 'role' => 'owner']);
        $this->project = Project::findOrFail(
            $this->actingAs($this->me)->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Plan'])->json('id')
        );
    }

    /** @return iterable<RoutingRoute> */
    private function apiRoutesWithIds(): iterable
    {
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/') && array_diff($route->parameterNames(), self::NOT_IDS)) {
                yield $route;
            }
        }
    }

    public function test_every_id_route_parameter_only_matches_a_uuid(): void
    {
        $checked = 0;
        foreach ($this->apiRoutesWithIds() as $route) {
            foreach (array_diff($route->parameterNames(), self::NOT_IDS) as $name) {
                // The verification link's id and hash are covered by its signature instead.
                if ($route->getName() === 'verification.verify') {
                    continue;
                }
                $this->assertArrayHasKey($name, $route->wheres, "{$route->uri()}: {{$name}} has no uuid pattern");
                $this->assertTrue(preg_match('/^'.$route->wheres[$name].'$/', (string) Str::uuid()) === 1);
                $this->assertSame(0, preg_match('/^'.$route->wheres[$name].'$/', 'not-a-uuid'));
                $checked++;
            }
        }
        $this->assertGreaterThan(100, $checked);
    }

    public function test_malformed_ids_in_any_api_url_are_404_not_500(): void
    {
        $tried = 0;
        foreach ($this->apiRoutesWithIds() as $route) {
            $uri = $route->uri();
            foreach (array_diff($route->parameterNames(), self::NOT_IDS) as $name) {
                $uri = preg_replace('/\{'.$name.'\??\}/', 'not-a-uuid', $uri);
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $response = $this->actingAs($this->me)->json($method, '/'.$uri);
                if ($route->getName() === 'verification.verify') {
                    $this->assertSame(403, $response->status(), "{$method} /{$uri}");
                } else {
                    $this->assertSame(404, $response->status(), "{$method} /{$uri}: ".$response->getContent());
                }
                $tried++;
            }
        }
        $this->assertGreaterThan(100, $tried);
    }

    public function test_well_formed_but_unknown_ids_are_404(): void
    {
        $unknown = (string) Str::uuid();
        $this->actingAs($this->me)->getJson("/api/workspaces/{$unknown}")->assertNotFound();
        $this->getJson("/api/workspaces/{$this->workspace->id}/projects/{$unknown}")->assertNotFound();
        $this->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks/{$unknown}")->assertNotFound();
        $this->getJson("/api/tasks/{$unknown}/comments")->assertNotFound();
    }

    /** @return array<string, array{string, string, array}> */
    public static function badRequestData(): array
    {
        return [
            'search workspace' => ['GET', '/api/search?q=plan&workspace_id=not-a-uuid', []],
            'task template' => ['POST', '{base}/tasks', ['template_id' => 'not-a-uuid']],
            'task sprint' => ['POST', '{base}/tasks', ['title' => 'T', 'sprint_id' => 'not-a-uuid']],
            'assignee filter' => ['GET', '{base}/tasks?assignee_ids[]=not-a-uuid', []],
            'bulk task ids' => ['POST', '{base}/tasks/bulk', ['task_ids' => ['not-a-uuid'], 'action' => 'delete']],
        ];
    }

    /** One request per case: a rejected uuid aborts the test's wrapping transaction. */
    #[DataProvider('badRequestData')]
    public function test_malformed_ids_in_request_data_are_422_not_500(string $method, string $url, array $data): void
    {
        $base = "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}";

        $this->actingAs($this->me)->json($method, str_replace('{base}', $base, $url), $data)->assertUnprocessable();
    }
}
