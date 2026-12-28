<?php

namespace Tests\Feature;

use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Dashboard summary, project stats, workload and task filters are computed over the full
 * data set and from real completion times. Synthetic data only; "today" is pinned.
 */
class DashboardAndStatsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private Workspace $workspace;

    private Project $project;

    private const TODAY = '2030-01-09';   // a Wednesday

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2030, 1, 9)->setTime(12, 0));

        $this->me = User::factory()->create();
        $this->workspace = Workspace::factory()->create(['owner_id' => $this->me->id]);
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->me->id, 'role' => 'owner']);
        $this->project = Project::findOrFail(
            $this->actingAs($this->me)->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Plan'])->json('id')
        );
    }

    private function task(array $attrs): Task
    {
        $id = $this->postJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks", $attrs + ['title' => 'T'])
            ->assertCreated()->json('id');

        return Task::findOrFail($id);
    }

    /** An unassigned task, as an import creates them. */
    private function unassigned(array $attrs): Task
    {
        $t = $this->task($attrs);
        $t->assignees()->detach();

        return $t;
    }

    private function complete(Task $t, string $when): void
    {
        $this->travelTo(now()->parse($when));
        $this->patchJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks/{$t->id}", ['status' => 'done'])->assertOk();
        $this->travelTo(now()->setDate(2030, 1, 9)->setTime(12, 0));
    }

    private function seedPlan(): array
    {
        $t = [
            'overdue' => $this->unassigned(['title' => 'Overdue', 'due_date' => '2030-01-07', 'planned_minutes' => 30]),
            'today1' => $this->unassigned(['title' => 'Today 1', 'due_date' => self::TODAY, 'planned_minutes' => 60]),
            'today2' => $this->task(['title' => 'Today 2', 'due_date' => self::TODAY, 'planned_minutes' => 45]),
            'soon' => $this->unassigned(['title' => 'Soon', 'due_date' => '2030-01-12', 'planned_minutes' => 20]),
            'far' => $this->unassigned(['title' => 'Far', 'due_date' => '2030-02-20']),
            'doneThisWeek' => $this->unassigned(['title' => 'Done this week', 'due_date' => '2030-01-08']),
            'doneLastWeek' => $this->unassigned(['title' => 'Done last week', 'due_date' => '2030-01-03']),
        ];
        $this->complete($t['doneThisWeek'], '2030-01-08 10:00');
        $this->complete($t['doneLastWeek'], '2030-01-03 10:00');

        return $t;
    }

    public function test_dashboard_counts_cover_everything_not_a_page(): void
    {
        $this->seedPlan();
        // 30 more open tasks far in the future: the old dashboard only saw 10 tasks.
        for ($i = 0; $i < 30; $i++) {
            $this->unassigned(['title' => "Bulk {$i}", 'due_date' => '2030-03-01']);
        }

        $r = $this->getJson("/api/workspaces/{$this->workspace->id}/dashboard?date=".self::TODAY)->assertOk();

        $r->assertJsonPath('counts.total', 37)
            ->assertJsonPath('counts.done', 2)
            ->assertJsonPath('counts.open', 35)
            ->assertJsonPath('counts.overdue', 1)
            ->assertJsonPath('counts.due_today', 2)
            ->assertJsonPath('counts.due_next_7_days', 1)
            ->assertJsonPath('trend.completed_this_week', 1)
            ->assertJsonPath('trend.completed_last_week', 1)
            ->assertJsonPath('today.planned_minutes', 105)
            ->assertJsonPath('today.logged_minutes', 0);

        // Upcoming excludes overdue and today, and stops at 7 days.
        $this->assertSame(['Soon'], collect($r->json('upcoming'))->pluck('title')->all());
        $this->assertSame(['Overdue'], collect($r->json('overdue'))->pluck('title')->all());
        $this->assertEqualsCanonicalizing(['Today 1', 'Today 2'], collect($r->json('today.tasks'))->pluck('title')->all());
    }

    public function test_dashboard_mine_excludes_other_peoples_work(): void
    {
        $this->seedPlan();
        $colleague = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $colleague->id, 'role' => 'member']);
        $theirs = $this->task(['title' => 'Theirs', 'due_date' => self::TODAY]);
        $theirs->assignees()->sync([$colleague->id]);

        $mine = $this->getJson("/api/workspaces/{$this->workspace->id}/dashboard?date=".self::TODAY)->json('counts.due_today');
        $all = $this->getJson("/api/workspaces/{$this->workspace->id}/dashboard?scope=all&date=".self::TODAY)->json('counts.due_today');

        $this->assertSame(2, $mine);
        $this->assertSame(3, $all);
    }

    public function test_dashboard_today_follows_the_client_date(): void
    {
        $this->seedPlan();

        $this->getJson("/api/workspaces/{$this->workspace->id}/dashboard?date=2030-01-12")
            ->assertOk()->assertJsonPath('counts.due_today', 1)->assertJsonPath('today.tasks.0.title', 'Soon');
    }

    public function test_dashboard_is_scoped_for_guests_and_refused_for_outsiders(): void
    {
        $this->seedPlan();
        $guest = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $guest->id, 'role' => 'guest']);

        $this->actingAs($guest)->getJson("/api/workspaces/{$this->workspace->id}/dashboard?scope=all")
            ->assertOk()->assertJsonPath('counts.total', 0);
        $this->actingAs(User::factory()->create())->getJson("/api/workspaces/{$this->workspace->id}/dashboard")
            ->assertForbidden();
    }

    public function test_project_stats_use_completion_time_labels_and_minutes(): void
    {
        $t = $this->seedPlan();
        // Editing an old done task must not make it "completed recently".
        $this->travelTo(now()->parse('2030-01-09 11:00'));
        $label = Label::create(['workspace_id' => $this->workspace->id, 'created_by' => $this->me->id, 'name' => 'Python']);
        $t['doneThisWeek']->labels()->attach($label->id);
        $t['today1']->labels()->attach($label->id);
        DB::table('task_time_logs')->insert([
            'id' => (string) Str::uuid(), 'task_id' => $t['today1']->id, 'user_id' => $this->me->id,
            'started_at' => now(), 'ended_at' => now(), 'duration_minutes' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->patchJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks/{$t['far']->id}", ['due_date' => '2030-02-25'])->assertOk();

        $r = $this->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/stats?days=3")->assertOk();

        $r->assertJsonPath('tasks_completed_last_30_days', 1)   // only the one completed within 3 days
            ->assertJsonPath('rescheduled_tasks', 1)
            ->assertJsonPath('planned_minutes', 155)
            ->assertJsonPath('logged_minutes', 25)
            ->assertJsonPath('progress_by_label.0.name', 'Python')
            ->assertJsonPath('progress_by_label.0.total', 2)
            ->assertJsonPath('progress_by_label.0.done', 1)
            ->assertJsonPath('progress_by_label.0.planned_minutes', 60);

        $this->getJson("/api/workspaces/{$this->workspace->id}/dashboard?date=".self::TODAY)
            ->assertJsonPath('counts.rescheduled', 1)
            ->assertJsonPath('today.logged_minutes', 25);
    }

    public function test_workload_counts_open_work_only_and_includes_unassigned(): void
    {
        $this->seedPlan();

        $rows = collect($this->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/workload")->assertOk()->json());

        $unassigned = $rows->firstWhere('user.id', 'unassigned');
        $me = $rows->firstWhere('user.id', $this->me->id);
        $this->assertSame('unassigned', $rows->last()['user']['id']);
        $this->assertSame(4, $unassigned['total_tasks']);          // overdue, today1, soon, far (done excluded)
        $this->assertSame(1, $unassigned['overdue_count']);
        $this->assertSame(110, $unassigned['planned_minutes']);
        $this->assertSame(60, $unassigned['today_planned_minutes']);
        $this->assertSame(60, $unassigned['daily_planned_minutes'][self::TODAY]);
        $this->assertSame(1, $me['total_tasks']);                  // today2
        $this->assertSame(45, $me['today_planned_minutes']);
    }

    public function test_task_index_search_and_rescheduled_filters(): void
    {
        $t = $this->seedPlan();
        $this->patchJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks/{$t['soon']->id}", ['due_date' => '2030-01-15'])->assertOk();
        $url = "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks";

        $titles = fn (string $q) => collect($this->getJson($url.$q)->assertOk()->json())->flatten(1)->pluck('title')->sort()->values()->all();

        $this->assertSame(['Today 1', 'Today 2'], $titles('?search=today'));
        $this->assertSame([], $titles('?search=%25'));           // a literal % matches nothing here
        $this->assertSame(['Soon'], $titles('?is_rescheduled=1'));
    }

    public function test_guest_project_member_only_sees_own_projects_in_dashboard(): void
    {
        $this->seedPlan();
        $guest = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $guest->id, 'role' => 'guest']);
        ProjectMember::create(['project_id' => $this->project->id, 'user_id' => $guest->id, 'role' => 'viewer']);

        $this->actingAs($guest)->getJson("/api/workspaces/{$this->workspace->id}/dashboard?scope=all")
            ->assertOk()->assertJsonPath('counts.total', 7);
    }
}
