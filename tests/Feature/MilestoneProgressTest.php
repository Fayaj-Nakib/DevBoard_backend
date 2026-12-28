<?php

namespace Tests\Feature;

use App\Models\Milestone;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The milestone list carries progress, so project settings can show it. */
class MilestoneProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_milestone_list_includes_progress(): void
    {
        $me = User::factory()->create();
        $ws = Workspace::factory()->create(['owner_id' => $me->id]);
        WorkspaceMember::create(['workspace_id' => $ws->id, 'user_id' => $me->id, 'role' => 'owner']);
        $project = Project::findOrFail(
            $this->actingAs($me)->postJson("/api/workspaces/{$ws->id}/projects", ['name' => 'Plan'])->json('id')
        );
        $base = "/api/workspaces/{$ws->id}/projects/{$project->id}";
        $half = $this->postJson("$base/milestones", ['name' => 'Half'])->assertCreated()->json('id');
        $this->postJson("$base/milestones", ['name' => 'Empty'])->assertCreated();

        foreach ([true, false, true, false] as $done) {
            $id = $this->postJson("$base/tasks", ['title' => 'T', 'milestone_id' => $half])->assertCreated()->json('id');
            if ($done) {
                $this->patchJson("$base/tasks/$id", ['status' => 'done'])->assertOk();
            }
        }

        $list = collect($this->getJson("$base/milestones")->assertOk()->json())->keyBy('name');
        $this->assertSame(50, $list['Half']['progress']);
        $this->assertSame(4, $list['Half']['tasks_count']);
        $this->assertSame(0, $list['Empty']['progress']);
        $this->assertSame(Milestone::findOrFail($half)->progress, $list['Half']['progress']);
    }
}
