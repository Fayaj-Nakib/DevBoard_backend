<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ImportBatch;
use App\Models\Record;
use App\Models\RecordChange;
use App\Models\RecordType;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsTrackers;
use Tests\TestCase;

/** M6 import: mapping, preview classes, apply, repeat imports, undo, invalid rows, options, limits, access. */
class RecordImportTest extends TestCase
{
    use BuildsTrackers;
    use RefreshDatabase;

    private Workspace $ws;

    private User $owner;

    private User $member;

    private User $guest;

    private RecordType $type;

    private const CSV = "Company,Role,Stage,Tags,Applied on,Salary,Posting URL,Remote OK\n"
        ."Acme,Data Analyst,Applied,Remote; Visa,31/03/2027,60–75k EUR,https://acme.example/jobs/1,yes\n"
        ."Beta Labs,Analyst,Saved,,2027-04-02,,https://beta.example/jobs/2,no\n"
        ."Gamma,Engineer,Interviewing,Referral,03/04/2027,\"50,000 BDT per month\",gamma.example/careers/3,\n";

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ws, $u] = $this->workspaceWith(['owner', 'member', 'guest']);
        [$this->owner, $this->member, $this->guest] = [$u['owner'], $u['member'], $u['guest']];
        $this->type = $this->jobTracker($this->ws, $this->owner);
    }

    private function send(string $suffix, string $content, array $params = [], string $name = 'jobs.csv', ?User $as = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($as ?? $this->owner)->post($this->base($this->ws, $this->type, $suffix), [
            'file' => UploadedFile::fake()->createWithContent($name, $content),
        ] + array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $params), ['Accept' => 'application/json']);
    }

    private function preview(string $content, array $params = [], string $name = 'jobs.csv'): TestResponse
    {
        return $this->send('/imports/preview', $content, $params + ['date_order' => 'dmy'], $name);
    }

    private function apply(string $content, array $params = [], string $name = 'jobs.csv'): TestResponse
    {
        return $this->send('/imports', $content, $params + ['date_order' => 'dmy'], $name);
    }

    private function rows(): array
    {
        return Record::where('record_type_id', $this->type->id)->orderBy('title')->get()
            ->map(fn ($r) => ['title' => $r->title, 'values' => $r->values, 'external_id' => $r->external_id, 'archived' => $r->archived_at !== null])->all();
    }

    /* ── mapping ───────────────────────────────────────────────────────── */

    public function test_columns_map_by_label_key_and_alias(): void
    {
        $csv = "COMPANY,role,Applied on,follow_up_on,Salary min,Salary max,Salary currency,Fee,Fee currency,Row ID,Unrelated\n"
            ."Acme,Analyst,2027-03-01,2027-03-08,60000,75000,€,120,USD,a-1,x\n";
        $r = $this->preview($csv)->assertOk();
        $this->assertEquals([
            'COMPANY' => 'company', 'role' => 'role', 'Applied on' => 'applied_on', 'follow_up_on' => 'follow_up_on',
            'Salary min' => 'salary.min', 'Salary max' => 'salary.max', 'Salary currency' => 'salary.currency',
            'Fee' => 'fee', 'Fee currency' => 'fee.currency', 'Row ID' => 'external_id', 'Unrelated' => null,
        ], $r->json('mapping'));
        $this->assertSame(['create' => 1, 'update' => 0, 'unchanged' => 0, 'restore' => 0, 'duplicate' => 0, 'invalid' => 0], $r->json('counts'));
        $this->assertSame(['Acme'], $r->json('columns.0.samples'));

        $this->apply($csv)->assertCreated();
        $row = Record::where('record_type_id', $this->type->id)->sole();
        $this->assertSame('a-1', $row->external_id);
        $this->assertEquals(['min' => '60000.00', 'max' => '75000.00', 'currency' => 'EUR', 'period' => 'year'], $row->values['salary']);
        $this->assertEquals(['amount' => '120.00', 'currency' => 'USD'], $row->values['fee']);
    }

    public function test_a_given_mapping_overrides_the_automatic_one_and_is_learnt(): void
    {
        $csv = "Firm,Position,Junk\nAcme,Analyst,x\n";
        $this->preview($csv)->assertOk()->assertJsonPath('mapping.Firm', null);
        $this->apply($csv, ['mapping' => ['Firm' => 'company', 'Position' => 'role', 'Junk' => null]])->assertCreated();

        // Next time the tracker remembers "Firm" and "Position".
        $this->preview("Firm,Position\nBeta,Engineer\n")->assertOk()
            ->assertJsonPath('mapping.Firm', 'company')->assertJsonPath('mapping.Position', 'role');
        $this->assertArrayNotHasKey('import_mapping', $this->getJson($this->base($this->ws, $this->type))->json());
    }

    public function test_bad_mappings_are_refused(): void
    {
        $csv = "Company,Role\nAcme,Analyst\n";
        $this->preview($csv, ['mapping' => ['Nope' => 'company']])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->preview($csv, ['mapping' => ['Role' => 'no_such_field']])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->preview($csv, ['mapping' => ['Role' => 'company']])->assertUnprocessable()
            ->assertJsonPath('errors.file.0', '"Company" and "Role" are both mapped to Company.');
        $this->preview($csv, ['mapping' => '["company"]'])->assertUnprocessable();
    }

    /* ── preview and apply ─────────────────────────────────────────────── */

    public function test_preview_classifies_rows_and_writes_nothing(): void
    {
        $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Acme', 'role' => 'Data Analyst', 'posting_url' => 'https://acme.example/jobs/1']);
        $before = [$this->rows(), RecordChange::count()];

        $csv = self::CSV
            ."Beta Labs,Analyst,Saved,,2027-04-02,,https://beta.example/jobs/2,no\n"  // same as row 3
            .",No company,Saved,,,,,\n";                                             // invalid: company is required
        $r = $this->preview($csv)->assertOk();
        $this->assertSame(['create' => 2, 'update' => 1, 'unchanged' => 0, 'restore' => 0, 'duplicate' => 1, 'invalid' => 1], $r->json('counts'));
        $this->assertSame(['update', 'create', 'create', 'duplicate', 'invalid'], array_column($r->json('rows'), 'action'));
        $this->assertSame([2, 3, 4, 5, 6], array_column($r->json('rows'), 'row'));
        $this->assertSame(['from' => null, 'to' => 'opt_applied'], $r->json('rows.0.changes.stage'));
        $this->assertSame('Company is required.', $r->json('rows.4.errors.company'));
        $this->assertArrayNotHasKey('input', $r->json('rows.0'));

        $this->assertEquals($before, [$this->rows(), RecordChange::count()]);
        $this->assertSame(0, ImportBatch::count());
    }

    public function test_apply_creates_rows_with_the_writers_rules_and_logs_once(): void
    {
        $r = $this->apply(self::CSV)->assertCreated()
            ->assertJsonPath('created_count', 3)->assertJsonPath('updated_count', 0)->assertJsonPath('can_undo', true);

        $acme = Record::where('title', 'Acme')->sole();
        $this->assertSame($r->json('id'), $acme->import_batch_id);
        $this->assertEquals([
            'company' => 'Acme', 'role' => 'Data Analyst', 'stage' => 'opt_applied', 'tags' => ['opt_remote', 'opt_visa'],
            'applied_on' => '2027-03-31', 'salary' => ['min' => '60000.00', 'max' => '75000.00', 'currency' => 'EUR', 'period' => 'year'],
            'posting_url' => 'https://acme.example/jobs/1', 'remote' => true,
        ], $acme->values);
        $this->assertNotNull($acme->getAttributes()['dedup_key']);
        $gamma = Record::where('title', 'Gamma')->sole();
        $this->assertSame('2027-04-03', $gamma->values['applied_on']);
        $this->assertSame('https://gamma.example/careers/3', $gamma->values['posting_url']);
        $this->assertEquals(['min' => '50000.00', 'currency' => 'BDT', 'period' => 'month'], $gamma->values['salary']);

        $this->assertSame(3, RecordChange::where('source', 'import')->where('action', 'created')->count());
        $log = ActivityLog::where('subject_type', 'import_batch')->sole();
        $this->assertSame('records_imported', $log->action);
        $this->assertSame(['record_type_id' => $this->type->id, 'created' => 3, 'updated' => 0, 'restored' => 0], $log->payload);

        $batch = ImportBatch::sole();
        $this->assertSame(hash('sha256', self::CSV), $batch->file_hash);
        $this->assertSame('jobs.csv', $batch->file_name);
    }

    public function test_importing_the_same_file_again_creates_and_updates_nothing(): void
    {
        $this->apply(self::CSV)->assertCreated();
        $rows = $this->rows();
        $changes = RecordChange::count();

        $this->preview(self::CSV)->assertOk()
            ->assertJsonPath('counts.create', 0)->assertJsonPath('counts.update', 0)->assertJsonPath('counts.unchanged', 3)
            ->assertJsonPath('already_imported_at', fn ($v) => $v !== null);
        $this->apply(self::CSV)->assertCreated()->assertJsonPath('created_count', 0)->assertJsonPath('updated_count', 0)
            ->assertJsonPath('can_undo', false);

        $this->assertSame($rows, $this->rows());
        $this->assertSame($changes, RecordChange::count());
    }

    public function test_rows_match_by_external_id_first_then_by_the_duplicate_rule(): void
    {
        $byId = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Old name'], 'job-1');
        $byKey = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Beta Labs', 'role' => 'Analyst', 'posting_url' => 'https://beta.example/jobs/2']);

        $csv = "External ID,Company,Role,Posting URL,Stage\n"
            ."job-1,Acme,Analyst,https://acme.example/1,Applied\n"           // external id wins over everything
            ."job-2,beta labs ,Analyst,https://beta.example/jobs/2?utm_source=x,Offer\n"; // same row by the duplicate rule
        $r = $this->preview($csv)->assertOk();
        $this->assertSame(['update', 'update'], array_column($r->json('rows'), 'action'));
        $this->assertSame([$byId['id'], $byKey['id']], array_column($r->json('rows'), 'record_id'));
        $this->assertSame(['from' => null, 'to' => 'job-2'], $r->json('rows.1.changes._external_id'));

        $this->apply($csv)->assertCreated()->assertJsonPath('updated_count', 2)->assertJsonPath('created_count', 0);
        $this->assertSame('Acme', Record::find($byId['id'])->title);
        $this->assertSame('job-2', Record::find($byKey['id'])->external_id);
        $this->assertSame('opt_offer', Record::find($byKey['id'])->values['stage']);
        $this->assertSame(2, Record::count());
    }

    public function test_the_devboard_id_from_an_export_matches_that_exact_row(): void
    {
        // No external id and no complete duplicate key: only the DevBoard id can find it.
        $row = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Acme']);
        $twin = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Acme']);
        $csv = "Company,Stage,DevBoard ID\nAcme,Offer,{$row['id']}\nNew Co,Saved,not-a-uuid\nOther,Saved,".strtoupper((string) Str::uuid())."\n";

        $r = $this->preview($csv)->assertOk()->assertJsonPath('mapping.DevBoard ID', 'devboard_id');
        $this->assertSame(['update', 'create', 'create'], array_column($r->json('rows'), 'action'));
        $this->apply($csv)->assertCreated()->assertJsonPath('updated_count', 1);
        $this->assertSame('opt_offer', Record::find($row['id'])->values['stage']);
        $this->assertArrayNotHasKey('stage', Record::find($twin['id'])->values);

        // An external id that belongs to another row is not moved.
        $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Owner of x1'], 'x1');
        $this->preview("Company,External ID,DevBoard ID\nAcme,x1,{$row['id']}\n")->assertOk()
            ->assertJsonPath('rows.0.action', 'invalid')->assertJsonPath('rows.0.errors.external_id', 'This external id belongs to another row.');
    }

    public function test_an_archived_row_with_the_same_external_id_is_restored(): void
    {
        $old = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Acme'], 'job-1');
        $this->postJson($this->base($this->ws, $this->type, "/records/{$old['id']}/archive"))->assertOk();

        $csv = "External ID,Company,Stage\njob-1,Acme,Applied\n";
        $this->preview($csv)->assertOk()->assertJsonPath('rows.0.action', 'restore');
        $this->apply($csv)->assertCreated()->assertJsonPath('restored_count', 1);
        $row = Record::find($old['id']);
        $this->assertNull($row->archived_at);
        $this->assertSame('opt_applied', $row->values['stage']);
    }

    public function test_rows_without_a_complete_duplicate_key_still_reimport_onto_themselves(): void
    {
        // No posting URLs: the stored duplicate key is empty, but the same sheet must not duplicate.
        $csv = "Company,Role,Stage\nAcme,Analyst,Applied\nAcme,Engineer,Saved\nBeta,,Saved\n";
        $this->apply($csv)->assertCreated()->assertJsonPath('created_count', 3);
        $this->preview($csv)->assertOk()->assertJsonPath('counts.unchanged', 3)->assertJsonPath('counts.create', 0);

        // Blanks count: Acme / Analyst with a link is a different row from Acme / Analyst without one.
        $this->preview("Company,Role,Posting URL\nAcme,Analyst,https://acme.example/1\n")->assertOk()->assertJsonPath('counts.create', 1);
        // And a changed stage updates the existing row.
        $this->preview("Company,Role,Stage\nAcme,Analyst,Offer\n")->assertOk()->assertJsonPath('rows.0.action', 'update');
    }

    public function test_without_a_duplicate_rule_only_identical_rows_match(): void
    {
        $this->app['auth']->forgetGuards();
        $id = $this->actingAs($this->owner)->postJson($this->base($this->ws), ['name' => 'Notes'])->assertCreated()->json('id');
        $this->type = RecordType::with('fields')->findOrFail($id);
        $this->apply("Name\nSame\nSame\nOther\n")->assertCreated()->assertJsonPath('created_count', 2);
        $this->preview("Name\nSame\nOther\nNew\n")->assertOk()->assertJsonPath('counts.unchanged', 2)->assertJsonPath('counts.create', 1);
    }

    public function test_duplicates_within_the_file_are_reported_once(): void
    {
        $csv = "External ID,Company\nx1,Acme\nx1,Acme again\nx2,Beta\n";
        $r = $this->preview($csv)->assertOk();
        $this->assertSame(['create', 'duplicate', 'create'], array_column($r->json('rows'), 'action'));
        $this->assertSame('Same external id as row 2.', $r->json('rows.1.errors.external_id'));
    }

    public function test_only_mapped_non_empty_cells_update_unless_blank_cells_clear(): void
    {
        $row = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Acme', 'role' => 'Analyst', 'notes' => 'Keep me'], 'job-1');
        $csv = "External ID,Company,Role,Notes\njob-1,Acme,,\n";

        $this->preview($csv)->assertOk()->assertJsonPath('rows.0.action', 'unchanged');
        $this->apply($csv)->assertCreated();
        $this->assertSame('Keep me', Record::find($row['id'])->values['notes']);

        $this->preview($csv, ['blank_clears' => '1'])->assertOk()->assertJsonPath('rows.0.action', 'update');
        $this->apply($csv, ['blank_clears' => '1'])->assertCreated()->assertJsonPath('updated_count', 1);
        $values = Record::find($row['id'])->values;
        $this->assertArrayNotHasKey('notes', $values);
        $this->assertArrayNotHasKey('role', $values);
    }

    /* ── invalid rows, options, dates ──────────────────────────────────── */

    public function test_invalid_rows_block_apply_unless_skipped(): void
    {
        $csv = "Company,Rounds,Contact email\nAcme,2,hr@acme.example\nBeta,many,not-an-email\n";
        $r = $this->preview($csv)->assertOk()->assertJsonPath('counts.invalid', 1);
        $this->assertSame(['rounds', 'contact_email'], array_keys($r->json('rows.1.errors')));

        $this->apply($csv)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(0, Record::count());
        $this->assertSame(0, ImportBatch::count());

        $this->apply($csv, ['skip_invalid' => '1'])->assertCreated()->assertJsonPath('created_count', 1)
            ->assertJsonPath('summary.issues.0.row', 3);
        $this->assertSame(['Acme'], Record::pluck('title')->all());
    }

    public function test_unknown_select_values_are_reported_and_never_added(): void
    {
        $csv = "Company,Stage,Tags\nAcme,Ghosted,Remote | Hybrid\nBeta,Ghosted,\nGamma,Applied,Hybrid\n";
        $r = $this->preview($csv)->assertOk()->assertJsonPath('counts.invalid', 3);
        $this->assertSame([
            ['field' => 'stage', 'label' => 'Stage', 'values' => [['label' => 'Ghosted', 'count' => 2]]],
            ['field' => 'tags', 'label' => 'Tags', 'values' => [['label' => 'Hybrid', 'count' => 2]]],
        ], $r->json('unknown_options'));
        $this->assertSame('"Ghosted" is not an option.', $r->json('rows.0.errors.stage'));

        $this->apply($csv)->assertUnprocessable();
        $options = fn () => array_column(RecordType::find($this->type->id)->fields->firstWhere('key', 'stage')->config['options'], 'label');
        $this->assertNotContains('Ghosted', $options());

        // A manager adds them through the field endpoint; then the rows import.
        $stage = $this->type->fields->firstWhere('key', 'stage');
        $this->patchJson($this->base($this->ws, $this->type, "/fields/{$stage->id}"), ['config' => ['options' => [...$stage->config['options'], ['label' => 'Ghosted']]]])->assertOk();
        $tags = $this->type->fields->firstWhere('key', 'tags');
        $this->patchJson($this->base($this->ws, $this->type, "/fields/{$tags->id}"), ['config' => ['options' => [...$tags->config['options'], ['label' => 'Hybrid']]]])->assertOk();
        $this->apply($csv)->assertCreated()->assertJsonPath('created_count', 3);
        $this->assertContains('Ghosted', $options());
    }

    public function test_ambiguous_dates_ask_for_a_date_order(): void
    {
        $csv = "Company,Applied on\nAcme,04/05/2027\nBeta,31/05/2027\n";
        $r = $this->send('/imports/preview', $csv)->assertOk();
        $this->assertSame(['applied_on'], $r->json('ambiguous_dates'));
        $this->assertSame(['invalid', 'create'], array_column($r->json('rows'), 'action'));

        $this->apply($csv, ['date_order' => 'mdy'])->assertCreated();
        $this->assertSame('2027-04-05', Record::where('title', 'Acme')->sole()->values['applied_on']);
    }

    public function test_cells_guarded_by_our_export_come_back_unchanged(): void
    {
        $this->apply("Company,Notes\nAcme,\"'=1+1\"\n")->assertCreated();
        $this->assertSame('=1+1', Record::sole()->values['notes']);
    }

    public function test_json_files_import(): void
    {
        $json = json_encode([
            ['company' => 'Acme', 'Stage' => 'Applied', 'rounds' => 3, 'remote' => true, 'tags' => ['Remote', 'opt_visa'], 'salary' => ['min' => 60000, 'currency' => 'EUR']],
        ]);
        $this->apply($json, [], 'jobs.json')->assertCreated()->assertJsonPath('format', 'json');
        $this->assertEquals([
            'company' => 'Acme', 'stage' => 'opt_applied', 'rounds' => 3, 'remote' => true, 'tags' => ['opt_remote', 'opt_visa'],
            'salary' => ['min' => '60000.00', 'currency' => 'EUR', 'period' => 'year'],
        ], Record::sole()->values);
    }

    /* ── undo and history ──────────────────────────────────────────────── */

    public function test_undo_archives_created_rows_and_keeps_edited_ones(): void
    {
        $existing = $this->addRecord($this->ws, $this->type, $this->owner, ['company' => 'Acme', 'role' => 'Data Analyst', 'posting_url' => 'https://acme.example/jobs/1']);
        $batch = $this->apply(self::CSV)->assertCreated()->assertJsonPath('created_count', 2)->assertJsonPath('updated_count', 1)->json('id');

        $gamma = Record::where('title', 'Gamma')->sole();
        $this->patchJson($this->base($this->ws, $this->type, "/records/{$gamma->id}"), ['values' => ['notes' => 'Called them'], 'expected_version' => 1])->assertOk();

        $r = $this->postJson($this->base($this->ws, $this->type, "/imports/{$batch}/undo"))->assertOk()
            ->assertJsonPath('archived', 1)->assertJsonPath('kept', [['id' => $gamma->id, 'title' => 'Gamma']])
            ->assertJsonPath('batch.can_undo', false);
        $this->assertNotNull($r->json('batch.undone_at'));

        $this->assertNotNull(Record::where('title', 'Beta Labs')->sole()->archived_at);
        $this->assertNull($gamma->fresh()->archived_at);
        // The update the import made stays.
        $this->assertSame('opt_applied', Record::find($existing['id'])->values['stage']);
        $this->assertNull(Record::find($existing['id'])->archived_at);
        $this->assertSame(1, RecordChange::where('source', 'import_undo')->count());

        $this->postJson($this->base($this->ws, $this->type, "/imports/{$batch}/undo"))->assertUnprocessable()
            ->assertJsonPath('errors.batch.0', 'This import was already undone.');

        // Importing again after an undo restores nothing silently: Beta Labs is archived and
        // matched by its duplicate key only among live rows, so it is created again.
        $this->preview(self::CSV)->assertOk()->assertJsonPath('counts.create', 1)->assertJsonPath('counts.unchanged', 2);
    }

    public function test_undo_expires_after_thirty_days(): void
    {
        $batch = $this->apply(self::CSV)->assertCreated()->json('id');
        $this->travel(31)->days();
        $this->getJson($this->base($this->ws, $this->type, '/imports'))->assertOk()->assertJsonPath('data.0.can_undo', false);
        $this->postJson($this->base($this->ws, $this->type, "/imports/{$batch}/undo"))->assertUnprocessable();
        $this->assertSame(0, Record::whereNotNull('archived_at')->count());
    }

    public function test_history_lists_imports_newest_first(): void
    {
        $this->apply(self::CSV)->assertCreated();
        $this->travel(1)->minutes();
        $this->apply("Company\nDelta\n", [], 'more.csv')->assertCreated();
        $r = $this->getJson($this->base($this->ws, $this->type, '/imports'))->assertOk();
        $this->assertSame(['more.csv', 'jobs.csv'], array_column($r->json('data'), 'file_name'));
        $this->assertSame(['id' => $this->owner->id, 'name' => $this->owner->name], $r->json('data.0.created_by'));
        $this->assertArrayNotHasKey('mapping', $r->json('data.0'));
    }

    /* ── access and limits ─────────────────────────────────────────────── */

    public function test_members_import_and_guests_cannot(): void
    {
        $this->send('/imports', "Company\nAcme\n", [], 'a.csv', $this->member)->assertCreated();
        $this->send('/imports/preview', "Company\nAcme\n", [], 'a.csv', $this->guest)->assertForbidden();
        $this->send('/imports', "Company\nBeta\n", [], 'a.csv', $this->guest)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->guest)->getJson($this->base($this->ws, $this->type, '/imports'))->assertForbidden();
        $this->assertSame(1, Record::count());
    }

    public function test_unverified_users_cannot_import(): void
    {
        $this->member->forceFill(['email_verified_at' => null])->save();
        $this->send('/imports', "Company\nAcme\n", [], 'a.csv', $this->member)->assertForbidden();
        $this->assertSame(0, Record::count());
    }

    public function test_an_archived_tracker_refuses_imports(): void
    {
        $this->postJson($this->base($this->ws, $this->type, '/archive'))->assertOk();
        $this->apply("Company\nAcme\n")->assertUnprocessable()->assertJsonValidationErrors('tracker');
    }

    public function test_file_limits(): void
    {
        $this->preview("Company\n".str_repeat("Acme\n", 5001))->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'The file has more than 5000 rows. Split it into smaller files.');
        $this->preview("Company\n".str_repeat('x', 2 * 1024 * 1024 + 10))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->preview("Company\nCaf\xE9\n")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner)->postJson($this->base($this->ws, $this->type, '/imports/preview'), [])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_previews_and_applies_are_throttled_per_user(): void
    {
        RateLimiter::clear('import-preview');
        for ($i = 0; $i < 20; $i++) {
            $this->preview("Company\nAcme\n")->assertOk();
        }
        $this->preview("Company\nAcme\n")->assertStatus(429);

        for ($i = 0; $i < 10; $i++) {
            $this->apply("Company\nAcme {$i}\n")->assertCreated();
        }
        $this->apply("Company\nOne more\n")->assertStatus(429);
        $this->assertSame(10, ImportBatch::count());

        // Another user has their own allowance.
        $this->send('/imports/preview', "Company\nAcme\n", [], 'a.csv', $this->member)->assertOk();
    }

    public function test_a_batch_from_another_tracker_is_not_found(): void
    {
        $batch = $this->apply("Company\nAcme\n")->assertCreated()->json('id');
        $other = $this->postJson($this->base($this->ws), ['name' => 'Other'])->assertCreated()->json('id');
        $this->postJson("/api/workspaces/{$this->ws->id}/record-types/{$other}/imports/{$batch}/undo")->assertNotFound();
        $this->assertNull(Record::sole()->archived_at);
    }

    public function test_a_300_row_synthetic_spreadsheet_imports_in_one_go(): void
    {
        $lines = ['Company;Role;Stage;Applied on;Salary;Posting URL'];
        for ($i = 1; $i <= 300; $i++) {
            $lines[] = sprintf('Synthetic Co %03d;Analyst %d;%s;%02d.%02d.2027;%dk–%dk EUR;https://jobs.example/%d',
                $i, $i % 7, ['Saved', 'Applied', 'Interviewing', 'Rejected'][$i % 4], $i % 28 + 1, $i % 12 + 1, 40 + $i % 20, 60 + $i % 20, $i);
        }
        $csv = implode("\r\n", $lines)."\r\n";
        $this->preview($csv)->assertOk()->assertJsonPath('counts.create', 300)->assertJsonPath('counts.invalid', 0);
        $this->apply($csv)->assertCreated()->assertJsonPath('created_count', 300);
        $this->assertSame(300, Record::count());
        $this->apply($csv)->assertCreated()->assertJsonPath('created_count', 0)->assertJsonPath('updated_count', 0);
        $this->assertSame(300, Record::count());
    }
}
