<?php

namespace Tests\Feature;

use App\Models\GitHubIntegration;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\LocalDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Regression tests for the production audit defects fixed in M1 (D3, D4, D8, D10).
 * Synthetic data only; the clock is pinned.
 */
class ProductionDefectsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private Workspace $workspace;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        // 23:30 UTC on 9 Jan: users east of UTC are already on 10 Jan.
        $this->travelTo(now('UTC')->setDate(2030, 1, 9)->setTime(23, 30));

        $this->me = User::factory()->create();
        $this->workspace = Workspace::factory()->create(['owner_id' => $this->me->id]);
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->me->id, 'role' => 'owner']);
        $this->project = Project::findOrFail(
            $this->actingAs($this->me)->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Plan'])->json('id')
        );
    }

    private function url(string $suffix = ''): string
    {
        return "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}{$suffix}";
    }

    private function task(array $attrs): Task
    {
        return Task::findOrFail($this->postJson($this->url('/tasks'), $attrs + ['title' => 'T'])->assertCreated()->json('id'));
    }

    /* ── D3: one "today" for every overdue rule ─────────────────────────── */

    public function test_local_date_accepts_only_dates_within_a_day_of_utc(): void
    {
        $at = fn (?string $header) => LocalDate::todayString(
            Request::create('/', 'GET', [], [], [], $header ? ['HTTP_X_LOCAL_DATE' => $header] : [])
        );

        $this->assertSame('2030-01-09', $at(null));
        $this->assertSame('2030-01-10', $at('2030-01-10'));
        $this->assertSame('2030-01-08', $at('2030-01-08'));
        $this->assertSame('2030-01-09', $at('2030-01-12'), 'more than a day away is ignored');
        $this->assertSame('2030-01-09', $at('2030-02-30'), 'invalid dates are ignored');
        $this->assertSame('2030-01-09', $at('garbage'));
    }

    public function test_overdue_counts_agree_across_endpoints_and_follow_the_local_date(): void
    {
        $this->task(['title' => 'Due 9th', 'due_date' => '2030-01-09']);
        $this->task(['title' => 'Due 8th', 'due_date' => '2030-01-08']);
        $done = $this->task(['title' => 'Done, due 8th', 'due_date' => '2030-01-08']);
        $this->patchJson($this->url("/tasks/{$done->id}"), ['status' => 'done'])->assertOk();

        foreach (['2030-01-09' => 1, '2030-01-10' => 2] as $local => $expected) {
            $h = ['X-Local-Date' => $local];

            $this->getJson("/api/workspaces/{$this->workspace->id}/dashboard?scope=all&date={$local}", $h)
                ->assertOk()->assertJsonPath('counts.overdue', $expected);

            $this->getJson($this->url('/stats'), $h)->assertOk()->assertJsonPath('overdue_tasks', $expected);

            $projects = $this->getJson("/api/workspaces/{$this->workspace->id}/projects", $h)->assertOk()->json();
            $row = collect($projects['data'] ?? $projects)->firstWhere('id', $this->project->id);
            $this->assertSame($expected, (int) $row['overdue_tasks_count'], "project list on {$local}");

            $listed = collect($this->getJson($this->url('/tasks?is_overdue=1'), $h)->assertOk()->json())->flatten(1);
            $this->assertCount($expected, $listed, "task filter on {$local}");
        }
    }

    /* ── D4: List view shows the sprint ───────────────────────────────── */

    public function test_task_list_includes_the_sprint(): void
    {
        $sprint = Sprint::create([
            'project_id' => $this->project->id, 'created_by' => $this->me->id, 'name' => 'Sprint 1',
            'start_date' => '2030-01-06', 'end_date' => '2030-01-19', 'status' => 'active',
        ]);
        $this->task(['title' => 'In sprint', 'sprint_id' => $sprint->id]);

        $task = collect($this->getJson($this->url('/tasks'))->assertOk()->json())->flatten(1)->firstWhere('title', 'In sprint');
        $this->assertSame('Sprint 1', $task['sprint']['name'] ?? null);
    }

    /* ── D8: workspace counts ─────────────────────────────────────────── */

    public function test_workspace_list_counts_members_and_active_projects(): void
    {
        $other = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $other->id, 'role' => 'member']);
        $archived = Project::findOrFail($this->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Old'])->json('id'));
        $archived->forceFill(['archived_at' => now()])->save();

        $ws = collect($this->getJson('/api/workspaces')->assertOk()->json())->firstWhere('id', $this->workspace->id);
        $this->assertSame(2, (int) $ws['members_count']);
        $this->assertSame(1, (int) $ws['projects_count']);
    }

    /* ── D10: endpoints that returned 500 ─────────────────────────────── */

    public function test_github_status_reads_the_integrations_table(): void
    {
        $this->getJson("/api/workspaces/{$this->workspace->id}/github")->assertOk()->assertJson(['connected' => false]);

        GitHubIntegration::create([
            'workspace_id' => $this->workspace->id, 'access_token' => 'synthetic-token',
            'github_username' => 'octo-test', 'webhook_secret' => str_repeat('a', 40),
        ]);

        $this->getJson("/api/workspaces/{$this->workspace->id}/github")
            ->assertOk()->assertJson(['connected' => true, 'github_username' => 'octo-test'])
            ->assertJsonMissing(['access_token' => 'synthetic-token']);
    }

    public function test_search_matches_task_descriptions_without_ambiguous_columns(): void
    {
        $this->patchJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}", ['description' => 'Project about Kafka']);
        $this->task(['title' => 'Read docs', 'description' => 'Kafka partitions 50% done']);

        $res = $this->getJson('/api/search?'.http_build_query(['q' => 'kafka', 'workspace_id' => $this->workspace->id]))->assertOk();
        $this->assertContains('Read docs', collect($res->json('tasks'))->pluck('title'));

        // LIKE wildcards are literal: "0%" must not match everything.
        $res = $this->getJson('/api/search?'.http_build_query(['q' => '_x%', 'workspace_id' => $this->workspace->id]))->assertOk();
        $this->assertEmpty($res->json('tasks'));
    }
}
