<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\GitHubIntegration;
use App\Models\Label;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskTimeLog;
use App\Models\User;
use App\Models\Webhook;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * No API response may carry password hashes, remember or API tokens, two-factor secrets or
 * recovery codes, or integration secrets: neither as a key nor as a value. Every GET route
 * is exercised automatically, so new endpoints are covered without editing this test.
 * Synthetic data only.
 */
class SensitiveDataExposureTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN_KEYS = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'access_token'];

    private User $owner;

    private User $member;

    private Workspace $workspace;

    /** @var array<string, string> route parameter => id */
    private array $ids = [];

    /** @var array<string, string> description => secret value that must never appear */
    private array $secrets = [];

    private string $webhookSigningSecret;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 200)]);

        $this->owner = $this->userWithTwoFactor('owner');
        $this->member = $this->userWithTwoFactor('member');

        $this->workspace = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        foreach (['owner' => $this->owner, 'member' => $this->member] as $role => $user) {
            WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $user->id, 'role' => $role]);
        }

        $project = Project::findOrFail(
            $this->actingAs($this->owner)->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Plan'])->json('id')
        );
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $this->owner->id, 'status' => 'todo']);
        $task->assignees()->attach([$this->owner->id, $this->member->id]);
        $subtask = Task::factory()->create(['project_id' => $project->id, 'created_by' => $this->member->id, 'parent_id' => $task->id]);
        $task->blockedBy()->attach($subtask->id);
        Comment::create(['task_id' => $task->id, 'user_id' => $this->member->id, 'body' => 'Synthetic comment']);
        Comment::create(['task_id' => $task->id, 'user_id' => $this->owner->id, 'body' => 'Synthetic reply']);
        TaskTimeLog::create(['task_id' => $task->id, 'user_id' => $this->member->id, 'started_at' => now()->subHour(), 'ended_at' => now(), 'duration_minutes' => 60]);
        $sprint = Sprint::create(['project_id' => $project->id, 'created_by' => $this->owner->id, 'name' => 'S1', 'start_date' => now()->subWeek(), 'end_date' => now()->addWeek(), 'status' => 'active']);
        $milestone = Milestone::create(['project_id' => $project->id, 'created_by' => $this->owner->id, 'name' => 'M1']);
        Label::create(['workspace_id' => $this->workspace->id, 'created_by' => $this->owner->id, 'name' => 'L', 'color' => '#336699']);
        DB::table('activity_logs')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $this->member->id, 'workspace_id' => $this->workspace->id,
            'subject_type' => 'task', 'subject_id' => $task->id, 'action' => 'updated', 'payload' => json_encode(['field' => 'title']),
            'created_at' => now(),
        ]);

        $webhook = Webhook::create(['workspace_id' => $this->workspace->id, 'name' => 'Hook', 'url' => 'https://example.test/hook', 'secret' => 'synthetic-webhook-secret-123', 'events' => ['task.created'], 'is_active' => true]);
        $github = GitHubIntegration::create(['workspace_id' => $this->workspace->id, 'access_token' => 'ghp_syntheticAccessToken0000', 'github_username' => 'synthetic', 'webhook_secret' => 'synthetic-github-signing-secret']);
        $this->webhookSigningSecret = 'synthetic-github-signing-secret';

        // A tracker with a record edited by the member (history embeds users) and a shared view.
        $base = "/api/workspaces/{$this->workspace->id}/record-types";
        $type = $this->actingAs($this->owner)->postJson($base, ['name' => 'Jobs'])->assertCreated()->json('id');
        $record = $this->actingAs($this->member)->postJson("{$base}/{$type}/records", ['values' => ['name' => 'Synthetic role']])->assertCreated()->json('id');
        $this->actingAs($this->owner)->patchJson("{$base}/{$type}/records/{$record}", ['values' => ['name' => 'Synthetic role 2']])->assertOk();
        $view = $this->actingAs($this->owner)->postJson("{$base}/{$type}/views", ['name' => 'All', 'is_shared' => true])->assertCreated()->json('id');
        // The member links the row to a task (link listings embed the task's assignees).
        $this->actingAs($this->member)->postJson("{$base}/{$type}/records/{$record}/links", ['task_id' => $task->id])->assertCreated();

        $this->ids = [
            'workspace' => $this->workspace->id, 'project' => $project->id, 'task' => $task->id,
            'sprint' => $sprint->id, 'milestone' => $milestone->id, 'webhook' => $webhook->id,
            'recordType' => $type, 'record' => $record, 'savedView' => $view,
        ];

        // Any API token: its plain text and stored hash.
        $plain = $this->member->createToken('synthetic')->plainTextToken;
        $this->secrets += [
            'member API token' => explode('|', $plain, 2)[1],
            'API token hash' => DB::table('personal_access_tokens')->value('token'),
            'webhook secret' => 'synthetic-webhook-secret-123',
            'GitHub access token' => 'ghp_syntheticAccessToken0000',
            'GitHub token ciphertext' => $github->getAttributes()['access_token'],
        ];
    }

    private function userWithTwoFactor(string $label): User
    {
        $user = User::factory()->create(['name' => "Synthetic {$label}"]);
        $totp = 'JBSWY3DPEHPK3PXP'.strtoupper(substr(md5($label), 0, 16));
        $codes = json_encode(["{$label}-code-aaaaa", "{$label}-code-bbbbb"]);
        $user->forceFill([
            'two_factor_secret' => Crypt::encryptString($totp),
            'two_factor_recovery_codes' => Crypt::encryptString($codes),
            'two_factor_confirmed_at' => now(),
        ])->save();
        $raw = $user->fresh()->getAttributes();

        $this->secrets += [
            "{$label} password hash" => $raw['password'],
            "{$label} remember token" => $raw['remember_token'],
            "{$label} 2FA secret (ciphertext)" => $raw['two_factor_secret'],
            "{$label} 2FA secret (plain)" => $totp,
            "{$label} recovery codes (ciphertext)" => $raw['two_factor_recovery_codes'],
        ];

        return $user;
    }

    private function assertNoSecrets(string $body, string $where, array $allowed = []): void
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $keys = [];
            $collect = function ($node) use (&$collect, &$keys) {
                foreach ($node as $k => $v) {
                    $keys[] = (string) $k;
                    if (is_array($v)) {
                        $collect($v);
                    }
                }
            };
            $collect($decoded);
            foreach (self::FORBIDDEN_KEYS as $key) {
                $this->assertNotContains($key, $keys, "{$where} exposes the '{$key}' field");
            }
        }

        // Values are also checked as JSON-escaped text, so a secret nested in a string is caught.
        foreach ($this->secrets as $what => $value) {
            if (in_array($what, $allowed, true) || $value === null || $value === '') {
                continue;
            }
            $this->assertStringNotContainsString($value, $body, "{$where} exposes the {$what}");
            $this->assertStringNotContainsString(trim(json_encode($value), '"'), $body, "{$where} exposes the {$what}");
        }
    }

    /** @return list<string> concrete GET urls under /api whose parameters this fixture can fill */
    private function getUrls(): array
    {
        $urls = [];
        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            if (! str_starts_with($route->uri(), 'api/') || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $uri = $route->uri();
            foreach ($route->parameterNames() as $name) {
                if (! isset($this->ids[$name])) {
                    continue 2;
                }
                $uri = str_replace('{'.$name.'}', $this->ids[$name], $uri);
            }
            $query = str_ends_with($uri, 'api/search') ? '?q=Synthetic&workspace_id='.$this->workspace->id : '';
            $query = str_ends_with($uri, '/record-search') ? '?q=Synthetic' : $query;
            $urls[] = '/'.$uri.$query;
        }

        return $urls;
    }

    public function test_user_serialisation_never_includes_credentials(): void
    {
        foreach ([$this->owner->fresh(), User::query()->first()] as $user) {
            $array = $user->toArray();
            foreach (self::FORBIDDEN_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $array);
            }
            $this->assertNoSecrets($user->toJson(), 'User::toJson');
        }
    }

    public function test_every_get_endpoint_hides_credentials_from_other_members_and_from_the_owner(): void
    {
        $urls = $this->getUrls();
        $this->assertGreaterThan(35, count($urls), 'the route walk should cover the API');
        $this->assertCount(6, array_filter($urls, fn ($u) => str_contains($u, '/record-types')), 'the walk should reach every tracker GET route');

        $visited = 0;
        foreach (['member' => $this->member, 'owner' => $this->owner] as $viewer => $user) {
            $this->app['auth']->forgetGuards();
            foreach ($urls as $url) {
                $response = $this->actingAs($user)->getJson($url);
                $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
                $this->assertLessThan(500, $response->getStatusCode(), "GET {$url} as {$viewer} failed: ".$body);
                $this->assertNoSecrets($body, "GET {$url} as {$viewer}");
                if (! ($viewer === 'owner' && str_ends_with($url, '/github'))) {
                    $this->assertStringNotContainsString($this->webhookSigningSecret, $body, "GET {$url} as {$viewer} exposes the GitHub signing secret");
                }
                $visited++;
            }
        }
        $this->assertSame(2 * count($urls), $visited);
    }

    public function test_auth_responses_hide_credentials(): void
    {
        $plain = User::factory()->create(['email' => 'plain@example.test']);
        $this->secrets['plain password hash'] = $plain->getAttributes()['password'];
        $this->secrets['plain remember token'] = $plain->getAttributes()['remember_token'];

        // setUp signed in through Sanctum; the login endpoint needs the default session guard.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $login = $this->postJson('/api/auth/login', ['email' => 'plain@example.test', 'password' => 'password'])->assertOk();
        $this->assertNoSecrets($login->getContent(), 'login');

        $this->app['auth']->forgetGuards();
        $me = $this->withToken($login->json('token'))->getJson('/api/auth/me')->assertOk();
        $this->assertNoSecrets($me->getContent(), '/auth/me');

        // A user with 2FA gets only the challenge flag, and the challenge reply is clean too.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $challenge = $this->postJson('/api/auth/login', ['email' => $this->member->email, 'password' => 'password'])->assertOk();
        $this->assertSame(['requires_2fa' => true], $challenge->json());
    }

    public function test_github_signing_secret_is_only_shown_to_owners_and_admins(): void
    {
        $url = "/api/workspaces/{$this->workspace->id}/github";

        $asMember = $this->actingAs($this->member)->getJson($url)->assertOk();
        $this->assertTrue($asMember->json('connected'));
        $this->assertArrayNotHasKey('webhook_secret', $asMember->json());
        $this->assertArrayNotHasKey('webhook_url', $asMember->json());

        $this->app['auth']->forgetGuards();
        $asOwner = $this->actingAs($this->owner)->getJson($url)->assertOk();
        $this->assertSame($this->webhookSigningSecret, $asOwner->json('webhook_secret'));
    }

    public function test_an_active_two_factor_secret_cannot_be_replaced_without_disabling_it(): void
    {
        $before = $this->member->fresh()->getAttributes()['two_factor_secret'];

        $this->actingAs($this->member)->postJson('/api/user/two-factor-authentication')->assertStatus(409);

        $after = $this->member->fresh();
        $this->assertSame($before, $after->getAttributes()['two_factor_secret']);
        $this->assertNotNull($after->two_factor_confirmed_at);
    }
}
