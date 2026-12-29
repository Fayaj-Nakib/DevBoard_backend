<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * M5 migration (record_links, record_types.title_fields / default_project_id): additive and
 * reversible, and a synthetic copy of the Career Recovery 2027 plan is untouched by the
 * migration and by everything M5 adds (templates, Higher Education setup, links).
 */
class RecordLinkMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2027_01_01_000001_create_record_links_table.php';

    private const NEW_COLUMNS = ['title_fields', 'default_project_id'];

    private User $owner;

    private Workspace $career;

    private Project $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['name' => 'Synthetic owner']);
        $this->career = Workspace::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Career']);
        WorkspaceMember::create(['workspace_id' => $this->career->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
        $this->plan = Project::findOrFail($this->actingAs($this->owner)
            ->postJson("/api/workspaces/{$this->career->id}/projects", ['name' => 'Career Recovery 2027'])->assertCreated()->json('id'));

        // A synthetic plan shaped like the real one: Mon–Sun sprints from 4 Jan 2027, labelled tasks.
        $sprints = [];
        $tasks = [];
        for ($w = 1; $w <= 3; $w++) {
            $start = now('UTC')->setDate(2027, 1, 4)->addWeeks($w - 1);
            $sprints[] = ['id' => "sp-{$w}", 'name' => sprintf('W%02d | Synthetic', $w), 'goal' => 'Goal',
                'start_date' => $start->format('Y-m-d'), 'end_date' => $start->addDays(6)->format('Y-m-d'), 'status' => 'planned'];
            for ($d = 0; $d < 7; $d++) {
                $day = $start->addDays($d);
                $tasks[] = ['title' => $day->format('M d').' | Study | Synthetic '.$w.$d, 'description' => "Planned minutes: 45\nDo it",
                    'status' => 'todo', 'priority' => 'medium', 'due_date' => $day->format('Y-m-d'), 'sprint_id' => "sp-{$w}",
                    'labels' => ['Study', 'Week '.$w]];
            }
        }
        $this->post("/api/workspaces/{$this->career->id}/projects/{$this->plan->id}/import", [
            'file' => UploadedFile::fake()->createWithContent('plan.json', json_encode(['sprints' => $sprints, 'tasks' => $tasks])),
            'format' => 'json', 'dry_run' => '0',
        ], ['Accept' => 'application/json'])->assertSuccessful();
        $this->assertSame(21, Task::where('project_id', $this->plan->id)->count());
        $this->assertSame(42, DB::table('label_task')->count());
        // Progress made since: one task done, one rescheduled.
        $first = Task::where('project_id', $this->plan->id)->orderBy('due_date')->first();
        $first->update(['status' => 'done']);
        Task::where('project_id', $this->plan->id)->orderByDesc('due_date')->first()->update(['due_date' => '2027-02-01']);
    }

    private function tables(): array
    {
        return collect(DB::select('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename'))
            ->pluck('tablename')->reject(fn ($t) => in_array($t, ['record_links', 'migrations'], true))->values()->all();
    }

    private function structure(array $tables): array
    {
        $in = implode(',', array_fill(0, count($tables), '?'));

        return [
            'columns' => DB::select("SELECT table_name, column_name, data_type, is_nullable, column_default
                FROM information_schema.columns WHERE table_schema = current_schema() AND table_name IN ({$in})
                AND NOT (table_name = 'record_types' AND column_name IN ('title_fields', 'default_project_id'))
                ORDER BY table_name, column_name", $tables),
            'indexes' => DB::select("SELECT tablename, indexname, indexdef FROM pg_indexes
                WHERE schemaname = current_schema() AND tablename IN ({$in}) ORDER BY tablename, indexname", $tables),
            'constraints' => DB::select("SELECT conrelid::regclass::text AS tbl, conname, pg_get_constraintdef(oid) AS def
                FROM pg_constraint WHERE connamespace = current_schema()::regnamespace
                AND conrelid::regclass::text IN ({$in}) AND conname NOT LIKE 'record_types_default_project%' ORDER BY 1, 2", $tables),
        ];
    }

    /** One checksum per table; record_types without its two new columns. */
    private function checksums(array $tables): array
    {
        $sums = [];
        foreach ($tables as $table) {
            $row = $table === 'record_types'
                ? DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg((to_jsonb(t) - 'title_fields' - 'default_project_id')::text, '|' ORDER BY t.id), '')) AS sum FROM record_types t")
                : DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS sum FROM \"{$table}\" t");
            $sums[$table] = "{$row->n}:{$row->sum}";
        }

        return $sums;
    }

    /** Everything belonging to the Career Recovery plan. */
    private function planSnapshot(): array
    {
        $p = $this->plan->id;

        return [
            'project' => DB::table('projects')->where('id', $p)->get()->toArray(),
            'tasks' => DB::table('tasks')->where('project_id', $p)->orderBy('id')->get()->toArray(),
            'sprints' => DB::table('sprints')->where('project_id', $p)->orderBy('id')->get()->toArray(),
            'statuses' => DB::table('project_statuses')->where('project_id', $p)->orderBy('id')->get()->toArray(),
            'labels' => DB::table('labels')->where('workspace_id', $this->career->id)->orderBy('id')->get()->toArray(),
            'label_task' => DB::table('label_task')->whereIn('task_id', DB::table('tasks')->where('project_id', $p)->select('id'))
                ->orderBy('task_id')->orderBy('label_id')->get()->toArray(),
            'members' => DB::table('project_members')->where('project_id', $p)->orderBy('user_id')->get()->toArray(),
        ];
    }

    public function test_the_migration_is_additive_and_reversible_with_a_plan_present(): void
    {
        // A tracker made before M5, with a row.
        $type = $this->postJson("/api/workspaces/{$this->career->id}/record-types", ['name' => 'Jobs'])->assertCreated()->json('id');
        $row = $this->postJson("/api/workspaces/{$this->career->id}/record-types/{$type}/records", ['values' => ['name' => 'Synthetic']])->assertCreated()->json('id');
        $this->postJson("/api/workspaces/{$this->career->id}/record-types/{$type}/records/{$row}/links",
            ['task_id' => Task::where('project_id', $this->plan->id)->value('id')])->assertCreated();

        $tables = $this->tables();
        $structure = $this->structure($tables);
        $rows = $this->checksums($tables);
        $plan = $this->planSnapshot();
        $this->assertStringStartsWith('21:', $rows['tasks']);

        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasTable('record_links'));
        foreach (self::NEW_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('record_types', $column));
        }
        $this->assertSame($tables, $this->tables());
        $this->assertEquals($structure, $this->structure($tables), 'down() must not alter other tables');
        $this->assertSame($rows, $this->checksums($tables), 'down() must not change existing rows');
        $this->assertEquals($plan, $this->planSnapshot());

        $migration->up();
        $this->assertTrue(Schema::hasTable('record_links'));
        $this->assertSame(0, DB::table('record_links')->count());
        $this->assertSame('[]', DB::table('record_types')->where('id', $type)->value('title_fields'));
        $this->assertNull(DB::table('record_types')->where('id', $type)->value('default_project_id'));
        $this->assertEquals($structure, $this->structure($tables), 'up() must not alter other tables');
        $this->assertSame($rows, $this->checksums($tables), 'up() must not change existing rows');
        $this->assertEquals($plan, $this->planSnapshot());
    }

    public function test_using_every_m5_feature_leaves_the_career_recovery_plan_untouched(): void
    {
        $plan = $this->planSnapshot();
        $tasks = Task::where('project_id', $this->plan->id)->orderBy('due_date')->get();

        // Templates in the Career workspace, a default project, and links to the plan's own tasks.
        $ws = "/api/workspaces/{$this->career->id}";
        $jobs = $this->postJson("{$ws}/record-templates/job_applications/install")->assertCreated()->json('id');
        $this->postJson("{$ws}/record-types/{$jobs}/default-project")->assertCreated()->assertJsonPath('name', 'Job search');
        $row = $this->postJson("{$ws}/record-types/{$jobs}/records", ['values' => ['company' => 'Synthetic Co', 'stage' => 'opt_stage_applied']])->assertCreated()->json();
        $link = $this->postJson("{$ws}/record-types/{$jobs}/records/{$row['id']}/links", ['task_id' => $tasks[0]->id])->assertCreated()->json('id');
        $this->postJson("{$ws}/record-types/{$jobs}/records/{$row['id']}/links", ['task_id' => $tasks[1]->id])->assertCreated();
        $this->getJson("/api/tasks/{$tasks[0]->id}/record-links")->assertOk()->assertJsonCount(1, 'records');
        $this->getJson("{$ws}/record-deadlines")->assertOk();
        $this->getJson("{$ws}/record-search?q=synthetic")->assertOk()->assertJsonCount(1);

        // Higher Education goes into a workspace of its own.
        $higher = $this->postJson('/api/higher-education/setup')->assertCreated()->json('workspace.id');
        $this->assertNotSame($this->career->id, $higher);

        // Unlinking, archiving and deleting the tracker take nothing from the plan.
        $this->deleteJson("{$ws}/record-types/{$jobs}/records/{$row['id']}/links/{$link}")->assertNoContent();
        $this->postJson("{$ws}/record-types/{$jobs}/archive")->assertOk();
        $this->deleteJson("{$ws}/record-types/{$jobs}", ['confirm_name' => 'Job Applications'])->assertNoContent();

        $this->assertEquals($plan, $this->planSnapshot(), 'the plan changed');
        $this->assertSame(0, DB::table('record_links')->count());
        $this->assertSame(2, Project::where('workspace_id', $this->career->id)->count()); // the plan and "Job search"
    }
}
