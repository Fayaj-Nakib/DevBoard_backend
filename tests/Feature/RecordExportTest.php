<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Record;
use App\Models\RecordLink;
use App\Models\RecordType;
use App\Models\SavedView;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Concerns\BuildsTrackers;
use Tests\TestCase;

/** M6 export: CSV and JSON per tracker, formula guard, round trips, workspace backup and restore. */
class RecordExportTest extends TestCase
{
    use BuildsTrackers;
    use RefreshDatabase;

    private Workspace $ws;

    private User $owner;

    private User $member;

    private User $guest;

    private RecordType $type;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ws, $u] = $this->workspaceWith(['owner', 'member', 'guest']);
        [$this->owner, $this->member, $this->guest] = [$u['owner'], $u['member'], $u['guest']];
        $this->type = $this->jobTracker($this->ws, $this->owner);
    }

    /** Rows that use every field type, awkward text included. */
    private function seedRows(): void
    {
        $this->addRecord($this->ws, $this->type, $this->owner, [
            'company' => 'Acme, Inc.', 'role' => 'Data Analyst', 'stage' => 'opt_applied', 'tags' => ['opt_remote', 'opt_visa'],
            'applied_on' => '2027-03-31', 'follow_up_on' => '2027-04-07',
            'salary' => ['min' => '60000.00', 'max' => '75000.00', 'currency' => 'EUR', 'period' => 'year'],
            'fee' => ['amount' => '120.50', 'currency' => 'EUR'], 'rounds' => 3, 'remote' => true,
            'posting_url' => 'https://acme.example/jobs/1?a=1&b=2', 'contact_email' => 'hr@acme.example',
            'notes' => "Line one\nLine \"two\"; with, punctuation",
        ], 'job-1');
        $this->addRecord($this->ws, $this->type, $this->owner, [
            'company' => '=HYPERLINK("http://evil.test","click")', 'role' => '+SUM(1)', 'notes' => '@me -dash', 'rounds' => -2,
            'salary' => ['max' => '50000.00', 'currency' => 'BDT', 'period' => 'month'], 'remote' => false,
        ]);
        $archived = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Old Co', 'stage' => 'opt_rejected', 'rounds' => 1.5]);
        $this->postJson($this->base($this->ws, $this->type, "/records/{$archived['id']}/archive"))->assertOk();
    }

    private function download(string $query, ?User $as = null): string
    {
        $this->app['auth']->forgetGuards();
        $response = $this->actingAs($as ?? $this->owner)->get($this->base($this->ws, $this->type, '/export'.$query));
        $response->assertOk();

        return $response->streamedContent();
    }

    private function csvRows(string $csv): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $h = fopen('php://memory', 'r+');
        fwrite($h, substr($csv, 3));
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, null, ',', '"', '')) !== false) {
            $rows[] = $r;
        }

        return $rows;
    }

    /** The CSV row (as header => cell) whose $column is $value. */
    private function rowWith(array $rows, string $column, string $value): array
    {
        foreach (array_slice($rows, 1) as $row) {
            $assoc = array_combine($rows[0], $row);
            if ($assoc[$column] === $value) {
                return $assoc;
            }
        }
        $this->fail("No CSV row with {$column} = {$value}");
    }

    /** Values, titles, external ids and archived flags of a tracker, in a stable order. */
    private function snapshot(RecordType $type): array
    {
        return Record::where('record_type_id', $type->id)->get()
            ->map(fn (Record $r) => [
                'title' => $r->title, 'external_id' => $r->external_id, 'archived' => $r->archived_at !== null,
                'values' => self::sorted($r->values ?? []), 'dedup' => $r->getAttributes()['dedup_key'] !== null,
            ])->sortBy(fn ($r) => $r['title'].'|'.$r['external_id'])->values()->all();
    }

    private static function sorted(array $v): array
    {
        foreach ($v as $k => $x) {
            if (is_array($x)) {
                $v[$k] = self::sorted($x);
            }
        }
        if (! array_is_list($v)) {
            ksort($v);
        }

        return $v;
    }

    /** An empty tracker with the same fields (same option ids), in the same or another workspace. */
    private function emptyCopy(Workspace $ws, User $owner, string $name = 'Copy'): RecordType
    {
        $this->app['auth']->forgetGuards();
        $fields = $this->type->fields->map(fn ($f) => ['key' => $f->key, 'label' => $f->label, 'type' => $f->type, 'config' => $f->config, 'required' => $f->required])->all();
        $id = $this->actingAs($owner)->postJson($this->base($ws), [
            'name' => $name, 'title_field_key' => 'company', 'dedup_fields' => $this->type->dedup_fields, 'fields' => $fields,
        ])->assertCreated()->json('id');

        return RecordType::with('fields')->findOrFail($id);
    }

    private function import(Workspace $ws, RecordType $type, string $content, string $name): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner)->post($this->base($ws, $type, '/imports'), [
            'file' => UploadedFile::fake()->createWithContent($name, $content),
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    /* ── CSV ───────────────────────────────────────────────────────────── */

    public function test_csv_has_a_bom_labels_option_labels_iso_dates_and_split_money(): void
    {
        $this->seedRows();
        $rows = $this->csvRows($this->download('?format=csv'));
        $this->assertSame([
            'Company', 'Role', 'Stage', 'Tags', 'Applied on', 'Follow-up', 'Salary min', 'Salary max', 'Salary currency', 'Salary period',
            'Fee', 'Fee currency', 'Rounds', 'Remote OK', 'Posting URL', 'Contact email', 'Notes', 'External ID', 'DevBoard ID',
        ], $rows[0]);
        $this->assertCount(3, $rows); // archived rows are left out by default
        $acme = $this->rowWith($rows, 'Company', 'Acme, Inc.');
        $this->assertSame('Acme, Inc.', $acme['Company']);
        $this->assertSame('Applied', $acme['Stage']);
        $this->assertSame('Remote; Visa', $acme['Tags']);
        $this->assertSame('2027-03-31', $acme['Applied on']);
        $this->assertSame(['60000.00', '75000.00', 'EUR', 'year'], [$acme['Salary min'], $acme['Salary max'], $acme['Salary currency'], $acme['Salary period']]);
        $this->assertSame(['120.50', 'EUR'], [$acme['Fee'], $acme['Fee currency']]);
        $this->assertSame('Yes', $acme['Remote OK']);
        $this->assertSame("Line one\nLine \"two\"; with, punctuation", $acme['Notes']);
        $this->assertSame('job-1', $acme['External ID']);
    }

    public function test_csv_cells_that_start_a_formula_are_guarded(): void
    {
        $this->seedRows();
        $rows = $this->csvRows($this->download('?format=csv'));
        // Found by content: how "=HYPERLINK" sorts against "Acme" depends on the database collation.
        $evil = $this->rowWith($rows, 'Role', "'+SUM(1)");
        $this->assertSame('\'=HYPERLINK("http://evil.test","click")', $evil['Company']);
        $this->assertSame("'+SUM(1)", $evil['Role']);
        $this->assertSame("'@me -dash", $evil['Notes']);
        $this->assertSame('-2', $evil['Rounds']);   // a plain number stays a number
        $this->assertSame('No', $evil['Remote OK']);
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+@\t\r]/', $cell);
            }
        }
    }

    public function test_csv_follows_the_current_view(): void
    {
        $this->seedRows();
        $filters = json_encode(['match' => 'all', 'rules' => [['field' => 'stage', 'op' => 'is', 'value' => 'opt_rejected']]]);
        $rows = $this->csvRows($this->download('?format=csv&archived=include&fields=company,stage&filters='.urlencode($filters)));
        $old = Record::where('title', 'Old Co')->sole()->id;
        $this->assertSame([['Company', 'Stage', 'External ID', 'Archived', 'DevBoard ID'], ['Old Co', 'Rejected', '', 'Yes', $old]], $rows);
    }

    public function test_bad_export_requests_are_refused(): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner)->getJson($this->base($this->ws, $this->type, '/export?format=xlsx'))->assertUnprocessable();
        $this->actingAs($this->owner)->getJson($this->base($this->ws, $this->type, '/export?fields=nope'))->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->guest)->getJson($this->base($this->ws, $this->type, '/export'))->assertForbidden();
        $this->download('?format=csv', $this->member);
    }

    /* ── round trips ───────────────────────────────────────────────────── */

    public function test_csv_export_then_import_gives_identical_data(): void
    {
        $this->seedRows();
        $csv = $this->download('?format=csv&archived=include');
        $copy = $this->emptyCopy($this->ws, $this->owner);
        $this->import($this->ws, $copy, $csv, 'export.csv');

        $expected = array_map(fn ($r) => ['archived' => false] + $r, $this->snapshot($this->type));
        $this->assertEquals($expected, $this->snapshot($copy));

        // And back into the original: nothing to do.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner)->post($this->base($this->ws, $this->type, '/imports/preview'), [
            'file' => UploadedFile::fake()->createWithContent('export.csv', $this->download('?format=csv')),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('counts.create', 0)->assertJsonPath('counts.update', 0)->assertJsonPath('counts.unchanged', 2);

        // In the copy, the same file matches every row by its external id / duplicate key or creates nothing new either.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner)->post($this->base($this->ws, $copy, '/imports/preview'), [
            'file' => UploadedFile::fake()->createWithContent('export.csv', $this->download('?format=csv')),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('counts.update', 0);
    }

    public function test_json_export_then_import_gives_identical_data(): void
    {
        $this->seedRows();
        $json = $this->download('?format=json&archived=include');
        $doc = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('devboard-tracker', $doc['format']);
        $this->assertSame(1, $doc['version']);
        $this->assertSame('Job Applications', $doc['tracker']['name']);
        $this->assertCount(13, $doc['tracker']['fields']);
        $this->assertCount(3, $doc['records']);

        $copy = $this->emptyCopy($this->ws, $this->owner);
        $this->import($this->ws, $copy, $json, 'export.json');
        $expected = array_map(fn ($r) => ['archived' => false] + $r, $this->snapshot($this->type));
        $this->assertEquals($expected, $this->snapshot($copy));
    }

    /* ── workspace backup ──────────────────────────────────────────────── */

    private function richWorkspace(): array
    {
        $this->seedRows();
        $acme = Record::where('record_type_id', $this->type->id)->where('title', 'Acme, Inc.')->sole();
        // A second tracker, an archived field, a shared and a private view, links to a row and a task.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner);
        $notes = $this->postJson($this->base($this->ws), ['name' => 'Contacts', 'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text'], ['key' => 'old', 'label' => 'Old', 'type' => 'text']]])->assertCreated()->json();
        $contact = $this->postJson("/api/workspaces/{$this->ws->id}/record-types/{$notes['id']}/records", ['values' => ['name' => 'Synthetic Person', 'old' => 'kept']])->assertCreated()->json('id');
        $this->postJson("/api/workspaces/{$this->ws->id}/record-types/{$notes['id']}/fields/{$notes['fields'][1]['id']}/archive")->assertOk();
        $filters = ['match' => 'all', 'rules' => [['field' => 'stage', 'op' => 'is', 'value' => 'opt_applied']]];
        $this->postJson($this->base($this->ws, $this->type, '/views'), ['name' => 'Applied', 'is_shared' => true, 'filters' => $filters, 'sort' => [['field' => 'applied_on', 'dir' => 'desc']], 'columns' => [['key' => 'company', 'width' => 200]]])->assertCreated();
        $this->postJson($this->base($this->ws, $this->type, '/views'), ['name' => 'Mine only'])->assertCreated();
        $this->postJson($this->base($this->ws, $this->type, "/records/{$acme->id}/links"), ['target_record_id' => $contact, 'relation' => 'related'])->assertCreated();
        $project = Project::findOrFail($this->postJson("/api/workspaces/{$this->ws->id}/projects", ['name' => 'Job search'])->assertCreated()->json('id'));
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $this->owner->id, 'title' => 'Prepare interview']);
        $this->postJson($this->base($this->ws, $this->type, "/records/{$acme->id}/links"), ['task_id' => $task->id, 'relation' => 'prep'])->assertCreated();

        return [$task];
    }

    private function trackersOf(Workspace $ws): array
    {
        return RecordType::where('workspace_id', $ws->id)->with('fields')->orderBy('position')->get()->map(fn (RecordType $t) => [
            'name' => $t->name, 'title_field_key' => $t->title_field_key, 'dedup_fields' => $t->dedup_fields, 'archived' => $t->archived_at !== null,
            'fields' => $t->fields->map(fn ($f) => [$f->key, $f->label, $f->type, self::sorted($f->config ?? []), $f->required, $f->archived_at !== null])->all(),
            'views' => SavedView::where('record_type_id', $t->id)->where('is_shared', true)->get()->map(fn ($v) => [$v->name, $v->filters, $v->sort, $v->columns])->all(),
            'records' => $this->snapshot($t),
        ])->all();
    }

    private function linksOf(Workspace $ws): array
    {
        return RecordLink::where('workspace_id', $ws->id)->with(['record', 'target', 'task'])->get()
            ->map(fn ($l) => [$l->record->title, $l->target?->title, $l->task?->title, $l->relation])->sortBy(fn ($x) => json_encode($x))->values()->all();
    }

    public function test_a_workspace_backup_restores_into_an_empty_workspace_with_identical_data(): void
    {
        [$task] = $this->richWorkspace();
        $this->app['auth']->forgetGuards();
        $backup = $this->actingAs($this->owner)->get("/api/workspaces/{$this->ws->id}/tracker-backup")->assertOk()->streamedContent();
        $doc = json_decode($backup, true);
        $this->assertSame('devboard-tracker-backup', $doc['format']);
        $this->assertCount(2, $doc['trackers']);
        $this->assertStringNotContainsString('Mine only', $backup); // private views stay private
        $this->assertStringNotContainsString('password', $backup);
        $this->assertStringNotContainsString($this->owner->email, $backup);

        // Into a new, empty workspace of the same user.
        $target = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        WorkspaceMember::create(['workspace_id' => $target->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
        $this->post("/api/workspaces/{$target->id}/tracker-backup/restore", [
            'file' => UploadedFile::fake()->createWithContent('backup.json', $backup),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJson(['trackers' => 2, 'fields' => 15, 'views' => 1, 'records' => 4, 'links' => 1, 'links_skipped' => 1]);

        $this->assertEquals($this->trackersOf($this->ws), $this->trackersOf($target));
        // The task lives in the source workspace, so only the row-to-row link comes across.
        $this->assertSame([['Acme, Inc.', 'Synthetic Person', null, 'related']], $this->linksOf($target));

        // The same backup restored over the original (after its trackers are removed) brings the task link back too.
        foreach (RecordType::where('workspace_id', $this->ws->id)->get() as $t) {
            $t->delete();
        }
        $this->post("/api/workspaces/{$this->ws->id}/tracker-backup/restore", [
            'file' => UploadedFile::fake()->createWithContent('backup.json', $backup),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('links', 2);
        $this->assertContains(['Acme, Inc.', null, 'Prepare interview', 'prep'], $this->linksOf($this->ws));
        $this->assertEquals($this->trackersOf($target), $this->trackersOf($this->ws));
    }

    public function test_restore_is_refused_when_unsafe(): void
    {
        $this->seedRows();
        $this->app['auth']->forgetGuards();
        $backup = $this->actingAs($this->owner)->get("/api/workspaces/{$this->ws->id}/tracker-backup")->assertOk()->streamedContent();
        $restore = fn (Workspace $ws, string $content, ?User $as = null) => $this->actingAs($as ?? $this->owner)->post("/api/workspaces/{$ws->id}/tracker-backup/restore", [
            'file' => UploadedFile::fake()->createWithContent('backup.json', $content),
        ], ['Accept' => 'application/json']);

        // Not into a workspace that has trackers.
        $restore($this->ws, $backup)->assertUnprocessable()->assertJsonValidationErrors('file');

        $target = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        WorkspaceMember::create(['workspace_id' => $target->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
        WorkspaceMember::create(['workspace_id' => $target->id, 'user_id' => $this->member->id, 'role' => 'member']);
        $this->app['auth']->forgetGuards();
        $restore($target, $backup, $this->member)->assertForbidden();
        $this->app['auth']->forgetGuards();

        $doc = json_decode($backup, true);
        $bad = [
            'not JSON' => '{',
            'wrong format' => json_encode(['format' => 'something', 'version' => 1]),
            'bad field key' => json_encode(array_replace_recursive($doc, ['trackers' => [0 => ['fields' => [0 => ['key' => 'Bad Key']]]]])),
            'bad value' => json_encode(array_replace_recursive($doc, ['trackers' => [0 => ['records' => [0 => ['values' => ['applied_on' => 'soon']]]]]])),
            'unknown option' => json_encode(array_replace_recursive($doc, ['trackers' => [0 => ['records' => [0 => ['values' => ['stage' => 'opt_nope']]]]]])),
            'unknown field' => json_encode(array_replace_recursive($doc, ['trackers' => [0 => ['records' => [0 => ['values' => ['nope' => 'x']]]]]])),
            'bad view filter' => json_encode(array_replace_recursive($doc, ['trackers' => [0 => ['views' => [['name' => 'V', 'filters' => ['match' => 'all', 'rules' => [['field' => 'nope', 'op' => 'is', 'value' => 'x']]]]]]]])),
        ];
        foreach ($bad as $what => $content) {
            $restore($target, $content)->assertUnprocessable();
            $this->assertSame(0, RecordType::where('workspace_id', $target->id)->count(), "{$what} left a partial restore");
        }
        $restore($target, $backup)->assertCreated();
    }

    public function test_backup_is_for_managers_and_other_workspaces_see_nothing(): void
    {
        $this->seedRows();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->member)->getJson("/api/workspaces/{$this->ws->id}/tracker-backup")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->guest)->getJson("/api/workspaces/{$this->ws->id}/tracker-backup")->assertForbidden();
        [$other, $o] = $this->workspaceWith(['owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($o['owner'])->getJson("/api/workspaces/{$this->ws->id}/tracker-backup")->assertStatus(403);
        $this->actingAs($o['owner'])->post("/api/workspaces/{$this->ws->id}/tracker-backup/restore", [
            'file' => UploadedFile::fake()->createWithContent('b.json', '{}'),
        ], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame(1, RecordType::count());
    }

    /* ── task export ───────────────────────────────────────────────────── */

    public function test_the_task_csv_export_guards_formulas(): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner);
        $project = Project::findOrFail($this->postJson("/api/workspaces/{$this->ws->id}/projects", ['name' => 'Synthetic'])->assertCreated()->json('id'));
        Task::factory()->create(['project_id' => $project->id, 'created_by' => $this->owner->id, 'title' => '=cmd|\' /C calc\'!A0', 'description' => "@SUM(A1)\nmore"]);
        $csv = $this->get("/api/workspaces/{$this->ws->id}/projects/{$project->id}/export?format=csv")->assertOk()->streamedContent();
        $h = fopen('php://memory', 'r+');
        fwrite($h, $csv);
        rewind($h);
        $header = fgetcsv($h);
        $row = array_combine($header, fgetcsv($h));
        $this->assertSame("'=cmd|' /C calc'!A0", $row['title']);
        $this->assertSame("'@SUM(A1)\nmore", $row['description']);
    }

    public function test_an_unchanged_money_value_is_not_a_change(): void
    {
        $row = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Acme', 'salary' => ['min' => '1.00', 'max' => '2.00', 'currency' => 'EUR', 'period' => 'year']]);
        $this->patchJson($this->base($this->ws, $this->type, "/records/{$row['id']}"), ['values' => ['salary' => ['max' => '2.00', 'min' => '1.00', 'period' => 'year', 'currency' => 'EUR']]])
            ->assertOk()->assertJsonPath('version', 1);
    }
}
