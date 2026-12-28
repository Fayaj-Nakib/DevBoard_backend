<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_is_rate_limited_per_email_and_ip(): void
    {
        $user = User::factory()->create(['password' => bcrypt('correct-horse')]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertStatus(401);
        }

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'correct-horse'])->assertStatus(429);
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api-token');
        $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$token->plainTextToken}"])->assertOk();

        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)
            ->update(['created_at' => now()->subMinutes(config('sanctum.expiration') + 1)]);
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$token->plainTextToken}"])->assertUnauthorized();
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = User::factory()->create();
        $plain = $user->createToken('api-token')->plainTextToken;

        $this->postJson('/api/auth/logout', [], ['Authorization' => "Bearer {$plain}"])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$plain}"])->assertUnauthorized();
    }

    public function test_guests_only_see_projects_they_belong_to_in_workspace_wide_endpoints(): void
    {
        $owner = User::factory()->create();
        $ws = Workspace::factory()->create(['owner_id' => $owner->id]);
        WorkspaceMember::create(['workspace_id' => $ws->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $guest = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $ws->id, 'user_id' => $guest->id, 'role' => 'guest']);

        $shared = Project::factory()->create(['workspace_id' => $ws->id, 'created_by' => $owner->id]);
        $private = Project::factory()->create(['workspace_id' => $ws->id, 'created_by' => $owner->id]);
        ProjectMember::create(['project_id' => $shared->id, 'user_id' => $guest->id, 'role' => 'viewer']);

        foreach ([$shared, $private] as $p) {
            Task::factory()->create(['project_id' => $p->id, 'created_by' => $owner->id, 'title' => "Task in {$p->id}", 'status' => 'todo', 'position' => 0]);
        }

        $ids = collect($this->actingAs($guest)->getJson("/api/workspaces/{$ws->id}/tasks")->assertOk()->json())->pluck('project_id')->unique()->values()->all();
        $this->assertSame([$shared->id], $ids);

        $this->actingAs($guest)->getJson("/api/workspaces/{$ws->id}/stats")->assertOk()->assertJsonPath('total_tasks', 1);
        $this->actingAs($owner)->getJson("/api/workspaces/{$ws->id}/stats")->assertOk()->assertJsonPath('total_tasks', 2);
    }
}
