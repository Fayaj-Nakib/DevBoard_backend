<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\RecordType;
use App\Models\SavedView;
use App\Models\User;
use App\Models\Workspace;
use App\Records\Templates\Templates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsTrackers;
use Tests\TestCase;

/** M5 templates: exact contents, idempotent install, Higher Education setup, default project. */
class RecordTemplateTest extends TestCase
{
    use BuildsTrackers, RefreshDatabase;

    private const FIELD_COUNTS = ['job_applications' => 22, 'global_scholarships' => 22, 'university_applications' => 20];

    private function install(Workspace $ws, string $key, array $body = []): TestResponse
    {
        return $this->postJson("/api/workspaces/{$ws->id}/record-templates/{$key}/install", $body);
    }

    /** What is in the database for a tracker, in a form comparable with its template. */
    private function installed(RecordType $type): array
    {
        $type->load('fields');

        return [
            'fields' => $type->fields->map(fn ($f) => [
                'key' => $f->key, 'type' => $f->type, 'label' => $f->label, 'required' => $f->required,
                'options' => array_column($f->config['options'] ?? [], 'id'),
                'dashboard' => ! empty($f->config['dashboard']),
            ])->all(),
            'views' => SavedView::where('record_type_id', $type->id)->orderBy('position')->get()
                ->map(fn ($v) => ['name' => $v->name, 'filters' => $v->filters, 'shared' => $v->is_shared])->all(),
        ];
    }

    private function expected(string $key): array
    {
        $t = Templates::find($key);

        return [
            'fields' => array_map(fn ($f) => [
                'key' => $f['key'], 'type' => $f['type'], 'label' => $f['label'], 'required' => $f['required'] ?? false,
                'options' => array_column($f['config']['options'] ?? [], 'id'),
                'dashboard' => ! empty($f['config']['dashboard']),
            ], $t->fields('BDT')),
            'views' => array_map(fn ($v) => ['name' => $v['name'], 'filters' => $v['filters'], 'shared' => true], $t->views()),
        ];
    }

    public static function templates(): array
    {
        return array_combine(array_keys(self::FIELD_COUNTS), array_map(fn ($k) => [$k], array_keys(self::FIELD_COUNTS)));
    }

    #[DataProvider('templates')]
    public function test_each_template_installs_exactly_its_fields_options_and_views_and_twice_changes_nothing(string $key): void
    {
        [$ws, $u] = $this->workspaceWith(['owner']);
        $this->actingAs($u['owner']);

        $first = $this->install($ws, $key)->assertCreated();
        $type = RecordType::findOrFail($first->json('id'));
        $this->assertSame($key, $type->template_key);
        $this->assertSame(self::FIELD_COUNTS[$key], $type->fields()->count());
        $this->assertEquals($this->expected($key), $this->installed($type));
        // Only the title column is required: the quick-add row sends nothing else.
        $this->assertSame([$type->title_field_key], $type->fields()->where('required', true)->pluck('key')->all());
        // Every option id in every select field is unique within its field.
        foreach ($type->fields as $f) {
            $ids = array_column($f->config['options'] ?? [], 'id');
            $this->assertSame(array_values(array_unique($ids)), $ids, "{$f->key} has duplicate option ids");
        }

        $snapshot = [$this->installed($type), RecordType::count(), SavedView::count(), $type->fresh()->updated_at];
        $this->install($ws, $key)->assertOk()->assertJsonPath('id', $type->id);
        // Also when the tracker is archived: no second copy appears.
        $type->update(['archived_at' => now()]);
        $this->install($ws, $key)->assertOk()->assertJsonPath('id', $type->id);
        $type->update(['archived_at' => null]);
        $this->assertEquals($snapshot[0], $this->installed($type->fresh()));
        $this->assertSame($snapshot[1], RecordType::count());
        $this->assertSame($snapshot[2], SavedView::count());
    }

    public function test_money_fields_use_bdt_by_default_or_the_chosen_currency(): void
    {
        [$ws, $u] = $this->workspaceWith(['owner']);
        $this->actingAs($u['owner']);
        $jobs = RecordType::findOrFail($this->install($ws, 'job_applications')->json('id'));
        $this->assertSame('BDT', $jobs->fields->firstWhere('key', 'salary_range')->config['currency']);

        $grants = RecordType::findOrFail($this->install($ws, 'global_scholarships', ['currency' => 'eur'])->json('id'));
        $this->assertSame('EUR', $grants->fields->firstWhere('key', 'stipend')->config['currency']);
        $this->install($ws, 'university_applications', ['currency' => 'EURO'])->assertUnprocessable();
    }

