<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Record;
use App\Models\RecordLink;
use App\Models\RecordType;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTrackers;
use Tests\TestCase;

/** M5 links: rows to tasks and rows; deleting either side removes only the link. */
class RecordLinkTest extends TestCase
{
    use BuildsTrackers, RefreshDatabase;

    private Workspace $ws;

    private array $u;

    private RecordType $type;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ws, $this->u] = $this->workspaceWith(['owner', 'member', 'guest']);
        $this->type = $this->jobTracker($this->ws, $this->u['owner']);
        $this->project = Project::createFor($this->ws, $this->u['owner'], 'Job search');
    }

    private function task(?Project $project = null, string $title = 'Synthetic follow-up'): Task
    {
        $project ??= $this->project;

        return Task::factory()->create(['project_id' => $project->id, 'created_by' => $project->workspace->owner_id, 'title' => $title, 'due_date' => '2027-02-01']);
    }

    private function links(array $record): string
    {
        return $this->base($this->ws, $this->type, "/records/{$record['id']}/links");
    }

    public function test_a_row_links_to_tasks_and_rows_once_and_lists_them_both_ways(): void
    {
        $acme = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme']);
        $globex = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Globex']);
        $task = $this->task();
        $task->assignees()->attach($this->u['member']->id);
        $this->actingAs($this->u['member']);

        $link = $this->postJson($this->links($acme), ['task_id' => $task->id, 'relation' => 'follow_up'])->assertCreated();
        $this->postJson($this->links($acme), ['task_id' => $task->id])->assertOk()->assertJsonPath('id', $link->json('id'));
        $pair = $this->postJson($this->links($acme), ['target_record_id' => $globex['id']])->assertCreated();
        // The same pair from the other side is the same link.
        $this->postJson($this->links($globex), ['target_record_id' => $acme['id']])->assertOk()->assertJsonPath('id', $pair->json('id'));
        $this->assertSame(2, RecordLink::count());

        $list = $this->getJson($this->links($acme))->assertOk();
        $list->assertJsonPath('tasks.0.relation', 'follow_up')
            ->assertJsonPath('tasks.0.private', false)
            ->assertJsonPath('tasks.0.task.title', 'Synthetic follow-up')
            ->assertJsonPath('tasks.0.task.due_date', '2027-02-01')
            ->assertJsonPath('tasks.0.task.project_name', 'Job search')
            ->assertJsonPath('tasks.0.task.assignees.0.name', 'Synthetic member')
            ->assertJsonPath('records.0.direction', 'outgoing')
            ->assertJsonPath('records.0.record.title', 'Globex');
        $this->getJson($this->links($globex))->assertOk()
            ->assertJsonCount(0, 'tasks')
            ->assertJsonPath('records.0.direction', 'incoming')
            ->assertJsonPath('records.0.record.title', 'Acme');

        // The task modal sees the row.
        $this->getJson("/api/tasks/{$task->id}/record-links")->assertOk()
            ->assertJsonPath('records.0.record.title', 'Acme')
            ->assertJsonPath('records.0.record.record_type.name', 'Job Applications')
            ->assertJsonPath('private_count', 0);

        // Unlinking from either side; a link that is not this row's is not found.
        $this->deleteJson($this->links($acme).'/'.$link->json('id'))->assertNoContent();
        $this->deleteJson($this->links($acme).'/'.$link->json('id'))->assertNotFound();
        $other = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Initech']);
        $this->deleteJson($this->links($other).'/'.$pair->json('id'))->assertNotFound();
        $this->deleteJson($this->links($globex).'/'.$pair->json('id'))->assertNoContent();
        $this->assertSame(0, RecordLink::count());
        $this->assertNotNull($task->fresh());
        $this->assertSame(3, Record::count());
    }

    public function test_bad_link_requests_are_refused(): void
    {
        $acme = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme']);
        [$theirs, $them] = $this->workspaceWith(['owner']);
        $this->app['auth']->forgetGuards();
        $theirType = $this->jobTracker($theirs, $them['owner']);
        $theirRow = $this->addRecord($theirs, $theirType, $them['owner'], ['company' => 'Secret']);
        $theirTask = $this->task(Project::createFor($theirs, $them['owner'], 'Theirs'), 'Secret task');
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->u['owner']);

        // Another workspace's task or row: 403, and nothing about it comes back.
        $res = $this->postJson($this->links($acme), ['task_id' => $theirTask->id])->assertForbidden();
        $this->assertStringNotContainsString('Secret', (string) $res->getContent());
        $res = $this->postJson($this->links($acme), ['target_record_id' => $theirRow['id']])->assertForbidden();
        $this->assertStringNotContainsString('Secret', (string) $res->getContent());
        // Unknown ids are refused the same way, so ids cannot be probed.
        $this->postJson($this->links($acme), ['task_id' => (string) Str::uuid()])->assertForbidden();

        $this->postJson($this->links($acme), ['target_record_id' => $acme['id']])->assertUnprocessable();
        $this->postJson($this->links($acme), [])->assertUnprocessable();
        $this->postJson($this->links($acme), ['task_id' => 'nope'])->assertUnprocessable();
        $this->postJson($this->links($acme), ['task_id' => $this->task()->id, 'target_record_id' => $acme['id']])->assertUnprocessable();
        $this->postJson($this->links($acme), ['task_id' => $this->task()->id, 'relation' => 'Bad Relation'])->assertUnprocessable();

        // The database itself refuses a link across workspaces.
        $this->assertDatabaseRefuses(fn () => DB::table('record_links')->insert([
            'id' => (string) Str::uuid(), 'workspace_id' => $this->ws->id, 'record_id' => $acme['id'],
            'target_record_id' => $theirRow['id'], 'relation' => 'related', 'created_by' => $this->u['owner']->id, 'created_at' => now(),
        ]), '23503');
        // …and a link with two targets or none.
        $this->assertDatabaseRefuses(fn () => DB::table('record_links')->insert([
            'id' => (string) Str::uuid(), 'workspace_id' => $this->ws->id, 'record_id' => $acme['id'],
            'relation' => 'related', 'created_by' => $this->u['owner']->id, 'created_at' => now(),
        ]), '23514');
        $this->assertSame(0, RecordLink::count());
    }

    public function test_a_row_has_at_most_a_hundred_links(): void
    {
        $acme = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme']);
        $rows = [];
        foreach (Task::factory()->count(RecordLink::MAX_PER_RECORD)->create(['project_id' => $this->project->id, 'created_by' => $this->u['owner']->id]) as $t) {
            $rows[] = ['id' => (string) Str::uuid(), 'workspace_id' => $this->ws->id, 'record_id' => $acme['id'], 'task_id' => $t->id,
                'relation' => 'related', 'created_by' => $this->u['owner']->id, 'created_at' => now()];
        }
        DB::table('record_links')->insert($rows);
        $this->postJson($this->links($acme), ['task_id' => $this->task()->id])->assertUnprocessable();
    }

    public function test_deleting_a_task_row_or_tracker_removes_only_links(): void
    {
        $acme = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme']);
        $globex = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Globex']);
        $other = $this->jobTracker($this->ws, $this->u['owner']);
        $elsewhere = $this->addRecord($this->ws, $other, $this->u['owner'], ['company' => 'Elsewhere']);
        [$t1, $t2] = [$this->task(title: 'One'), $this->task(title: 'Two')];
        $this->actingAs($this->u['owner']);
        $this->postJson($this->links($acme), ['task_id' => $t1->id])->assertCreated();
        $this->postJson($this->links($acme), ['task_id' => $t2->id])->assertCreated();
        $this->postJson($this->links($acme), ['target_record_id' => $globex['id']])->assertCreated();
        $this->postJson($this->links($acme), ['target_record_id' => $elsewhere['id']])->assertCreated();
        $this->postJson($this->base($this->ws, $other, "/records/{$elsewhere['id']}/links"), ['task_id' => $t2->id])->assertCreated();

        // Deleting a task through the API.
        $this->deleteJson("/api/workspaces/{$this->ws->id}/projects/{$this->project->id}/tasks/{$t1->id}")->assertSuccessful();
        $this->assertSame(4, RecordLink::count());
        $this->assertSame(3, Record::count());

        // Deleting a row (rows are archived in the app; a hard delete only happens with its tracker).
        DB::table('records')->where('id', $globex['id'])->delete();
        $this->assertSame(3, RecordLink::count());
        $this->assertNotNull(Record::find($acme['id']));

        // Deleting a tracker takes its rows' links with them; tasks and other rows stay.
        $this->postJson($this->base($this->ws, $other, '/archive'))->assertOk();
        $this->deleteJson($this->base($this->ws, $other), ['confirm_name' => 'Job Applications'])->assertNoContent();
        $this->assertSame(1, RecordLink::count());
        $this->assertSame($t2->id, RecordLink::sole()->task_id);
        $this->assertNotNull($t2->fresh());
        $this->assertSame(1, Record::count());
        $this->getJson($this->links($acme))->assertOk()->assertJsonCount(1, 'tasks')->assertJsonCount(0, 'records');
    }

    public function test_guests_cannot_use_links_and_see_only_a_count_in_the_task_modal(): void
    {
        $acme = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme']);
        $task = $this->task();
        $this->actingAs($this->u['owner'])->postJson($this->links($acme), ['task_id' => $task->id])->assertCreated();
        ProjectMember::create(['project_id' => $this->project->id, 'user_id' => $this->u['guest']->id, 'role' => 'viewer']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->u['guest']);
        $this->getJson($this->links($acme))->assertForbidden();
        $this->postJson($this->links($acme), ['task_id' => $task->id])->assertForbidden();
        $this->getJson("/api/workspaces/{$this->ws->id}/record-search?q=Acme")->assertForbidden();
        $res = $this->getJson("/api/tasks/{$task->id}/record-links")->assertOk()
            ->assertJsonPath('records', [])->assertJsonPath('private_count', 1);
        $this->assertStringNotContainsString('Acme', (string) $res->getContent());

        // An outsider gets nothing at all.
        $this->actingAs(User::factory()->create());
        $this->getJson("/api/tasks/{$task->id}/record-links")->assertForbidden();
    }

    public function test_a_task_this_person_cannot_open_is_shown_as_private(): void
    {
        // Within a workspace every member sees every project today, so this is the rule for a
        // task whose project is no longer in the row's workspace (moved, or a stale link).
        $acme = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme']);
        $task = $this->task(title: 'Hidden title');
        $this->actingAs($this->u['member'])->postJson($this->links($acme), ['task_id' => $task->id])->assertCreated();
        [$theirs, $them] = $this->workspaceWith(['owner']);
        $task->update(['project_id' => Project::createFor($theirs, $them['owner'], 'Elsewhere')->id]);

        $this->app['auth']->forgetGuards();
        $res = $this->actingAs($this->u['member'])->getJson($this->links($acme))->assertOk()
            ->assertJsonPath('tasks.0.private', true)->assertJsonMissingPath('tasks.0.task');
        $this->assertStringNotContainsString('Hidden title', (string) $res->getContent());
    }

    public function test_row_search_finds_live_rows_of_this_workspace_only(): void
    {
        $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme 100%']);
        $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme 1000']);
        $gone = $this->addRecord($this->ws, $this->type, $this->u['owner'], ['company' => 'Acme archived']);
        Record::whereKey($gone['id'])->update(['archived_at' => now()]);
        [$theirs, $them] = $this->workspaceWith(['owner']);
        $this->app['auth']->forgetGuards();
        $this->addRecord($theirs, $this->jobTracker($theirs, $them['owner']), $them['owner'], ['company' => 'Acme secret']);
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->u['member']);
        $url = "/api/workspaces/{$this->ws->id}/record-search";
        $this->assertSame(['Acme 100%', 'Acme 1000'], array_column($this->getJson($url.'?q=acme')->assertOk()->json(), 'title'));
        // Wildcards are literal.
        $this->assertSame(['Acme 100%'], array_column($this->getJson($url.'?q='.urlencode('0%'))->assertOk()->json(), 'title'));
        $this->assertSame([], $this->getJson($url.'?q='.urlencode('_'))->assertOk()->json());
        $this->getJson($url)->assertUnprocessable();
        $this->getJson($url.'?q='.str_repeat('a', 201))->assertUnprocessable();
    }

    private function assertDatabaseRefuses(callable $write, string $sqlState): void
    {
        DB::beginTransaction();
        try {
            $write();
            $this->fail('the database accepted an invalid write');
        } catch (QueryException $e) {
            $this->assertSame($sqlState, $e->getCode(), $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }
}
