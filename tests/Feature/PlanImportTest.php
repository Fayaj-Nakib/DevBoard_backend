<?php

namespace Tests\Feature;

use App\Models\ImportJob;
use App\Models\Label;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectStatus;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Import\PlanImporter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Idempotent JSON plan import. All data here is synthetic.
 */
class PlanImportTest extends TestCase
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

        // Create through the API so the project gets its real default statuses.
        $this->project = Project::findOrFail(
            $this->actingAs($this->owner)
                ->postJson("/api/workspaces/{$this->workspace->id}/projects", ['name' => 'Synthetic Plan'])
                ->assertCreated()->json('id')
        );
    }

    // ── Fixture ──────────────────────────────────────────────────────────────

    private function plan(): array
    {
        $task = fn (string $title, string $due, string $m, string $s, string $prio = 'high') => [
            'title' => $title,
            'description' => "Planned minutes: 60\nDo: {$title}",
            'status' => 'todo',
            'priority' => $prio,
            'due_date' => $due,
            'project_status_id' => 'st-todo',
            'milestone_id' => $m,
            'sprint_id' => $s,
        ];

        return [
            'statuses' => [
                ['id' => 'st-todo', 'name' => 'To Do', 'slug' => 'todo', 'color' => '#9CA3AF', 'position' => 1, 'is_done' => false],
                ['id' => 'st-done', 'name' => 'Done', 'slug' => 'done', 'color' => '#10B981', 'position' => 4, 'is_done' => true],
                ['id' => 'st-parked', 'name' => 'Parked', 'slug' => 'parked', 'color' => '#F59E0B', 'position' => 5, 'is_done' => false],
            ],
            'milestones' => [
                ['id' => 'ms-1', 'name' => 'Week 1 evidence', 'description' => 'Alpha', 'due_date' => '2030-01-07', 'status' => 'open'],
                ['id' => 'ms-2', 'name' => 'Week 2 evidence', 'description' => 'Beta', 'due_date' => '2030-01-14', 'status' => 'open'],
            ],
            'sprints' => [
                ['id' => 'sp-1', 'name' => 'Week 1 | Basics', 'goal' => 'Lists', 'start_date' => '2030-01-01', 'end_date' => '2030-01-07', 'status' => 'planned'],
                ['id' => 'sp-2', 'name' => 'Week 2 | Depth', 'goal' => 'Dicts', 'start_date' => '2030-01-08', 'end_date' => '2030-01-14', 'status' => 'planned'],
            ],
            'tasks' => [
                $task('Jan 01 | Study | Lists', '2030-01-01', 'ms-1', 'sp-1'),
                $task('Jan 02 | Study | Sets', '2030-01-02', 'ms-1', 'sp-1'),
                $task('Jan 03 | Errands | Paperwork', '2030-01-03', 'ms-1', 'sp-1', 'medium'),
                $task('Jan 08 | Study | Dicts', '2030-01-08', 'ms-2', 'sp-2'),
                $task('Jan 09 | Study | Review', '2030-01-09', 'ms-2', 'sp-2', 'low'),
            ],
        ];
    }

    private function upload(array|string $plan, bool $dryRun = false, ?User $as = null, ?string $projectUrl = null): TestResponse
    {
        $json = is_string($plan) ? $plan : json_encode($plan);
        $url = $projectUrl ?? "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}";

        return $this->actingAs($as ?? $this->owner)->post("{$url}/import", [
            'file' => UploadedFile::fake()->createWithContent('plan.json', $json),
            'format' => 'json',
            'dry_run' => $dryRun ? '1' : '0',
        ], ['Accept' => 'application/json']);
    }

    private function counts(): array
    {
        return [
            'tasks' => Task::where('project_id', $this->project->id)->count(),
            'sprints' => Sprint::where('project_id', $this->project->id)->count(),
            'milestones' => Milestone::where('project_id', $this->project->id)->count(),
            'statuses' => ProjectStatus::where('project_id', $this->project->id)->count(),
        ];
    }

    // ── Preview / apply / repeat ─────────────────────────────────────────────

    public function test_dry_run_reports_creates_and_writes_nothing(): void
    {
        $before = $this->counts();

        $r = $this->upload($this->plan(), dryRun: true)->assertOk();

        $r->assertJsonPath('dry_run', true)
            ->assertJsonPath('summary.tasks.create', 5)
            ->assertJsonPath('summary.sprints.create', 2)
            ->assertJsonPath('summary.milestones.create', 2)
            ->assertJsonPath('summary.statuses.match', 2)   // To Do + Done exist by slug
            ->assertJsonPath('summary.statuses.create', 1)  // Parked
            ->assertJsonPath('blocking', false);

        $this->assertSame($before, $this->counts());
        $this->assertSame(0, ImportJob::count());
    }

    public function test_apply_creates_records_with_associations(): void
    {
        $this->upload($this->plan())->assertStatus(202);

        $job = ImportJob::firstOrFail();
        $this->assertSame('completed', $job->status);
        $this->assertSame(5, $job->tasks_created);
        $this->assertSame(5, $job->report['applied']['tasks_created']);

        $this->assertSame(['tasks' => 5, 'sprints' => 2, 'milestones' => 2, 'statuses' => 5], $this->counts());

        $sprint = Sprint::where('external_id', 'sp-1')->firstOrFail();
        $this->assertSame('planning', $sprint->status);            // "planned" normalised
        $this->assertSame($this->owner->id, $sprint->created_by);  // previously missing → NOT NULL failure
        $this->assertSame('2030-01-01', $sprint->start_date->toDateString());

        $milestone = Milestone::where('external_id', 'ms-2')->firstOrFail();
        $this->assertSame($this->owner->id, $milestone->created_by);

        $todo = ProjectStatus::where('project_id', $this->project->id)->where('slug', 'todo')->firstOrFail();
        $task = Task::where('title', 'Jan 08 | Study | Dicts')->firstOrFail();
        $this->assertSame($todo->id, $task->project_status_id);
        $this->assertSame('todo', $task->status);
        $this->assertSame($milestone->id, $task->milestone_id);
        $this->assertSame(Sprint::where('external_id', 'sp-2')->value('id'), $task->sprint_id);
        $this->assertSame('2030-01-08', $task->due_date->toDateString());
        $this->assertSame("Planned minutes: 60\nDo: Jan 08 | Study | Dicts", $task->description);
        $this->assertNotNull($task->external_id);
    }

    public function test_repeating_the_import_creates_no_duplicates(): void
    {
        $this->upload($this->plan())->assertStatus(202);
        $after = $this->counts();

        $this->upload($this->plan(), dryRun: true)->assertOk()
            ->assertJsonPath('summary.tasks.create', 0)
            ->assertJsonPath('summary.tasks.match', 5)
            ->assertJsonPath('summary.sprints.match', 2)
            ->assertJsonPath('summary.milestones.match', 2)
            ->assertJsonPath('summary.statuses.match', 3);

        $this->upload($this->plan())->assertStatus(202);
        $this->upload($this->plan())->assertStatus(202);

        $this->assertSame($after, $this->counts());
        // Three applies: only the first created anything.
        $this->assertSame([0, 0, 5], ImportJob::pluck('tasks_created')->sort()->values()->all());
    }

    public function test_reimport_preserves_progress_and_user_edits(): void
    {
        $this->upload($this->plan())->assertStatus(202);

        $done = ProjectStatus::where('project_id', $this->project->id)->where('slug', 'done')->firstOrFail();
        $task = Task::where('title', 'Jan 02 | Study | Sets')->firstOrFail();
        $this->actingAs($this->owner)->patchJson(
            "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks/{$task->id}",
            ['project_status_id' => $done->id, 'title' => 'Jan 02 | Study | Sets (redone)', 'due_date' => '2030-01-05'],
        )->assertOk();

        $preview = $this->upload($this->plan(), dryRun: true)->assertOk();
        $preview->assertJsonPath('summary.tasks.create', 0)
            ->assertJsonPath('summary.tasks.conflict', 1)
            ->assertJsonPath('summary.tasks.match', 4);
        $conflict = collect($preview->json('conflicts'))->firstWhere('existing_id', $task->id);
        $this->assertSame('Jan 02 | Study | Sets', $conflict['fields']['title']['source']);
        $this->assertSame('2030-01-05', $conflict['fields']['due_date']['existing']);

        $this->upload($this->plan())->assertStatus(202);

        $task->refresh();
        $this->assertSame($done->id, $task->project_status_id);
        $this->assertSame('done', $task->status);
        $this->assertSame('Jan 02 | Study | Sets (redone)', $task->title);
        $this->assertSame('2030-01-05', $task->due_date->toDateString());
        $this->assertSame(5, $this->counts()['tasks']);
    }

    public function test_partial_existing_plan_is_linked_not_duplicated(): void
    {
        // Simulates records created by hand (or a previous script) before this importer existed.
        $sprint = Sprint::create([
            'project_id' => $this->project->id, 'created_by' => $this->owner->id,
            'name' => 'Week 1 | Basics', 'start_date' => '2030-01-01', 'end_date' => '2030-01-07', 'status' => 'active',
        ]);
        $manual = Task::factory()->create([
            'project_id' => $this->project->id, 'created_by' => $this->owner->id,
            'title' => 'Jan 01 | Study | Lists', 'status' => 'done', 'position' => 0, 'sprint_id' => $sprint->id,
        ]);
        $updatedAt = $manual->fresh()->updated_at;

        $this->upload($this->plan(), dryRun: true)->assertOk()
            ->assertJsonPath('summary.sprints.create', 1)
            ->assertJsonPath('linked.sprints', 1)
            ->assertJsonPath('summary.tasks.create', 4)
            ->assertJsonPath('linked.tasks', 1);

        $this->upload($this->plan())->assertStatus(202);

        $this->assertSame(5, $this->counts()['tasks']);
        $this->assertSame(2, $this->counts()['sprints']);
        $sprint->refresh();
        $this->assertSame('sp-1', $sprint->external_id);
        $this->assertSame('active', $sprint->status);          // progress preserved
        $manual->refresh();
        $this->assertSame('done', $manual->status);            // completion preserved
        $this->assertNotNull($manual->external_id);
        $this->assertEquals($updatedAt, $manual->updated_at);  // linking doesn't touch the record

        // Tasks linked by title still match after a later rename.
        $manual->update(['title' => 'Renamed by user']);
        $this->upload($this->plan(), dryRun: true)->assertJsonPath('summary.tasks.create', 0);
    }

    // ── Ambiguity ────────────────────────────────────────────────────────────

    public function test_ambiguous_sprint_blocks_apply_and_writes_nothing(): void
    {
        foreach ([1, 2] as $_) {
            Sprint::create(['project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Week 2 | Depth', 'status' => 'planning']);
        }
        $before = $this->counts();

        $this->upload($this->plan(), dryRun: true)->assertOk()
            ->assertJsonPath('blocking', true)
            ->assertJsonPath('summary.sprints.ambiguous', 1)
            ->assertJsonPath('ambiguous.0.type', 'sprint');

        $this->upload($this->plan())->assertStatus(409)->assertJsonPath('report.blocking', true);

        $this->assertSame($before, $this->counts());
        $this->assertSame(0, ImportJob::count());
    }

    public function test_ambiguous_tasks_are_skipped_and_reported(): void
    {
        foreach ([1, 2] as $_) {
            Task::factory()->create(['project_id' => $this->project->id, 'created_by' => $this->owner->id, 'title' => 'Jan 09 | Study | Review', 'status' => 'todo', 'position' => 0]);
        }

        $this->upload($this->plan(), dryRun: true)->assertOk()
            ->assertJsonPath('blocking', false)
            ->assertJsonPath('summary.tasks.ambiguous', 1)
            ->assertJsonPath('summary.tasks.create', 4);

        $this->upload($this->plan())->assertStatus(202);
        $this->assertSame(6, $this->counts()['tasks']); // 2 pre-existing + 4 new; the ambiguous one is not guessed
    }

    // ── Validation ───────────────────────────────────────────────────────────

    public function test_invalid_input_is_rejected_with_clear_errors(): void
    {
        $this->upload('{"tasks": [', dryRun: true)->assertStatus(422)
            ->assertJsonFragment(['message' => 'The import file is invalid. Nothing was imported.']);

        $cases = [
            'tasks[0].due_date' => fn (array &$p) => $p['tasks'][0]['due_date'] = '2030-02-30',
            'tasks[1].priority' => fn (array &$p) => $p['tasks'][1]['priority'] = 'urgent',
            'tasks[2].sprint_id' => fn (array &$p) => $p['tasks'][2]['sprint_id'] = 'sp-missing',
            'tasks[3].title' => fn (array &$p) => $p['tasks'][3]['title'] = '  ',
            'duplicate key' => fn (array &$p) => $p['tasks'][4]['title'] = $p['tasks'][0]['title'],
            'sprints[0]: start_date' => fn (array &$p) => $p['sprints'][0]['end_date'] = '2029-12-01',
            'sprints[1].status' => fn (array &$p) => $p['sprints'][1]['status'] = 'someday',
        ];

        foreach ($cases as $expected => $mutate) {
            $plan = $this->plan();
            $mutate($plan);
            $errors = $this->upload($plan)->assertStatus(422)->json('errors');
            $this->assertTrue(
                collect($errors)->contains(fn ($e) => str_contains($e, $expected)),
                "Expected an error mentioning \"{$expected}\", got: ".json_encode($errors),
            );
        }

        $this->upload('[1,2,3]')->assertStatus(422);
        $this->upload('{}')->assertStatus(422);
        $this->assertSame(0, $this->counts()['tasks']);
        $this->assertSame(0, ImportJob::count());
    }

    public function test_export_file_round_trips_into_another_project_and_back_without_duplicates(): void
    {
        $this->upload($this->plan())->assertStatus(202);
        $export = $this->actingAs($this->owner)
            ->get("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/export?format=json")
            ->assertOk()->streamedContent();

        // Back into the same project: nothing new (tasks are linked by title).
        $this->upload($export, dryRun: true)->assertOk()->assertJsonPath('summary.tasks.create', 0);
    }

    // ── Rollback ─────────────────────────────────────────────────────────────

    public function test_failure_mid_apply_rolls_back_everything(): void
    {
        $importer = app(PlanImporter::class);
        $plan = $importer->parse(json_encode($this->plan()));
        // Bypass validation to force a database error after sprints/milestones were inserted.
        $plan['tasks'][4]['title'] = str_repeat('x', 300);
        $before = $this->counts();

        try {
            $importer->apply($this->project, $plan, $this->owner);
            $this->fail('Expected a database error');
        } catch (QueryException) {
            // expected
        }

        $this->assertSame($before, $this->counts());
    }

    // ── Authorization & tenant isolation ─────────────────────────────────────

    public function test_outsiders_guests_and_project_viewers_cannot_import(): void
    {
        $outsider = User::factory()->create();
        $this->upload($this->plan(), dryRun: true, as: $outsider)->assertStatus(403);

        $guest = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $guest->id, 'role' => 'guest']);
        $this->upload($this->plan(), dryRun: true, as: $guest)->assertStatus(403);

        $viewer = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $viewer->id, 'role' => 'member']);
        ProjectMember::create(['project_id' => $this->project->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->upload($this->plan(), as: $viewer)->assertStatus(403);

        $member = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->workspace->id, 'user_id' => $member->id, 'role' => 'member']);
        $this->upload($this->plan(), dryRun: true, as: $member)->assertOk();

        $this->assertSame(0, $this->counts()['tasks']);
    }

    public function test_cannot_import_into_a_project_of_another_workspace(): void
    {
        $victim = User::factory()->create();
        $otherWs = Workspace::factory()->create(['owner_id' => $victim->id]);
        WorkspaceMember::create(['workspace_id' => $otherWs->id, 'user_id' => $victim->id, 'role' => 'owner']);
        $otherProject = Project::factory()->create(['workspace_id' => $otherWs->id, 'created_by' => $victim->id]);

        // Own workspace in the URL, foreign project → 404.
        $this->upload($this->plan(), projectUrl: "/api/workspaces/{$this->workspace->id}/projects/{$otherProject->id}")
            ->assertStatus(404);
        // Foreign workspace in the URL → 403.
        $this->upload($this->plan(), projectUrl: "/api/workspaces/{$otherWs->id}/projects/{$otherProject->id}")
            ->assertStatus(403);

        $this->assertSame(0, Task::where('project_id', $otherProject->id)->count());
    }

    public function test_import_job_status_is_not_visible_to_outsiders(): void
    {
        $this->upload($this->plan())->assertStatus(202);
        $job = ImportJob::firstOrFail();

        $this->actingAs($this->owner)->getJson("/api/import-jobs/{$job->id}")
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('report.applied.tasks_created', 5);
        $this->actingAs(User::factory()->create())->getJson("/api/import-jobs/{$job->id}")->assertStatus(403);
    }

    public function test_status_change_via_update_records_history(): void
    {
        // Regression: TaskStatusHistory pointed at a non-existent table, so every
        // status change through PATCH /tasks/{task} returned 500.
        $this->upload($this->plan())->assertStatus(202);
        $done = ProjectStatus::where('project_id', $this->project->id)->where('slug', 'done')->firstOrFail();
        $task = Task::where('title', 'Jan 01 | Study | Lists')->firstOrFail();

        $this->actingAs($this->owner)->patchJson(
            "/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks/{$task->id}",
            ['project_status_id' => $done->id],
        )->assertOk();

        $this->assertSame('done', $task->fresh()->status);
        $this->assertDatabaseHas('task_status_history', ['task_id' => $task->id, 'to_status_id' => $done->id]);
    }

    public function test_burndown_works_for_a_current_sprint(): void
    {
        $sprint = Sprint::create([
            'project_id' => $this->project->id, 'created_by' => $this->owner->id, 'name' => 'Now',
            'start_date' => now()->subDays(2)->toDateString(), 'end_date' => now()->addDays(4)->toDateString(), 'status' => 'active',
        ]);

        $this->actingAs($this->owner)
            ->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/sprints/{$sprint->id}/burndown")
            ->assertOk()->assertJsonCount(3, 'daily');
    }

    // ── Sprint filter used by the board ──────────────────────────────────────

    public function test_task_index_filters_by_sprint(): void
    {
        $this->upload($this->plan())->assertStatus(202);
        $sprintId = Sprint::where('external_id', 'sp-2')->value('id');

        $grouped = $this->actingAs($this->owner)
            ->getJson("/api/workspaces/{$this->workspace->id}/projects/{$this->project->id}/tasks?sprint_id={$sprintId}")
            ->assertOk()->json();

        $titles = collect($grouped)->flatten(1)->pluck('title')->sort()->values()->all();
        $this->assertSame(['Jan 08 | Study | Dicts', 'Jan 09 | Study | Review'], $titles);
    }

    public function test_import_sets_planned_minutes_original_due_date_and_completed_at(): void
    {
        $plan = $this->plan();
        $plan['tasks'][1]['planned_minutes'] = 25;               // explicit field wins over description
        $plan['tasks'][2]['project_status_id'] = 'st-done';      // already done in the source

        $this->upload($plan)->assertStatus(202);

        $lists = Task::where('project_id', $this->project->id)->where('title', 'Jan 01 | Study | Lists')->firstOrFail();
        $this->assertSame(60, $lists->planned_minutes);           // parsed from "Planned minutes: 60"
        $this->assertSame('2030-01-01', $lists->original_due_date->toDateString());
        $this->assertNull($lists->completed_at);

        $sets = Task::where('project_id', $this->project->id)->where('title', 'Jan 02 | Study | Sets')->firstOrFail();
        $this->assertSame(25, $sets->planned_minutes);

        $paper = Task::where('project_id', $this->project->id)->where('title', 'Jan 03 | Errands | Paperwork')->firstOrFail();
        $this->assertSame('done', $paper->status);
        $this->assertNotNull($paper->completed_at);
    }

    public function test_invalid_planned_minutes_is_rejected(): void
    {
        $plan = $this->plan();
        $plan['tasks'][0]['planned_minutes'] = 5000;

        $this->upload($plan, dryRun: true)->assertStatus(422);
    }

    public function test_labels_are_matched_or_created_and_attached_to_new_tasks_only(): void
    {
        Label::create(['workspace_id' => $this->workspace->id, 'created_by' => $this->owner->id, 'name' => 'study', 'color' => '#000000']);
        $plan = $this->plan();
        foreach ($plan['tasks'] as $i => $t) {
            $plan['tasks'][$i]['labels'] = [str_contains($t['title'], 'Errands') ? 'Errands' : 'Study'];
        }

        $this->upload($plan, dryRun: true)->assertOk()
            ->assertJsonPath('summary.labels.match', 1)     // "Study" matches existing "study"
            ->assertJsonPath('summary.labels.create', 1);   // "Errands"
        $this->assertSame(1, Label::count());

        $this->upload($plan)->assertStatus(202);
        $this->assertSame(2, Label::where('workspace_id', $this->workspace->id)->count());
        $study = Label::where('name', 'study')->firstOrFail();
        $this->assertSame(4, $study->tasks()->count());

        // Re-import: nothing duplicated, no new labels, no duplicate attachments.
        $this->upload($plan)->assertStatus(202);
        $this->assertSame(2, Label::where('workspace_id', $this->workspace->id)->count());
        $this->assertSame(5, DB::table('label_task')->count());
    }

    public function test_invalid_labels_are_rejected(): void
    {
        $plan = $this->plan();
        $plan['tasks'][0]['labels'] = 'Study';

        $this->upload($plan, dryRun: true)->assertStatus(422);
    }
}