    public function test_the_missing_documents_view_finds_rows_whose_ready_documents_do_not_cover_the_required_ones(): void
    {
        [$ws, $u] = $this->workspaceWith(['owner']);
        $this->actingAs($u['owner']);
        $type = RecordType::findOrFail($this->install($ws, 'global_scholarships')->json('id'));
        $rows = [
            'All ready' => ['documents_required' => ['opt_doc_cv', 'opt_doc_transcript'], 'documents_ready' => ['opt_doc_transcript', 'opt_doc_cv', 'opt_doc_passport']],
            'Missing one' => ['documents_required' => ['opt_doc_cv', 'opt_doc_transcript'], 'documents_ready' => ['opt_doc_cv']],
            'Nothing ready' => ['documents_required' => ['opt_doc_cv']],
            'Nothing required' => [],
            'Missing but awarded' => ['documents_required' => ['opt_doc_cv'], 'status' => 'opt_status_awarded'],
        ];
        foreach ($rows as $title => $values) {
            $this->addRecord($ws, $type, $u['owner'], ['scholarship' => $title] + $values + ['status' => 'opt_status_preparing']);
        }

        // The view as the page applies it: its stored filters on the records list.
        $view = SavedView::where('record_type_id', $type->id)->where('name', 'Missing documents')->firstOrFail();
        $url = $this->base($ws, $type, '/records?filters='.urlencode(json_encode($view->filters)));
        $titles = array_column($this->getJson($url)->assertOk()->json('data'), 'title');
        sort($titles);
        $this->assertSame(['Missing one', 'Nothing ready'], $titles);
    }

    public function test_the_operator_only_compares_multi_selects_whose_options_fit(): void
    {
        [$ws, $u] = $this->workspaceWith(['owner']);
        $this->actingAs($u['owner']);
        $type = RecordType::findOrFail($this->install($ws, 'university_applications')->json('id'));
        $url = fn (array $rule) => $this->base($ws, $type, '/records?filters='.urlencode(json_encode(['rules' => [$rule]])));

        $this->getJson($url(['field' => 'documents_ready', 'op' => 'not_superset_of_field', 'value' => 'documents_required']))->assertOk();
        foreach (['notes', 'nope', 'documents_ready', ['documents_required'], "documents_required' OR 1=1"] as $bad) {
            $this->getJson($url(['field' => 'documents_ready', 'op' => 'not_superset_of_field', 'value' => $bad]))->assertUnprocessable();
        }
        // Not a multi_select on the left either.
        $this->getJson($url(['field' => 'notes', 'op' => 'not_superset_of_field', 'value' => 'documents_required']))->assertUnprocessable();
    }

