<?php

namespace Tests\Feature;

use App\Models\Record;
use App\Models\RecordChange;
use App\Models\RecordField;
use App\Models\RecordType;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTrackers;
use Tests\TestCase;

/** Trackers, fields, records, history and saved views through the API. Synthetic data only. */
class RecordApiTest extends TestCase
{
    use BuildsTrackers, RefreshDatabase;

    private Workspace $ws;

    /** @var array<string, User> */
    private array $u;

    private RecordType $type;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ws, $this->u] = $this->workspaceWith(['owner', 'admin', 'member', 'guest']);
        $this->type = $this->jobTracker($this->ws, $this->u['owner']);
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->u[$role]);
    }

    /* ── Trackers and fields ───────────────────────────────────────────── */

    public function test_a_blank_tracker_gets_a_name_field_as_its_title(): void
    {
        $r = $this->as('admin')->postJson($this->base($this->ws), ['name' => 'Reading list'])->assertCreated();
        $this->assertSame('name', $r->json('title_field_key'));
        $this->assertSame('reading-list', $r->json('slug'));
        $this->assertSame([['key' => 'name', 'type' => 'text']], array_map(fn ($f) => ['key' => $f['key'], 'type' => $f['type']], $r->json('fields')));

        // Same name, new slug.
        $this->postJson($this->base($this->ws), ['name' => 'Reading list'])->assertCreated()->assertJsonPath('slug', 'reading-list-2');
    }

    public function test_tracker_structure_is_validated(): void
    {
        $this->as('owner')->postJson($this->base($this->ws), ['name' => 'X', 'fields' => [['label' => 'A', 'type' => 'colour']]])
            ->assertUnprocessable()->assertJsonValidationErrors('fields.0.type');
        $this->postJson($this->base($this->ws), ['name' => 'X', 'title_field_key' => 'n', 'fields' => [['key' => 'n', 'label' => 'N', 'type' => 'number']]])
            ->assertUnprocessable()->assertJsonValidationErrors('title_field_key');
        $this->postJson($this->base($this->ws), ['name' => 'X', 'dedup_fields' => ['notes'], 'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text'], ['key' => 'notes', 'label' => 'Notes', 'type' => 'long_text']]])
            ->assertUnprocessable()->assertJsonValidationErrors('dedup_fields');
        $this->postJson($this->base($this->ws), ['name' => 'X', 'fields' => [['label' => 'S', 'type' => 'select', 'config' => ['options' => ['A', 'a']]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('fields.0.config');
    }

    public function test_only_owners_and_admins_change_structure_and_guests_have_no_access(): void
    {
        $this->as('member')->postJson($this->base($this->ws), ['name' => 'Nope'])->assertForbidden();
        $this->postJson($this->base($this->ws, $this->type, '/fields'), ['label' => 'X', 'type' => 'text'])->assertForbidden();
        $this->patchJson($this->base($this->ws, $this->type), ['name' => 'Renamed'])->assertForbidden();
        $this->getJson($this->base($this->ws))->assertOk(); // members read

        $this->as('guest')->getJson($this->base($this->ws))->assertForbidden();
        $this->getJson($this->base($this->ws, $this->type, '/records'))->assertForbidden();

        $this->as('admin')->patchJson($this->base($this->ws, $this->type), ['name' => 'Jobs'])->assertOk()->assertJsonPath('name', 'Jobs');
    }

    public function test_field_keys_are_stable_and_never_reused(): void
    {
        $f = $this->as('owner')->postJson($this->base($this->ws, $this->type, '/fields'), ['label' => 'Work mode', 'type' => 'select', 'config' => ['options' => ['On-site', 'Remote']]])
            ->assertCreated();
        $this->assertSame('work_mode', $f->json('key'));

        $this->postJson($this->base($this->ws, $this->type, '/fields'), ['label' => 'Work mode', 'type' => 'text'])
            ->assertCreated()->assertJsonPath('key', 'work_mode_2');
        $this->postJson($this->base($this->ws, $this->type, '/fields'), ['label' => 'X', 'key' => 'company', 'type' => 'text'])
            ->assertUnprocessable()->assertJsonValidationErrors('key');

        // Renaming changes the label only.
        $this->patchJson($this->base($this->ws, $this->type, '/fields/'.$f->json('id')), ['label' => 'Arrangement'])
            ->assertOk()->assertJsonPath('key', 'work_mode')->assertJsonPath('label', 'Arrangement');
    }

    public function test_renaming_an_option_touches_no_record_and_used_options_can_only_be_archived(): void
    {
        $rec = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'Acme', 'stage' => 'opt_applied']);
        $stage = $this->type->fields->firstWhere('key', 'stage');
        $options = $stage->config['options'];

        $renamed = $options;
        $renamed[1]['label'] = 'Applied (online)';
        $this->as('admin')->patchJson($this->base($this->ws, $this->type, "/fields/{$stage->id}"), ['config' => ['options' => $renamed]])->assertOk();
        $this->assertSame('opt_applied', Record::find($rec['id'])->values['stage']);

        $without = array_values(array_filter($renamed, fn ($o) => $o['id'] !== 'opt_applied'));
        $this->patchJson($this->base($this->ws, $this->type, "/fields/{$stage->id}"), ['config' => ['options' => $without]])
            ->assertUnprocessable()->assertJsonValidationErrors('config');

        $archived = $renamed;
        $archived[1]['archived'] = true;
        $this->patchJson($this->base($this->ws, $this->type, "/fields/{$stage->id}"), ['config' => ['options' => $archived]])->assertOk();
        // The row keeps its value and can still be edited.
        $this->as('member')->patchJson($this->base($this->ws, $this->type, "/records/{$rec['id']}"), ['values' => ['role' => 'Analyst']])->assertOk();
    }

    public function test_archiving_a_field_keeps_values_and_protects_title_and_dedup_fields(): void
    {
        $rec = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'Acme', 'notes' => 'Keep me']);
        $notes = $this->type->fields->firstWhere('key', 'notes');
        $company = $this->type->fields->firstWhere('key', 'company');
        $role = $this->type->fields->firstWhere('key', 'role');

        $this->as('owner')->postJson($this->base($this->ws, $this->type, "/fields/{$company->id}/archive"))->assertUnprocessable();
        $this->postJson($this->base($this->ws, $this->type, "/fields/{$role->id}/archive"))->assertUnprocessable();

        $this->postJson($this->base($this->ws, $this->type, "/fields/{$notes->id}/archive"))->assertOk();
        $this->as('member')->patchJson($this->base($this->ws, $this->type, "/records/{$rec['id']}"), ['values' => ['notes' => 'x']])
            ->assertUnprocessable()->assertJsonValidationErrors('values.notes');
        $this->assertSame('Keep me', Record::find($rec['id'])->values['notes']);

        $this->as('owner')->postJson($this->base($this->ws, $this->type, "/fields/{$notes->id}/restore"))->assertOk();
        $this->as('member')->getJson($this->base($this->ws, $this->type, "/records/{$rec['id']}"))->assertJsonPath('values.notes', 'Keep me');
    }

    public function test_field_reorder_requires_every_field_once(): void
    {
        $ids = $this->type->fields->pluck('id')->reverse()->values()->all();
        $this->as('admin')->postJson($this->base($this->ws, $this->type, '/fields/reorder'), ['ids' => array_slice($ids, 1)])->assertUnprocessable();
        $this->postJson($this->base($this->ws, $this->type, '/fields/reorder'), ['ids' => $ids])->assertOk();
        $this->assertSame($ids, $this->type->fresh()->fields->pluck('id')->all());
    }

    public function test_type_conversion_is_checked_first_and_applied_atomically_with_history(): void
    {
        $role = $this->type->fields->firstWhere('key', 'role');
        $a = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'A', 'role' => 'Analyst']);
        $b = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'B', 'role' => 'Engineer']);
        $url = $this->base($this->ws, $this->type, "/fields/{$role->id}/convert");
        $only = ['options' => [['id' => 'opt_analyst', 'label' => 'Analyst']]];

        $dry = $this->as('admin')->postJson("{$url}?dry_run=1", ['type' => 'select', 'config' => $only])->assertOk();
        $this->assertFalse($dry->json('applied'));
        $this->assertSame(1, $dry->json('failure_count'));
        $this->assertSame('Engineer', $dry->json('failures.0.value'));

        $this->postJson($url, ['type' => 'select', 'config' => $only])->assertUnprocessable()->assertJsonPath('applied', false);
        $this->assertSame('text', $role->fresh()->type);

        $both = ['options' => [['id' => 'opt_analyst', 'label' => 'Analyst'], ['id' => 'opt_engineer', 'label' => 'Engineer']]];
        $this->postJson($url, ['type' => 'select', 'config' => $both])->assertOk()->assertJsonPath('applied', true)->assertJsonPath('records_to_change', 2);
        $this->assertSame('opt_engineer', Record::find($b['id'])->values['role']);
        $this->assertSame(2, Record::find($a['id'])->version);
        $this->assertSame('converted', RecordChange::where('record_id', $a['id'])->latest('created_at')->first()->action);

        $this->postJson($this->base($this->ws, $this->type, '/fields/'.$this->type->fields->firstWhere('key', 'applied_on')->id.'/convert'), ['type' => 'number'])
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->postJson($this->base($this->ws, $this->type, '/fields/'.$this->type->fields->firstWhere('key', 'company')->id.'/convert'), ['type' => 'long_text'])
            ->assertUnprocessable();
    }

    /* ── Records ───────────────────────────────────────────────────────── */

    public function test_records_are_validated_and_normalised_per_field(): void
    {
        $r = $this->addRecord($this->ws, $this->type, $this->u['member'], [
            'company' => '  Acme  ', 'stage' => 'opt_applied', 'tags' => ['opt_visa', 'opt_remote'],
            'applied_on' => '2027-01-10', 'salary' => ['min' => 60000, 'max' => 75000, 'currency' => 'eur'],
            'fee' => 25, 'rounds' => '3', 'remote' => 'true', 'posting_url' => 'https://jobs.example.com/1',
            'contact_email' => 'HR@Example.com', 'notes' => '',
        ]);
        $this->assertSame('Acme', $r['title']);
        $this->assertSame(['opt_remote', 'opt_visa'], $r['values']['tags']);
        // JSON object key order is not meaningful (jsonb stores its own order): compare sorted, strictly.
        $salary = $r['values']['salary'];
        ksort($salary);
        $this->assertSame(['currency' => 'EUR', 'max' => '75000.00', 'min' => '60000.00', 'period' => 'year'], $salary);
        $this->assertSame(['amount' => '25.00', 'currency' => 'EUR'], $r['values']['fee']);
        $this->assertSame(3, $r['values']['rounds']);
        $this->assertTrue($r['values']['remote']);
        $this->assertSame('hr@example.com', $r['values']['contact_email']);
        $this->assertArrayNotHasKey('notes', $r['values']);
        $this->assertArrayNotHasKey('dedup_key', $r);

        $this->postJson($this->base($this->ws, $this->type, '/records'), ['values' => [
            'stage' => 'Applied', 'posting_url' => 'javascript:alert(1)', 'nope' => 1, 'applied_on' => '2027-02-30',
        ]])->assertUnprocessable()->assertJsonValidationErrors(['values.company', 'values.stage', 'values.posting_url', 'values.nope', 'values.applied_on']);

        $this->postJson($this->base($this->ws, $this->type, '/records'), ['values' => ['company' => 'Big', 'notes' => str_repeat('x', 10000), 'role' => str_repeat('y', 500)] +
            array_fill_keys([], null)])->assertCreated();
    }

    public function test_partial_updates_merge_clear_and_record_history(): void
    {
        $r = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'Acme', 'role' => 'Analyst', 'stage' => 'opt_saved']);
        $url = $this->base($this->ws, $this->type, "/records/{$r['id']}");

        $this->as('admin')->patchJson($url, ['values' => ['stage' => 'opt_applied', 'role' => null], 'expected_version' => 1])
            ->assertOk()->assertJsonPath('values.company', 'Acme')->assertJsonPath('values.stage', 'opt_applied')
            ->assertJsonMissingPath('values.role')->assertJsonPath('version', 2);

        // No change: no new version, no history row.
        $this->patchJson($url, ['values' => ['stage' => 'opt_applied']])->assertOk()->assertJsonPath('version', 2);

        $this->patchJson($url, ['values' => ['company' => null]])->assertUnprocessable()->assertJsonValidationErrors('values.company');

        $show = $this->getJson($url)->assertOk();
        $changes = $show->json('changes');
        $this->assertCount(2, $changes);
        $this->assertSame('updated', $changes[0]['action']);
        $this->assertEquals(['from' => 'opt_saved', 'to' => 'opt_applied'], $changes[0]['changes']['stage']); // jsonb orders keys
        $this->assertEquals(['from' => 'Analyst', 'to' => null], $changes[0]['changes']['role']);
        $this->assertSame('Synthetic admin', $changes[0]['user']['name']);
        $this->assertSame('created', $changes[1]['action']);
    }

    public function test_a_stale_edit_is_refused_with_409(): void
    {
        $r = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'Acme']);
        $url = $this->base($this->ws, $this->type, "/records/{$r['id']}");

        $this->as('member')->patchJson($url, ['values' => ['role' => 'A'], 'expected_version' => 1])->assertOk();
        $this->patchJson($url, ['values' => ['role' => 'B'], 'expected_version' => 1])->assertStatus(409);
        $this->assertSame('A', Record::find($r['id'])->values['role']);
    }

    public function test_duplicates_are_matched_on_the_tracker_rule_not_the_title(): void
    {
        $first = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'Acme GmbH', 'role' => 'Data Analyst', 'posting_url' => 'https://www.jobs.example.com/42?utm_source=li']);
        $this->assertSame([], $first['possible_duplicates']);

        $same = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'ACME gmbh.', 'role' => 'data analyst', 'posting_url' => 'http://jobs.example.com/42/']);
        $this->assertSame($first['id'], $same['possible_duplicates'][0]['id']);

        // Same title, different role: not a duplicate.
        $other = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'Acme GmbH', 'role' => 'Data Engineer', 'posting_url' => 'https://jobs.example.com/42']);
        $this->assertSame([], $other['possible_duplicates']);

        // A missing rule field never matches.
        $partial = $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'Acme GmbH', 'role' => 'Data Analyst']);
        $this->assertSame([], $partial['possible_duplicates']);
        $this->assertNull(Record::find($partial['id'])->dedup_key);

        // Changing the rule recomputes every key.
        $this->as('owner')->patchJson($this->base($this->ws, $this->type), ['dedup_fields' => ['company', 'role']])->assertOk();
        $this->assertSame(Record::find($first['id'])->dedup_key, Record::find($partial['id'])->dedup_key);
    }

    public function test_external_ids_are_unique_per_tracker(): void
    {
        $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => 'A'], 'sheet-row-7');
        $this->postJson($this->base($this->ws, $this->type, '/records'), ['values' => ['company' => 'B'], 'external_id' => 'sheet-row-7'])
            ->assertUnprocessable()->assertJsonValidationErrors('external_id');

        $other = $this->jobTrackerNamed('Second');
        $this->addRecord($this->ws, $other, $this->u['owner'], ['name' => 'B'], 'sheet-row-7');
    }

    private function jobTrackerNamed(string $name): RecordType
    {
        $r = $this->as('owner')->postJson($this->base($this->ws), ['name' => $name])->assertCreated();

        return RecordType::with('fields')->findOrFail($r->json('id'));
    }

    public function test_archive_restore_duplicate_and_bulk(): void
    {
        $ids = collect(range(1, 3))->map(fn ($i) => $this->addRecord($this->ws, $this->type, $this->u['member'], ['company' => "C{$i}", 'stage' => 'opt_saved'], "ext-{$i}")['id']);
        $rec = fn ($id) => $this->base($this->ws, $this->type, "/records/{$id}");

        $this->as('member')->postJson($rec($ids[0]).'/archive')->assertOk()->assertJsonPath('version', 2);
        $this->assertNotNull(Record::find($ids[0])->archived_at);
        $this->postJson($rec($ids[0]).'/restore')->assertOk();

        $copy = $this->postJson($rec($ids[1]).'/duplicate')->assertCreated();
        $this->assertSame('C2', $copy->json('title'));
        $this->assertNull($copy->json('external_id'));

        $this->postJson($this->base($this->ws, $this->type, '/records/bulk'), ['action' => 'set', 'ids' => $ids->all(), 'field' => 'stage', 'value' => 'opt_applied'])
            ->assertOk()->assertJsonPath('updated', 3);
        $this->assertSame(3, Record::where('values->stage', 'opt_applied')->count());

        // All or nothing: one bad value changes no row.
        $this->postJson($this->base($this->ws, $this->type, '/records/bulk'), ['action' => 'set', 'ids' => $ids->all(), 'field' => 'stage', 'value' => 'opt_nope'])
            ->assertUnprocessable();
        $this->assertSame(3, Record::where('values->stage', 'opt_applied')->count());

        $this->postJson($this->base($this->ws, $this->type, '/records/bulk'), ['action' => 'archive', 'ids' => $ids->all()])->assertOk();
        $this->assertSame(3, Record::whereNotNull('archived_at')->count());
        $this->assertSame('bulk', RecordChange::where('record_id', $ids[2])->latest('created_at')->first()->source);
    }

    public function test_limits(): void
    {
        $this->as('member')->postJson($this->base($this->ws, $this->type, '/records/bulk'), ['action' => 'archive', 'ids' => array_fill(0, 201, (string) Str::uuid())])
            ->assertUnprocessable();

        $notes = str_repeat('é', 9000); // 18 KB per field once encoded
        $this->postJson($this->base($this->ws, $this->type, '/records'), ['values' => ['company' => 'Big', 'notes' => $notes, 'role' => 'x']])->assertCreated();

        for ($i = 0; $i < 60 - $this->type->fields->count(); $i++) {
            RecordField::create(['record_type_id' => $this->type->id, 'key' => "extra_{$i}", 'label' => "Extra {$i}", 'type' => 'text', 'position' => 100 + $i]);
        }
        $this->as('owner')->postJson($this->base($this->ws, $this->type, '/fields'), ['label' => 'One too many', 'type' => 'text'])
            ->assertUnprocessable()->assertJsonValidationErrors('label');
    }

    public function test_archived_trackers_refuse_new_rows_and_deletion_needs_archive_and_confirmation(): void
    {
        $this->as('owner')->deleteJson($this->base($this->ws, $this->type), ['confirm_name' => 'Job Applications'])->assertUnprocessable();
        $this->postJson($this->base($this->ws, $this->type, '/archive'))->assertOk();
        $this->as('member')->postJson($this->base($this->ws, $this->type, '/records'), ['values' => ['company' => 'X']])->assertUnprocessable();
        $this->getJson($this->base($this->ws))->assertOk()->assertJsonCount(0);

        $this->as('admin')->deleteJson($this->base($this->ws, $this->type), ['confirm_name' => 'Job Applications'])->assertForbidden();
        $this->as('owner')->deleteJson($this->base($this->ws, $this->type), ['confirm_name' => 'job applications'])->assertUnprocessable();
        $this->deleteJson($this->base($this->ws, $this->type), ['confirm_name' => 'Job Applications'])->assertNoContent();
        $this->assertSame(0, Record::count());
    }

    /* ── Saved views ───────────────────────────────────────────────────── */

    public function test_create_responses_carry_every_column_a_client_needs(): void
    {
        // A create response must match a fresh read, including database defaults such as
        // version, which the client sends back as expected_version on its next edit.
        $created = $this->as('member')->postJson($this->base($this->ws, $this->type, '/records'), ['values' => ['company' => 'Acme']])
            ->assertCreated()->assertJsonPath('version', 1)->json();
        $read = $this->getJson($this->base($this->ws, $this->type, '/records/'.$created['id']))->assertOk()->json();
        foreach (array_diff(array_keys($read), ['changes']) as $key) {
            $this->assertArrayHasKey($key, $created, "record create response lacks {$key}");
            $this->assertEquals($read[$key], $created[$key], "record create response differs on {$key}");
        }
        $this->patchJson($this->base($this->ws, $this->type, '/records/'.$created['id']), [
            'values' => ['role' => 'Analyst'], 'expected_version' => $created['version'],
        ])->assertOk()->assertJsonPath('version', 2);

        $copy = $this->postJson($this->base($this->ws, $this->type, '/records/'.$created['id'].'/duplicate'))
            ->assertCreated()->assertJsonPath('version', 1)->json();
        $this->assertArrayHasKey('archived_at', $copy);

        $this->as('owner');
        $type = $this->postJson($this->base($this->ws), ['name' => 'Scholarships'])->assertCreated()->json();
        $typeRead = $this->getJson($this->base($this->ws).'/'.$type['id'])->assertOk()->json();
        foreach (['id', 'name', 'slug', 'title_field_key', 'dedup_fields', 'archived_at', 'position', 'fields'] as $key) {
            $this->assertArrayHasKey($key, $type, "tracker create response lacks {$key}");
            $this->assertEquals($typeRead[$key], $type[$key], "tracker create response differs on {$key}");
        }

        $field = $this->postJson($this->base($this->ws).'/'.$type['id'].'/fields', ['label' => 'Deadline', 'type' => 'date'])->assertCreated()->json();
        $fieldRead = collect($this->getJson($this->base($this->ws).'/'.$type['id'])->json('fields'))->firstWhere('id', $field['id']);
        foreach (['id', 'key', 'label', 'type', 'config', 'required', 'position', 'archived_at'] as $key) {
            $this->assertArrayHasKey($key, $field, "field create response lacks {$key}");
            $this->assertEquals($fieldRead[$key], $field[$key], "field create response differs on {$key}");
        }
    }

    public function test_saved_views_private_shared_and_default(): void
    {
        $views = $this->base($this->ws, $this->type, '/views');
        $mine = $this->as('member')->postJson($views, [
            'name' => 'Follow-ups', 'columns' => [['key' => 'company', 'width' => 200], ['key' => 'follow_up_on'], ['key' => '_updated_at', 'hidden' => true]],
            'filters' => ['match' => 'all', 'rules' => [['field' => 'follow_up_on', 'op' => 'within_next_days', 'value' => 7]]],
            'sort' => [['field' => 'follow_up_on', 'dir' => 'asc']],
        ])->assertCreated();
        $shared = $this->postJson($views, ['name' => 'Pipeline', 'is_shared' => true])->assertCreated();

        $this->postJson($views, ['name' => 'Bad', 'columns' => [['key' => 'nope']]])->assertUnprocessable()->assertJsonValidationErrors('columns');
        $this->postJson($views, ['name' => 'Bad', 'filters' => ['rules' => [['field' => 'stage', 'op' => 'contains', 'value' => 'x']]]])->assertUnprocessable();
        $this->postJson($views, ['name' => 'Bad', 'sort' => [['field' => 'notes']]])->assertUnprocessable();

        $this->putJson("{$views}/{$mine->json('id')}/default")->assertOk();
        $this->getJson($views)->assertOk()->assertJsonCount(2)->assertJsonPath('0.name', 'Pipeline')->assertJsonPath('1.is_default', true);

        // Others see the shared view only; an admin may edit it but not the private one.
        $this->as('admin')->getJson($views)->assertJsonCount(1);
        $this->patchJson("{$views}/{$mine->json('id')}", ['name' => 'Mine now'])->assertNotFound();
        $this->patchJson("{$views}/{$shared->json('id')}", ['name' => 'Pipeline (team)'])->assertOk();

        // A member cannot edit another member's shared view.
        $other = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->ws->id, 'user_id' => $other->id, 'role' => 'member']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($other)->patchJson("{$views}/{$shared->json('id')}", ['name' => 'x'])->assertForbidden();
        $this->putJson("{$views}/{$shared->json('id')}/default")->assertOk();

        $this->as('member')->deleteJson("{$views}/{$mine->json('id')}")->assertNoContent();
        $this->assertDatabaseMissing('saved_view_defaults', ['user_id' => $this->u['member']->id]);
    }
}
