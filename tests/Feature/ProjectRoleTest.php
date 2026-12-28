<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Project-level roles (viewer / editor / manager) and cross-workspace isolation for
 * project- and task-scoped routes. Synthetic data only.
 */
class ProjectRoleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Workspace $workspace;

    private Project $project;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->workspace = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $this->owner->id, 'role' => 'owner']);

        $this->project = Project::findOrFail(
            $this->actingAs($this->owner)
                ->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Roles'])
                ->assertCreated()->json('id')
        );
        $this->task = Task::findOrFail(
            $this->postJson($this->p('/tasks'), ['title' => 'Seed'])->assertCreated()->json('id')
        );
    }

    private function p(string $suffix = ''): string
    {
        return "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}{$suffix}";
    }

    private function memberWithProjectRole(?string $projectRole, string $wsRole = 'member'): User
    {
        $u = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $u->id, 'role' => $wsRole]);
        if ($projectRole) {
            ProjectMember::create(['project_id' => $this->project->id, 'user_id' => $u->id, 'role' => $projectRole]);
        }

        return $u;
    }

    public function test_viewer_can_read_but_not_write(): void
    {
        $viewer = $this->memberWithProjectRole('viewer');
        $this->actingAs($viewer);

        $this->getJson($this->p('/tasks'))->assertOk();
        $this->getJson($this->p("/tasks/{$this->task->id}"))->assertOk();
        $this->getJson("/api/tasks/{$this->task->id}/comments")->assertOk();

        $this->postJson($this->p('/tasks'), ['title' => 'Nope'])->assertForbidden();
        $this->patchJson($this->p("/tasks/{$this->task->id}"), ['status' => 'done'])->assertForbidden();
        $this->deleteJson($this->p("/tasks/{$this->task->id}"))->assertForbidden();
        $this->patchJson($this->p('/tasks/reorder'), ['tasks' => [['id' => $this->task->id, 'position' => 1]]])->assertForbidden();
        $this->postJson("/api/tasks/{$this->task->id}/comments", ['body' => 'hi'])->assertForbidden();
        $this->postJson("/api/tasks/{$this->task->id}/time-logs", ['type' => 'manual', 'duration_minutes' => 5, 'started_at' => now()->toIso8601String()])->assertForbidden();
        $this->postJson($this->p('/sprints'), ['name' => 'S'])->assertForbidden();

        $this->assertSame('todo', $this->task->refresh()->status);
    }

    public function test_viewer_may_watch_a_task(): void
    {
        $this->actingAs($this->memberWithProjectRole('viewer'));

        $this->postJson("/api/tasks/{$this->task->id}/watch")->assertSuccessful();
    }

    public function test_editor_can_edit_tasks_but_not_manage_the_project(): void
    {
        $this->actingAs($this->memberWithProjectRole('editor'));

        $this->postJson($this->p('/tasks'), ['title' => 'Editor task'])->assertCreated();
        $this->patchJson($this->p("/tasks/{$this->task->id}"), ['status' => 'done'])->assertOk();

        $this->patchJson($this->p(), ['name' => 'Renamed'])->assertForbidden();
        $this->deleteJson($this->p())->assertForbidden();
        $this->postJson($this->p('/statuses'), ['name' => 'QA', 'color' => '#123456'])->assertForbidden();
        $this->postJson($this->p('/members'), ['user_id' => $this->owner->id, 'role' => 'viewer'])->assertForbidden();
        $this->postJson($this->p('/custom-fields'), ['name' => 'X', 'type' => 'text'])->assertForbidden();

        $this->assertSame('Roles', $this->project->refresh()->name);
    }

    public function test_manager_can_manage_project_members(): void
    {
        $colleague = $this->memberWithProjectRole(null);
        $this->actingAs($this->memberWithProjectRole('manager'));

        $this->postJson($this->p('/members'), ['user_id' => $colleague->id, 'role' => 'viewer'])->assertSuccessful();
        $this->assertDatabaseHas('project_members', ['project_id' => $this->project->id, 'user_id' => $colleague->id, 'role' => 'viewer']);

        // Renaming/deleting the project stays a workspace owner/admin action (unchanged).
        $this->patchJson($this->p(), ['name' => 'Renamed'])->assertForbidden();
    }

    public function test_workspace_member_without_project_row_keeps_workspace_access(): void
    {
        $this->actingAs($this->memberWithProjectRole(null));

        $this->postJson($this->p('/tasks'), ['title' => 'Member task'])->assertCreated();
    }

    public function test_guest_without_project_membership_is_refused(): void
    {
        $this->actingAs($this->memberWithProjectRole(null, 'guest'));

        $this->getJson($this->p('/tasks'))->assertForbidden();
        $this->getJson("/api/tasks/{$this->task->id}/dependencies")->assertForbidden();
    }

    public function test_outsider_cannot_reach_task_scoped_routes(): void
    {
        $stranger = User::factory()->create();
        $this->actingAs($stranger);

        // These controllers had no access check of their own.
        $this->getJson("/api/tasks/{$this->task->id}/dependencies")->assertForbidden();
        $this->postJson("/api/tasks/{$this->task->id}/dependencies", ['depends_on_id' => $this->task->id, 'type' => 'relates_to'])->assertForbidden();
        $this->getJson("/api/tasks/{$this->task->id}/time-logs")->assertForbidden();
        $this->getJson("/api/tasks/{$this->task->id}/comments")->assertForbidden();
    }

    public function test_project_from_another_workspace_is_not_found_through_my_workspace(): void
    {
        $stranger = User::factory()->create();
        $theirWs = Workspace::factory()->create(['owner_id' => $stranger->id]);
        WorkspaceMember::create(['workspace_id' => $theirWs->id, 'user_id' => $stranger->id, 'role' => 'owner']);

        // Stranger names their own workspace but our project.
        $this->actingAs($stranger)
            ->getJson("/api/workspaces/{$theirWs->id}/projects/{$this->project->id}/tasks")
            ->assertNotFound();
    }

    public function test_task_of_another_project_is_not_reachable_through_this_project(): void
    {
        $otherId = $this->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Other'])->json('id');
        $other = Task::findOrFail($this->postJson("/api/workspaces/{$this->workspace->id}/projects/{$otherId}/tasks", ['title' => 'Elsewhere'])->json('id'));

        $this->getJson($this->p("/tasks/{$other->id}"))->assertNotFound();
    }

    public function test_dependency_must_be_in_the_same_workspace(): void
    {
        $stranger = User::factory()->create();
        $theirWs = Workspace::factory()->create(['owner_id' => $stranger->id]);
        WorkspaceMember::create(['workspace_id' => $theirWs->id, 'user_id' => $stranger->id, 'role' => 'owner']);
        $theirProject = $this->actingAs($stranger)->postJson("/api/workspaces/{$theirWs->id}/projects", ['name' => 'Theirs'])->json('id');
        $theirTask = $this->postJson("/api/workspaces/{$theirWs->id}/projects/{$theirProject}/tasks", ['title' => 'Secret'])->json('id');

        $this->actingAs($this->owner)
            ->postJson("/api/tasks/{$this->task->id}/dependencies", ['depends_on_id' => $theirTask, 'type' => 'relates_to'])
            ->assertStatus(422);
    }

    public function test_project_endpoints_expose_my_role_and_accurate_counts(): void
    {
        $done = $this->postJson($this->p('/tasks'), ['title' => 'Done one'])->json('id');
        $this->patchJson($this->p("/tasks/{$done}"), ['status' => 'done'])->assertOk();
        $this->postJson($this->p("/tasks/{$done}/subtasks"), ['title' => 'Checklist item'])->assertSuccessful();

        $row = collect($this->getJson("/api/workspaces/{$this->workspace->id}/projects")->assertOk()->json())
            ->firstWhere('id', $this->project->id);
        $this->assertSame(2, $row['tasks_count']);        // subtask not counted
        $this->assertSame(1, $row['done_tasks_count']);
        $this->assertSame('manager', $row['my_role']);

        $this->actingAs($this->memberWithProjectRole('viewer'));
        $this->getJson($this->p())->assertOk()->assertJsonPath('my_role', 'viewer');
    }

    public function test_task_cannot_depend_on_itself(): void
    {
        $this->postJson("/api/tasks/{$this->task->id}/dependencies", ['depends_on_id' => $this->task->id, 'type' => 'relates_to'])
            ->assertStatus(422);
    }
}
