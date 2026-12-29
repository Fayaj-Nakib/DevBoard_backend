<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The M3 migration must be purely additive: rolling it back and applying it again
 * leaves every existing table's structure and rows exactly as they were.
 */
class RecordMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_31_000001_create_record_tracker_tables.php';

    private const NEW_TABLES = ['record_types', 'record_fields', 'records', 'record_changes', 'saved_views', 'saved_view_defaults'];

    private function existingTables(): array
    {
        return collect(DB::select('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename'))
            ->pluck('tablename')->diff(self::NEW_TABLES)->values()->all();
    }

    /** Columns, indexes and constraints of the tables that existed before M3. */
    private function structure(array $tables): array
    {
        $in = implode(',', array_fill(0, count($tables), '?'));

        return [
            'columns' => DB::select("SELECT table_name, column_name, data_type, is_nullable, column_default, character_maximum_length
                FROM information_schema.columns WHERE table_schema = current_schema() AND table_name IN ({$in})
                ORDER BY table_name, column_name", $tables),
            'indexes' => DB::select("SELECT tablename, indexname, indexdef FROM pg_indexes
                WHERE schemaname = current_schema() AND tablename IN ({$in}) ORDER BY tablename, indexname", $tables),
            'constraints' => DB::select("SELECT conrelid::regclass::text AS tbl, conname, pg_get_constraintdef(oid) AS def
                FROM pg_constraint WHERE connamespace = current_schema()::regnamespace
                AND conrelid::regclass::text IN ({$in}) ORDER BY 1, 2", $tables),
        ];
    }

    /** One checksum per table over every row, in a stable order. */
    private function checksums(array $tables): array
    {
        $sums = [];
        foreach ($tables as $table) {
            $row = DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS sum FROM \"{$table}\" t");
            $sums[$table] = "{$row->n}:{$row->sum}";
        }

        return $sums;
    }

    private function seedExistingData(): void
    {
        $owner = User::factory()->create();
        $workspace = Workspace::factory()->create(['owner_id' => $owner->id]);
        WorkspaceMember::create(['workspace_id' => $workspace->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $project = Project::findOrFail(
            $this->actingAs($owner)->postJson("/api/workspaces/{$workspace->id}/projects", ['name' => 'Synthetic plan'])->json('id')
        );
        Task::factory()->count(25)->create(['project_id' => $project->id, 'created_by' => $owner->id]);
        // Tracker rows too, so the rollback has something to drop.
        $type = $this->postJson("/api/workspaces/{$workspace->id}/record-types", ['name' => 'Jobs'])->assertCreated()->json('id');
        $this->postJson("/api/workspaces/{$workspace->id}/record-types/{$type}/records", ['values' => ['name' => 'Synthetic']])->assertCreated();
    }

    public function test_the_migration_is_additive_and_reversible(): void
    {
        $this->seedExistingData();
        $tables = $this->existingTables();
        $this->assertContains('tasks', $tables);
        $structure = $this->structure($tables);
        $rows = $this->checksums($tables);
        $this->assertStringStartsWith('25:', $rows['tasks']);

        $migration = require base_path(self::MIGRATION);

        $migration->down();
        foreach (self::NEW_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped by down()");
        }
        $this->assertSame($tables, $this->existingTables());
        $this->assertEquals($structure, $this->structure($tables), 'down() must not alter existing tables');
        $this->assertSame($rows, $this->checksums($tables), 'down() must not change existing rows');

        $migration->up();
        foreach (self::NEW_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should be created by up()");
            $this->assertSame(0, DB::table($table)->count());
        }
        $this->assertEquals($structure, $this->structure($tables), 'up() must not alter existing tables');
        $this->assertSame($rows, $this->checksums($tables), 'up() must not change existing rows');
    }

    public function test_the_database_guards_hold_even_without_the_application(): void
    {
        $this->seedExistingData();
        $type = DB::table('record_types')->first();

        // Field keys must be machine-safe.
        $this->assertDatabaseRefuses(fn () => DB::table('record_fields')->insert([
            'id' => (string) Str::uuid(), 'record_type_id' => $type->id, 'key' => 'Bad Key',
            'label' => 'Bad', 'type' => 'text', 'config' => '{}', 'required' => false, 'position' => 9,
            'created_at' => now(), 'updated_at' => now(),
        ]));

        // Values must be a JSON object.
        $record = DB::table('records')->first();
        $this->assertDatabaseRefuses(fn () => DB::table('records')->where('id', $record->id)->update(['values' => '[1,2]']));

        // Values are capped at 64 KB.
        $this->assertDatabaseRefuses(fn () => DB::table('records')->where('id', $record->id)
            ->update(['values' => json_encode(['name' => str_repeat('x', 70000)])]));
    }

    private function assertDatabaseRefuses(callable $write): void
    {
        DB::beginTransaction();
        try {
            $write();
            $this->fail('the database accepted an invalid write');
        } catch (QueryException $e) {
            $this->assertSame('23514', $e->getCode(), $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }
}