    public function test_listing_templates_shows_what_is_installed_and_guests_and_outsiders_are_refused(): void
    {
        [$ws, $u] = $this->workspaceWith(['owner', 'member', 'guest']);
        $this->actingAs($u['owner']);
        $id = $this->install($ws, 'job_applications')->json('id');

        $this->actingAs($u['member']);
        $list = collect($this->getJson("/api/workspaces/{$ws->id}/record-templates")->assertOk()->json())->keyBy('key');
        $this->assertSame(['job_applications', 'global_scholarships', 'university_applications'], $list->keys()->all());
        $this->assertSame($id, $list['job_applications']['installed']['id']);
        $this->assertNull($list['global_scholarships']['installed']);
        // Members use trackers but do not add them.
        $this->install($ws, 'global_scholarships')->assertForbidden();

        $outsider = User::factory()->create();
        foreach ([$u['guest'], $outsider] as $user) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($user);
            $this->assertContains($this->getJson("/api/workspaces/{$ws->id}/record-templates")->status(), [403, 404]);
            $this->assertContains($this->install($ws, 'global_scholarships')->status(), [403, 404]);
        }
        $this->actingAs($u['owner']);
        $this->install($ws, 'unknown_template')->assertNotFound();
        $this->postJson("/api/workspaces/{$ws->id}/record-templates/Bad-Key/install")->assertNotFound();
        $this->assertSame(1, RecordType::where('workspace_id', $ws->id)->count());
    }

    public function test_higher_education_setup_creates_one_workspace_with_two_trackers_and_refuses_a_second_time(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $before = Workspace::count();

        $res = $this->postJson('/api/higher-education/setup')->assertCreated();
        $this->assertSame($before + 1, Workspace::count());
        $ws = Workspace::findOrFail($res->json('workspace.id'));
        $this->assertSame('Higher Education', $ws->name);
        $this->assertSame('owner', $ws->userRole($user));
        $project = Project::where('workspace_id', $ws->id)->sole();
        $this->assertSame('Application Preparation', $project->name);
        $this->assertGreaterThan(0, $project->statuses()->count());
        $types = RecordType::where('workspace_id', $ws->id)->orderBy('position')->get();
        $this->assertSame(['global_scholarships', 'university_applications'], $types->pluck('template_key')->all());
        $this->assertSame([$project->id, $project->id], $types->pluck('default_project_id')->all());

        $this->postJson('/api/higher-education/setup')->assertStatus(409)->assertJsonPath('workspace_id', $ws->id);
        $this->assertSame($before + 1, Workspace::count());
        $this->assertSame(2, RecordType::count());

        // Unverified accounts cannot create workspaces, here as elsewhere.
        $this->actingAs(User::factory()->unverified()->create());
        $this->postJson('/api/higher-education/setup')->assertForbidden();
        $this->assertSame($before + 1, Workspace::count());
    }

    public function test_the_default_project_is_made_once_named_by_the_template_and_reused(): void
    {
        [$ws, $u] = $this->workspaceWith(['owner', 'member', 'guest']);
        $this->actingAs($u['owner']);
        $type = RecordType::findOrFail($this->install($ws, 'job_applications')->json('id'));
        $custom = $this->jobTracker($ws, $u['owner']);

        $this->actingAs($u['member']);
        $url = $this->base($ws, $type, '/default-project');
        $made = $this->postJson($url)->assertCreated()->assertJsonPath('name', 'Job search');
        $this->postJson($url)->assertOk()->assertJsonPath('id', $made->json('id'));
        $this->assertSame($made->json('id'), $type->fresh()->default_project_id);
        $this->assertSame(1, Project::where('workspace_id', $ws->id)->where('name', 'Job search')->count());

        // A tracker without a template gets "<name> tasks"; an existing project of that name is reused.
        $existing = Project::createFor($ws, $u['owner'], 'Job Applications tasks');
        $this->postJson($this->base($ws, $custom, '/default-project'))->assertCreated()->assertJsonPath('id', $existing->id);

        $this->app['auth']->forgetGuards();
        $this->actingAs($u['guest']);
        $this->postJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create());
        $this->assertContains($this->postJson($url)->status(), [403, 404]);
    }

    public function test_job_applications_fill_in_applied_on_and_build_titles_from_company_and_role(): void
    {
        [$ws, $u] = $this->workspaceWith(['owner']);
        $this->actingAs($u['owner']);
        $type = RecordType::findOrFail($this->install($ws, 'job_applications')->json('id'));
        $today = now('UTC')->addDay()->format('Y-m-d'); // the person is already in tomorrow

        $row = $this->addRecord($ws, $type, $u['owner'], ['company' => 'Synthetic Co', 'role' => 'Engineer', 'stage' => 'opt_stage_saved']);
        $this->assertSame('Synthetic Co · Engineer', $row['title']);
        $this->assertArrayNotHasKey('applied_on', $row['values']);

        $url = $this->base($ws, $type, "/records/{$row['id']}");
        $applied = $this->withHeaders(['X-Local-Date' => $today])
            ->patchJson($url, ['values' => ['stage' => 'opt_stage_applied'], 'version' => $row['version']])->assertOk();
        $this->assertSame($today, $applied->json('values.applied_on'));

        // An applied-on date the person chose is kept.
        $again = $this->addRecord($ws, $type, $u['owner'], ['company' => 'Other Co', 'applied_on' => '2027-01-05']);
        $done = $this->patchJson($this->base($ws, $type, "/records/{$again['id']}"), ['values' => ['stage' => 'opt_stage_applied'], 'version' => $again['version']])->assertOk();
        $this->assertSame('2027-01-05', $done->json('values.applied_on'));
        $this->assertSame('Other Co', $done->json('title'));

        // Changing the title columns recomputes every title.
        $this->patchJson($this->base($ws, $type), ['title_fields' => ['role', 'company']])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('title', 'Engineer · Synthetic Co');
        $this->patchJson($this->base($ws, $type), ['title_fields' => ['notes']])->assertUnprocessable();
        $this->patchJson($this->base($ws, $type), ['title_fields' => ['company', 'role', 'location', 'country']])->assertUnprocessable();
    }
}
