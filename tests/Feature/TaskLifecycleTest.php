<?php

namespace Tests\Feature;

use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Status/column consistency, status history, completion time and planned minutes,
 * whichever endpoint changes the task. Synthetic data only.
 */
class TaskLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Workspace $workspace;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->workspace = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->owner->id, 'role' => 'owner']);

        $this->project = Project::findOrFail(
            $this->actingAs($this->owner)
                ->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Lifecycle'])
                ->assertCreated()->json('id')
        );
    }

    private function url(string $suffix = ''): string
    {
        return "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks{$suffix}";
    }

    private function column(string $slug): ProjectStatus
    {
        return ProjectStatus::where('project_id', $this->project->id)->where('slug', $slug)->firstOrFail();
    }

    private function newTask(array $attrs = []): Task
    {
        $id = $this->postJson($this->url(), ['title' => 'Write tests'] + $attrs)->assertCreated()->json('id');

        return Task::findOrFail($id);
    }

    public function test_create_stores_planned_minutes_and_original_due_date(): void
    {
        $task = $this->newTask(['planned_minutes' => 45, 'due_date' => '2030-01-05']);

        $this->assertSame(45, $task->planned_minutes);
        $this->assertSame('2030-01-05', $task->original_due_date->toDateString());
        $this->assertNull($task->completed_at);
    }

    public function test_rescheduling_keeps_the_original_due_date(): void
    {
        $task = $this->newTask(['due_date' => '2030-01-05']);

        $this->patchJson($this->url("/{$task->id}"), ['due_date' => '2030-01-09'])->assertOk();

        $task->refresh();
        $this->assertSame('2030-01-09', $task->due_date->toDateString());
        $this->assertSame('2030-01-05', $task->original_due_date->toDateString());
    }

    public function test_drag_and_drop_reorder_moves_status_and_records_history(): void
    {
        $task = $this->newTask();
        $done = $this->column('done');

        $this->patchJson($this->url('/reorder'), [
            'tasks' => [['id' => $task->id, 'project_status_id' => $done->id, 'position' => 0]],
        ])->assertOk();

        $task->refresh();
        $this->assertSame('done', $task->status);
        $this->assertSame($done->id, $task->project_status_id);
        $this->assertNotNull($task->completed_at);
        $this->assertDatabaseHas('task_status_history', ['task_id' => $task->id, 'to_status_id' => $done->id]);
    }

    public function test_reorder_within_a_column_records_no_history(): void
    {
        $task = $this->newTask();

        $this->patchJson($this->url('/reorder'), [
            'tasks' => [['id' => $task->id, 'project_status_id' => $task->project_status_id, 'position' => 3]],
        ])->assertOk();

        $this->assertSame(3, $task->refresh()->position);
        $this->assertDatabaseMissing('task_status_history', ['task_id' => $task->id]);
    }

    public function test_reorder_rejects_a_column_of_another_project(): void
    {
        $task = $this->newTask();
        $otherId = $this->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Other'])->json('id');
        $foreign = ProjectStatus::where('project_id', $otherId)->where('slug', 'done')->firstOrFail();

        $this->patchJson($this->url('/reorder'), [
            'tasks' => [['id' => $task->id, 'project_status_id' => $foreign->id, 'position' => 0]],
        ])->assertStatus(422);

        $this->assertNotSame($foreign->id, $task->refresh()->project_status_id);
    }

    public function test_bulk_move_status_moves_the_column_too(): void
    {
        $a = $this->newTask();
        $b = $this->newTask(['title' => 'Second']);
        $done = $this->column('done');

        $this->postJson($this->url('/bulk'), [
            'task_ids' => [$a->id, $b->id],
            'action' => 'move_status',
            'payload' => ['status' => 'done'],
        ])->assertOk();

        foreach ([$a, $b] as $t) {
            $t->refresh();
            $this->assertSame('done', $t->status);
            $this->assertSame($done->id, $t->project_status_id);
            $this->assertNotNull($t->completed_at);
        }
        $this->assertSame(2, \DB::table('task_status_history')->where('to_status_id', $done->id)->count());
    }

    public function test_reopening_clears_completed_at(): void
    {
        $task = $this->newTask();
        $this->patchJson($this->url("/{$task->id}"), ['status' => 'done'])->assertOk();
        $this->assertNotNull($task->refresh()->completed_at);

        $this->patchJson($this->url("/{$task->id}"), ['status' => 'todo'])->assertOk();

        $task->refresh();
        $this->assertNull($task->completed_at);
        $this->assertSame($this->column('todo')->id, $task->project_status_id);
    }

    public function test_update_validates_input(): void
    {
        $task = $this->newTask();

        $this->patchJson($this->url("/{$task->id}"), ['status' => 'bogus'])->assertStatus(422);
        $this->patchJson($this->url("/{$task->id}"), ['planned_minutes' => -5])->assertStatus(422);
        $this->patchJson($this->url("/{$task->id}"), ['title' => ''])->assertStatus(422);
    }

    public function test_bulk_actions_reject_records_from_another_workspace(): void
    {
        $task = $this->newTask();
        $stranger = User::factory()->create();
        $otherWs = Workspace::factory()->create(['owner_id' => $stranger->id]);
        $foreignLabel = Label::create(['workspace_id' => $otherWs->id, 'created_by' => $stranger->id, 'name' => 'x']);

        $this->postJson($this->url('/bulk'), ['task_ids' => [$task->id], 'action' => 'add_label', 'payload' => ['label_id' => $foreignLabel->id]])
            ->assertStatus(422);
        $this->postJson($this->url('/bulk'), ['task_ids' => [$task->id], 'action' => 'assign', 'payload' => ['user_id' => $stranger->id]])
            ->assertStatus(422);
        $this->assertSame(0, $task->labels()->count());
        $this->assertFalse($task->assignees()->where('users.id', $stranger->id)->exists());
    }

    public function test_burndown_counts_tasks_when_no_story_points(): void
    {
        $sprint = Sprint::create([
            'project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Now',
            'start_date' => now()->subDays(2)->toDateString(), 'end_date' => now()->addDays(4)->toDateString(), 'status' => 'active',
        ]);
        $a = $this->newTask(['sprint_id' => $sprint->id]);
        $this->newTask(['title' => 'b', 'sprint_id' => $sprint->id]);
        $this->newTask(['title' => 'c', 'sprint_id' => $sprint->id]);
        $this->patchJson($this->url("/{$a->id}"), ['status' => 'done'])->assertOk();

        $r = $this->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/sprints/{$sprint->id}/burndown")
            ->assertOk()
            ->assertJsonPath('sprint.unit', 'tasks')
            ->assertJsonPath('sprint.total_points', 3)
            ->assertJsonPath('sprint.done_tasks', 1);

        $daily = $r->json('daily');
        $this->assertCount(3, $daily);
        $this->assertSame(3, $daily[0]['remaining_points']);   // two days ago
        $this->assertSame(2, $daily[2]['remaining_points']);   // today, after completing one

        // Reopening puts the work back.
        $this->patchJson($this->url("/{$a->id}"), ['status' => 'todo'])->assertOk();
        $this->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/sprints/{$sprint->id}/burndown")
            ->assertJsonPath('daily.2.remaining_points', 3);
    }

    public function test_burndown_uses_points_when_estimated(): void
    {
        $sprint = Sprint::create([
            'project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Pts',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDays(4)->toDateString(), 'status' => 'active',
        ]);
        $this->newTask(['sprint_id' => $sprint->id, 'estimate' => 5]);
        $this->newTask(['title' => 'b', 'sprint_id' => $sprint->id, 'estimate' => 3]);

        $this->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/sprints/{$sprint->id}/burndown")
            ->assertOk()->assertJsonPath('sprint.unit', 'points')->assertJsonPath('sprint.total_points', 8);
    }

    public function test_sprint_retrospective_is_saved(): void
    {
        $sprint = Sprint::create([
            'project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'W1',
            'start_date' => '2030-01-01', 'end_date' => '2030-01-07', 'status' => 'active',
        ]);

        $this->patchJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/sprints/{$sprint->id}", [
            'retrospective' => "Went well: lists\nSlipped: sets",
            'status' => 'completed',
        ])->assertOk()->assertJsonPath('retrospective', "Went well: lists\nSlipped: sets");
    }

    public function test_date_only_fields_serialize_without_a_time(): void
    {
        // A UTC-midnight timestamp displays as the previous day west of UTC.
        $task = $this->newTask(['due_date' => '2030-01-05']);

        $this->getJson($this->url("/{$task->id}"))->assertOk()
            ->assertJsonPath('due_date', '2030-01-05')
            ->assertJsonPath('original_due_date', '2030-01-05');
    }

    public function test_sprint_show_includes_summary(): void
    {
        $sprint = Sprint::create([
            'project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'W1',
            'start_date' => '2030-01-01', 'end_date' => '2030-01-07', 'status' => 'active',
        ]);
        $a = $this->newTask(['sprint_id' => $sprint->id, 'estimate' => 3, 'planned_minutes' => 30]);
        $this->newTask(['title' => 'b', 'sprint_id' => $sprint->id, 'estimate' => 2, 'planned_minutes' => 15]);
        $this->patchJson($this->url("/{$a->id}"), ['status' => 'done'])->assertOk();

        $this->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/sprints/{$sprint->id}")
            ->assertOk()
            ->assertJsonPath('tasks_count', 2)
            ->assertJsonPath('open_tasks_count', 1)
            ->assertJsonPath('total_points', 5)
            ->assertJsonPath('completed_points', 3)
            ->assertJsonPath('planned_minutes', 45);
    }

    public function test_completing_a_sprint_moves_open_tasks(): void
    {
        $mk = fn ($name, $status) => Sprint::create([
            'project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => $name, 'status' => $status,
        ]);
        $w1 = $mk('W1', 'active');
        $w2 = $mk('W2', 'planning');
        $done = $this->newTask(['sprint_id' => $w1->id]);
        $open = $this->newTask(['title' => 'open', 'sprint_id' => $w1->id]);
        $this->patchJson($this->url("/{$done->id}"), ['status' => 'done'])->assertOk();
        $base = "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/sprints";

        $this->postJson("{$base}/{$w1->id}/complete", ['move_to' => $w1->id])->assertStatus(422);

        $this->postJson("{$base}/{$w1->id}/complete", ['move_to' => $w2->id, 'retrospective' => 'Slipped: one task'])
            ->assertOk()->assertJsonPath('moved_tasks', 1)->assertJsonPath('sprint.status', 'completed');

        $this->assertSame($w2->id, $open->refresh()->sprint_id);
        $this->assertSame($w1->id, $done->refresh()->sprint_id);       // finished work stays in its sprint
        $this->assertSame('Slipped: one task', $w1->refresh()->retrospective);
    }
}
