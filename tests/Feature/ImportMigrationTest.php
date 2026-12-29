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
 * M6 migration (import_batches, the records.import_batch_id foreign key,
 * record_types.import_mapping): additive and reversible with existing data present, and a
 * synthetic copy of the Career Recovery 2027 plan is untouched by every M6 feature.
 */
class ImportMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2027_01_02_000001_create_import_batches_table.php';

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

        // A synthetic plan shaped like the real one: a Mon–Sun sprint from 4 Jan 2027 with labelled daily tasks.
        $tasks = [];
        for ($d = 0; $d < 7; $d++) {
            $day = now('UTC')->setDate(2027, 1, 4)->addDays($d);
            $tasks[] = ['title' => $day->format('M d').' | Study | Synthetic '.$d, 'description' => "Planned minutes: 45\nDo it",
                'status' => 'todo', 'priority' => 'medium', 'due_date' => $day->format('Y-m-d'), 'sprint_id' => 'sp-1', 'labels' => ['Study']];
        }
        $this->post("/api/workspaces/{$this->career->id}/projects/{$this->plan->id}/import", [
            'file' => UploadedFile::fake()->createWithContent('plan.json', json_encode([
                'sprints' => [['id' => 'sp-1', 'name' => 'W01 | Synthetic', 'goal' => 'Goal', 'start_date' => '2027-01-04', 'end_date' => '2027-01-10', 'status' => 'planned']],
                'tasks' => $tasks,
            ])),
            'format' => 'json', 'dry_run' => '0',
        ], ['Accept' => 'application/json'])->assertSuccessful();
        $this->assertSame(7, Task::where('project_id', $this->plan->id)->count());
        Task::where('project_id', $this->plan->id)->orderBy('due_date')->first()->update(['status' => 'done']);
    }

    private function tables(): array
    {
        return collect(DB::select('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename'))
            ->pluck('tablename')->reject(fn ($t) => in_array($t, ['import_batches', 'migrations'], true))->values()->all();
    }

    private function structure(array $tables): array
    {
        $in = implode(',', array_fill(0, count($tables), '?'));

        return [
            'columns' => DB::select("SELECT table_name, column_name, data_type, is_nullable, column_default
                FROM information_schema.columns WHERE table_schema = current_schema() AND table_name IN ({$in})
                AND NOT (table_name = 'record_types' AND column_name = 'import_mapping')
                ORDER BY table_name, column_name", $tables),
            'indexes' => DB::select("SELECT tablename, indexname, indexdef FROM pg_indexes
                WHERE schemaname = current_schema() AND tablename IN ({$in}) ORDER BY tablename, indexname", $tables),
            'constraints' => DB::select("SELECT conrelid::regclass::text AS tbl, conname, pg_get_constraintdef(oid) AS def
                FROM pg_constraint WHERE connamespace = current_schema()::regnamespace
                AND conrelid::regclass::text IN ({$in}) AND conname <> 'records_import_batch_id_foreign' ORDER BY 1, 2", $tables),
        ];
    }

    /** One checksum per table; record_types without its new column. */
    private function checksums(array $tables): array
    {
        $sums = [];
        foreach ($tables as $table) {
            $row = $table === 'record_types'
                ? DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg((to_jsonb(t) - 'import_mapping')::text, '|' ORDER BY t.id), '')) AS sum FROM record_types t")
                : DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS sum FROM \"{$table}\" t");
            $sums[$table] = "{$row->n}:{$row->sum}";
        }

        return $sums;
    }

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
        // A tracker with rows made before M6.
        $type = $this->postJson("/api/workspaces/{$this->career->id}/record-types", ['name' => 'Jobs'])->assertCreated()->json('id');
        $this->postJson("/api/workspaces/{$this->career->id}/record-types/{$type}/records", ['values' => ['name' => 'Synthetic']])->assertCreated();

        $tables = $this->tables();
        $structure = $this->structure($tables);
        $rows = $this->checksums($tables);
        $plan = $this->planSnapshot();
        $this->assertStringStartsWith('7:', $rows['tasks']);

        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasTable('import_batches'));
        $this->assertFalse(Schema::hasColumn('record_types', 'import_mapping'));
        $this->assertTrue(Schema::hasColumn('records', 'import_batch_id'), 'the M3 column stays');
        $this->assertSame($tables, $this->tables());
        $this->assertEquals($structure, $this->structure($tables), 'down() must not alter other tables');
        $this->assertSame($rows, $this->checksums($tables), 'down() must not change existing rows');
        $this->assertEquals($plan, $this->planSnapshot());

        $migration->up();
        $this->assertTrue(Schema::hasTable('import_batches'));
        $this->assertSame(0, DB::table('import_batches')->count());
        $this->assertSame('{}', DB::table('record_types')->where('id', $type)->value('import_mapping'));
        $this->assertEquals($structure, $this->structure($tables), 'up() must not alter other tables');
        $this->assertSame($rows, $this->checksums($tables), 'up() must not change existing rows');
        $this->assertEquals($plan, $this->planSnapshot());
    }

    public function test_deleting_a_batch_only_clears_the_rows_link_to_it(): void
    {
        $ws = "/api/workspaces/{$this->career->id}";
        $type = $this->postJson("{$ws}/record-types", ['name' => 'Jobs'])->assertCreated()->json('id');
        $batch = $this->post("{$ws}/record-types/{$type}/imports", [
            'file' => UploadedFile::fake()->createWithContent('jobs.csv', "Name\nSynthetic\n"),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        DB::table('import_batches')->where('id', $batch)->delete();
        $this->assertSame(1, DB::table('records')->where('record_type_id', $type)->whereNull('import_batch_id')->count());
    }

    public function test_using_every_m6_feature_leaves_the_career_recovery_plan_untouched(): void
    {
        $plan = $this->planSnapshot();
        $ws = "/api/workspaces/{$this->career->id}";
        $jobs = $this->postJson("{$ws}/record-templates/job_applications/install")->assertCreated()->json('id');
        $send = fn (string $suffix, string $csv) => $this->post("{$ws}/record-types/{$jobs}{$suffix}", [
            'file' => UploadedFile::fake()->createWithContent('jobs.csv', $csv), 'date_order' => 'dmy',
        ], ['Accept' => 'application/json']);

        $csv = "Company,Role,Stage,Applied on\nSynthetic Co,Analyst,Applied,04/01/2027\nOther Co,Engineer,Saved,\n";
        $send('/imports/preview', $csv)->assertOk();
        $batch = $send('/imports', $csv)->assertCreated()->json('id');
        $send('/imports', $csv)->assertCreated()->assertJsonPath('created_count', 0);
        $this->get("{$ws}/record-types/{$jobs}/export?format=csv")->assertOk()->streamedContent();
        $this->get("{$ws}/record-types/{$jobs}/export?format=json")->assertOk()->streamedContent();
        $backup = $this->get("{$ws}/tracker-backup")->assertOk()->streamedContent();
        $this->postJson("{$ws}/record-types/{$jobs}/imports/{$batch}/undo")->assertOk()->assertJsonPath('archived', 2);
        $this->get("/api/workspaces/{$this->career->id}/projects/{$this->plan->id}/export?format=csv")->assertOk()->streamedContent();

        // The backup restored into a workspace of its own.
        $other = $this->postJson('/api/workspaces', ['name' => 'Restore target'])->assertCreated()->json('id');
        $this->post("/api/workspaces/{$other}/tracker-backup/restore", [
            'file' => UploadedFile::fake()->createWithContent('backup.json', $backup),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertEquals($plan, $this->planSnapshot(), 'the plan changed');
    }
}
