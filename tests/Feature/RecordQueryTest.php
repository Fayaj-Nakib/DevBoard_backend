<?php

namespace Tests\Feature;

use App\Models\Record;
use App\Models\RecordType;
use App\Models\User;
use App\Models\Workspace;
use App\Records\Dedup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsTrackers;
use Tests\TestCase;

/** Server-side filtering, search, sorting and pagination. Synthetic data; the clock is pinned. */
class RecordQueryTest extends TestCase
{
    use BuildsTrackers, RefreshDatabase;

    private Workspace $ws;

    private User $me;

    private RecordType $type;

    protected function setUp(): void
    {
        parent::setUp();
        // 23:30 UTC on 9 Jan 2030: a user east of UTC is already on 10 Jan.
        $this->travelTo(now('UTC')->setDate(2030, 1, 9)->setTime(23, 30));
        [$this->ws, $users] = $this->workspaceWith(['owner']);
        $this->me = $users['owner'];
        $this->type = $this->jobTracker($this->ws, $this->me);

        foreach ([
            ['company' => 'Acme', 'role' => 'Data Analyst', 'stage' => 'opt_applied', 'tags' => ['opt_remote'], 'follow_up_on' => '2030-01-09', 'salary' => ['min' => 50000, 'max' => 60000], 'fee' => 10, 'rounds' => 2, 'remote' => true, 'contact_email' => 'jane@acme.test', 'notes' => '50% equity_plan, hire! now C:\\jobs'],
            ['company' => 'Globex', 'role' => 'Engineer', 'stage' => 'opt_interview', 'tags' => ['opt_remote', 'opt_visa'], 'follow_up_on' => '2030-01-10', 'salary' => ['min' => 70000, 'currency' => 'EUR'], 'fee' => 0, 'rounds' => 4],
            ['company' => 'Initech', 'role' => 'Analyst II', 'stage' => 'opt_rejected', 'follow_up_on' => '2030-01-20', 'salary' => ['max' => 45000], 'rounds' => 1],
            ['company' => 'Umbrella', 'stage' => 'opt_saved', 'tags' => ['opt_referral']],
        ] as $values) {
            $this->addRecord($this->ws, $this->type, $this->me, $values);
        }
    }

    private function titles(array $params, array $headers = []): array
    {
        $query = http_build_query(array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $params));
        $response = $this->withHeaders($headers)->getJson($this->base($this->ws, $this->type, '/records').'?'.$query)->assertOk();
        $titles = array_column($response->json('data'), 'title');
        sort($titles);

        return $titles;
    }

    private function filter(string $field, string $op, mixed $value = null, array $headers = []): array
    {
        return $this->titles(['filters' => ['match' => 'all', 'rules' => [array_filter(['field' => $field, 'op' => $op, 'value' => $value], fn ($v) => $v !== null)]]], $headers);
    }

    /** @return array<string, array{string, string, mixed, list<string>}> */
    public static function rules(): array
    {
        return [
            'text contains' => ['role', 'contains', 'analyst', ['Acme', 'Initech']],
            'text not_contains keeps empty' => ['role', 'not_contains', 'analyst', ['Globex', 'Umbrella']],
            'text equals ignores case' => ['role', 'equals', 'ENGINEER', ['Globex']],
            'like wildcards are literal' => ['notes', 'contains', '50%', ['Acme']],
            'underscore is literal' => ['notes', 'contains', '50_', []],
            'escape character is literal' => ['notes', 'contains', 'hire!', ['Acme']],
            'escape character before a wildcard' => ['notes', 'contains', '!%', []],
            'backslash is literal' => ['notes', 'contains', 'c:\\jobs', ['Acme']],
            'not_contains with a backslash' => ['notes', 'not_contains', '\\', ['Globex', 'Initech', 'Umbrella']],
            'email contains' => ['contact_email', 'contains', '@acme', ['Acme']],
            'is_empty' => ['role', 'is_empty', null, ['Umbrella']],
            'not_empty' => ['tags', 'not_empty', null, ['Acme', 'Globex', 'Umbrella']],
            'number gt' => ['rounds', 'gt', 1, ['Acme', 'Globex']],
            'number between' => ['rounds', 'between', [2, 3], ['Acme']],
            'number ne keeps empty' => ['rounds', 'ne', 4, ['Acme', 'Initech', 'Umbrella']],
            'money eq zero' => ['fee', 'eq', '0', ['Globex']],
            'money gte' => ['fee', 'gte', '5.5', ['Acme']],
            'money currency' => ['fee', 'currency_is', 'eur', ['Acme', 'Globex']],
            'range overlaps' => ['salary', 'overlaps', ['55000', '65000'], ['Acme']],
            'range overlaps open min' => ['salary', 'overlaps', ['65000', '90000'], ['Globex']],
            'range overlaps open max' => ['salary', 'overlaps', ['40000', '46000'], ['Initech']],
            'range min_gte' => ['salary', 'min_gte', '60000', ['Globex']],
            'range max_lte' => ['salary', 'max_lte', '50000', ['Initech']],
            'range currency' => ['salary', 'currency_is', 'EUR', ['Globex']],
            'date on' => ['follow_up_on', 'on', '2030-01-10', ['Globex']],
            'date before' => ['follow_up_on', 'before', '2030-01-10', ['Acme']],
            'date between' => ['follow_up_on', 'between', ['2030-01-10', '2030-01-31'], ['Globex', 'Initech']],
            'select is' => ['stage', 'is', 'opt_applied', ['Acme']],
            'select is_not keeps empty' => ['stage', 'is_not', 'opt_applied', ['Globex', 'Initech', 'Umbrella']],
            'select any of' => ['stage', 'is_any_of', ['opt_applied', 'opt_interview'], ['Acme', 'Globex']],
            'select none of' => ['stage', 'is_none_of', ['opt_rejected', 'opt_saved'], ['Acme', 'Globex']],
            'multi has_any' => ['tags', 'has_any', ['opt_visa', 'opt_referral'], ['Globex', 'Umbrella']],
            'multi has_all' => ['tags', 'has_all', ['opt_remote', 'opt_visa'], ['Globex']],
            'multi has_none' => ['tags', 'has_none', ['opt_remote'], ['Initech', 'Umbrella']],
            'checkbox true' => ['remote', 'is_true', null, ['Acme']],
            'checkbox false includes unset' => ['remote', 'is_false', null, ['Globex', 'Initech', 'Umbrella']],
            'system title' => ['_title', 'contains', 'glob', ['Globex']],
            'system created on' => ['_created_at', 'on', '2030-01-09', ['Acme', 'Globex', 'Initech', 'Umbrella']],
        ];
    }

    #[DataProvider('rules')]
    public function test_each_operator(string $field, string $op, mixed $value, array $expected): void
    {
        $this->assertSame($expected, $this->filter($field, $op, $value));
    }

    public function test_relative_dates_follow_the_users_local_day(): void
    {
        // UTC is still 9 Jan.
        $this->assertSame(['Acme'], $this->filter('follow_up_on', 'within_next_days', 0));
        $this->assertSame([], $this->filter('follow_up_on', 'past_due'));
        // The user's local date is 10 Jan: Acme's follow-up is now past due.
        $local = ['X-Local-Date' => '2030-01-10'];
        $this->assertSame(['Acme'], $this->filter('follow_up_on', 'past_due', null, $local));
        $this->assertSame(['Globex'], $this->filter('follow_up_on', 'within_next_days', 0, $local));
        $this->assertSame(['Globex', 'Initech'], $this->filter('follow_up_on', 'within_next_days', 10, $local));
        // Looking back: today and the days before it, never the future.
        $this->assertSame(['Globex'], $this->filter('follow_up_on', 'within_last_days', 0, $local));
        $this->assertSame(['Acme', 'Globex'], $this->filter('follow_up_on', 'within_last_days', 1, $local));
        $this->assertSame(['Acme'], $this->filter('follow_up_on', 'within_last_days', 0, ['X-Local-Date' => '2030-01-09']));
    }

    public function test_match_any_and_combined_rules(): void
    {
        $this->assertSame(['Acme', 'Umbrella'], $this->titles(['filters' => ['match' => 'any', 'rules' => [
            ['field' => 'stage', 'op' => 'is', 'value' => 'opt_applied'],
            ['field' => 'tags', 'op' => 'has_any', 'value' => ['opt_referral']],
        ]]]));
        $this->assertSame(['Globex'], $this->titles(['filters' => ['match' => 'all', 'rules' => [
            ['field' => 'tags', 'op' => 'has_any', 'value' => ['opt_remote']],
            ['field' => 'rounds', 'op' => 'gte', 'value' => 3],
        ]]]));
    }

    public function test_search_covers_title_text_fields_and_option_labels(): void
    {
        $this->assertSame(['Globex'], $this->titles(['q' => 'globex']));
        $this->assertSame(['Acme', 'Initech'], $this->titles(['q' => 'ANALYST']));
        $this->assertSame(['Globex'], $this->titles(['q' => 'interview'])); // the stage label "Interviewing"
        $this->assertSame(['Acme'], $this->titles(['q' => 'jane@']));
        $this->assertSame(['Acme'], $this->titles(['q' => '%']));   // a literal %, found in "50% equity"
        $this->assertSame([], $this->titles(['q' => 'zz%']));
        // Neither the escape character nor a backslash may break the query or act as a wildcard.
        $this->assertSame(['Acme'], $this->titles(['q' => 'hire!']));
        $this->assertSame(['Acme'], $this->titles(['q' => 'C:\\jobs']));
        $this->assertSame([], $this->titles(['q' => '!_']));
        $this->assertSame([], $this->titles(['q' => "\\'"]));
    }

    public function test_search_matches_multi_select_labels_and_combines_with_filters_and_sort(): void
    {
        $this->assertSame(['Globex'], $this->titles(['q' => 'visa']));        // a multi-select label
        $this->assertSame(['Umbrella'], $this->titles(['q' => 'REFERRAL']));
        $this->assertSame(['Acme', 'Globex'], $this->titles(['q' => 'remote'])); // the "Remote" tag; "Remote OK" is a checkbox, not searched
        $this->assertSame(['Acme', 'Initech'], $this->titles(['q' => 'analyst', 'sort' => 'follow_up_on:desc']));

        // Search plus text and date filters plus a sort: every clause binds its own parameters.
        $this->assertSame(['Acme'], $this->titles([
            'q' => 'analyst',
            'filters' => ['match' => 'all', 'rules' => [
                ['field' => 'notes', 'op' => 'contains', 'value' => 'equity'],
                ['field' => 'role', 'op' => 'not_contains', 'value' => 'II'],
                ['field' => 'follow_up_on', 'op' => 'before', 'value' => '2030-01-15'],
            ]],
            'sort' => 'stage:asc,_title:desc',
        ]));
        $this->assertSame(['Acme', 'Initech'], $this->titles([
            'q' => 'analyst',
            'filters' => ['match' => 'any', 'rules' => [
                ['field' => 'stage', 'op' => 'is', 'value' => 'opt_rejected'],
                ['field' => 'tags', 'op' => 'has_any', 'value' => ['opt_remote']],
            ]],
        ]));
    }

    public function test_search_input_is_only_ever_a_bound_parameter(): void
    {
        $needle = "zq'x\\\\'; DROP TABLE records; --";
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query;
        });

        $this->assertSame([], $this->titles([
            'q' => $needle,
            'filters' => ['match' => 'any', 'rules' => [
                ['field' => 'notes', 'op' => 'contains', 'value' => $needle],
                ['field' => 'role', 'op' => 'not_contains', 'value' => $needle],
                ['field' => 'company', 'op' => 'equals', 'value' => $needle],
            ]],
        ]));
        $this->assertTrue(Schema::hasTable('records'));

        $records = array_filter($queries, fn ($q) => str_contains($q->sql, '"records"'));
        $this->assertNotEmpty($records);
        foreach ($records as $query) {
            $this->assertStringNotContainsStringIgnoringCase('drop table', $query->sql, 'user input reached the SQL text');
            // Every literal in the SQL is ours. None may contain a backslash: PDO on PHP 8.3 reads
            // \' as an escaped quote and loses the placeholders after it (SQLSTATE HY093).
            preg_match_all("/'(?:[^']|'')*'/", $query->sql, $literals);
            foreach ($literals[0] as $literal) {
                $this->assertStringNotContainsString('\\', $literal, "backslash in SQL literal {$literal}");
            }
            $placeholders = substr_count(preg_replace("/'(?:[^']|'')*'/", "''", $query->sql), '?');
            $this->assertSame(count($query->bindings), $placeholders, 'placeholders and bindings differ: '.$query->sql);
        }
        $bound = array_merge(...array_map(fn ($q) => array_map('strval', $q->bindings), $records));
        $this->assertNotEmpty(array_filter($bound, fn ($b) => stripos($b, 'drop table') !== false), 'the search should be sent as a binding');
    }

    public function test_sorting_puts_empty_values_last_and_selects_in_workflow_order(): void
    {
        $order = fn (string $sort) => array_column($this->getJson($this->base($this->ws, $this->type, '/records').'?sort='.$sort)->assertOk()->json('data'), 'title');

        $this->assertSame(['Acme', 'Globex', 'Initech', 'Umbrella'], $order('follow_up_on:asc'));
        $this->assertSame(['Initech', 'Globex', 'Acme', 'Umbrella'], $order('follow_up_on:desc'));
        $this->assertSame(['Umbrella', 'Acme', 'Globex', 'Initech'], $order('stage:asc'));    // Saved, Applied, Interviewing, Rejected
        $this->assertSame(['Acme', 'Globex'], array_slice($order('salary:asc'), 0, 2)); // by minimum; rows without one last
        $this->assertSame(['Globex', 'Acme', 'Initech', 'Umbrella'], $order('rounds:desc'));
        $this->assertSame(['Acme', 'Globex', 'Initech', 'Umbrella'], $order('_title:asc'));
        $this->assertSame(['Acme', 'Globex', 'Initech', 'Umbrella'], $order('remote:desc,_title:asc'));
    }

    public function test_pagination_and_field_selection(): void
    {
        $r = $this->getJson($this->base($this->ws, $this->type, '/records').'?sort=_title:asc&per_page=3&page=2&fields=stage')->assertOk();
        $this->assertSame(['total' => 4, 'page' => 2, 'per_page' => 3, 'last_page' => 2], $r->json('meta'));
        $this->assertSame('Umbrella', $r->json('data.0.title'));
        $this->assertEqualsCanonicalizing(['company', 'stage'], array_keys($r->json('data.0.values')));
    }

    public function test_archived_rows_are_hidden_unless_asked_for(): void
    {
        $id = Record::where('title', 'Initech')->value('id');
        $this->postJson($this->base($this->ws, $this->type, "/records/{$id}/archive"))->assertOk();

        $this->assertSame(['Acme', 'Globex', 'Umbrella'], $this->titles([]));
        $this->assertSame(['Initech'], $this->titles(['archived' => 'only']));
        $this->assertCount(4, $this->titles(['archived' => 'include']));
    }

    public function test_invalid_specs_are_rejected_without_reaching_the_database(): void
    {
        $url = $this->base($this->ws, $this->type, '/records');
        foreach ([
            'filters='.urlencode('{bad json'),
            'filters='.urlencode(json_encode(['rules' => [['field' => 'nope', 'op' => 'is']]])),
            'filters='.urlencode(json_encode(['rules' => [['field' => 'stage', 'op' => 'gt', 'value' => 1]]])),
            'filters='.urlencode(json_encode(['rules' => [['field' => 'stage', 'op' => 'is', 'value' => 'opt_unknown']]])),
            'filters='.urlencode(json_encode(['rules' => [['field' => 'follow_up_on', 'op' => 'on', 'value' => "2030-01-01' OR 1=1 --"]]])),
            'filters='.urlencode(json_encode(['rules' => [['field' => 'fee', 'op' => 'gt', 'value' => '1e9']]])),
            'filters='.urlencode(json_encode(['match' => 'some', 'rules' => []])),
            'filters='.urlencode(json_encode(['rules' => array_fill(0, 21, ['field' => 'role', 'op' => 'is_empty'])])),
            'sort=notes:asc', 'sort=tags:asc', 'sort=company:sideways', 'sort=a,b,c,d',
            'per_page=500', 'page=0', 'archived=all', 'fields=nope', 'q='.str_repeat('x', 201),
        ] as $qs) {
            $this->getJson("{$url}?{$qs}")->assertUnprocessable();
        }
    }

    public function test_corrupt_stored_values_never_break_a_query(): void
    {
        // Values are normalised on write; this simulates a bad row written by other means.
        DB::table('records')->where('title', 'Umbrella')->update(['values' => json_encode([
            'company' => 'Umbrella', 'rounds' => 'many', 'follow_up_on' => 'soon', 'fee' => ['amount' => 'lots'],
        ])]);

        $this->assertSame(['Acme', 'Globex'], $this->filter('rounds', 'gt', 1));
        $this->assertSame(['Initech'], $this->filter('follow_up_on', 'after', '2030-01-15'));
        $this->assertSame(['Acme'], $this->filter('fee', 'gt', '1'));
        $this->getJson($this->base($this->ws, $this->type, '/records').'?sort=follow_up_on:asc,rounds:desc,fee:asc')->assertOk();
    }

    public function test_two_thousand_records_filter_and_sort_quickly(): void
    {
        $now = now();
        $stages = ['opt_saved', 'opt_applied', 'opt_interview', 'opt_offer', 'opt_rejected'];
        $rows = [];
        for ($i = 0; $i < 2000; $i++) {
            $values = [
                'company' => 'Company '.$i, 'role' => $i % 3 ? 'Analyst' : 'Engineer', 'stage' => $stages[$i % 5],
                'follow_up_on' => $now->copy()->addDays($i % 60)->format('Y-m-d'), 'rounds' => $i % 7,
                'salary' => ['min' => (string) (40000 + $i * 10).'.00', 'currency' => 'BDT', 'period' => 'year'],
            ];
            $rows[] = [
                'id' => (string) Str::uuid(), 'workspace_id' => $this->ws->id, 'record_type_id' => $this->type->id,
                'title' => $values['company'], 'values' => json_encode($values), 'dedup_key' => Dedup::key($this->type, $values),
                'version' => 1, 'created_by' => $this->me->id, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('records')->insert($chunk);
        }
        DB::statement('ANALYZE records');

        $filters = json_encode(['match' => 'all', 'rules' => [
            ['field' => 'stage', 'op' => 'is_any_of', 'value' => ['opt_applied', 'opt_interview']],
            ['field' => 'follow_up_on', 'op' => 'within_next_days', 'value' => 30],
        ]]);
        $url = $this->base($this->ws, $this->type, '/records').'?filters='.urlencode($filters).'&sort=follow_up_on:asc,salary:desc&q=analyst';

        $this->getJson($url)->assertOk(); // warm-up
        $timings = [];
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            $response = $this->getJson($url)->assertOk();
            $timings[] = (hrtime(true) - $start) / 1e6;
        }
        $this->assertGreaterThan(0, $response->json('meta.total'));
        $this->assertCount(50, $response->json('data'));

        // The budget is 300 ms locally; CI runners are slower and shared, so the gate is wider.
        $budget = (float) (getenv('RECORD_QUERY_BUDGET_MS') ?: 1000);
        fwrite(STDERR, sprintf("\n[perf] 2,000 records, 2 filters + search + 2 sorts: median %.0f ms\n", $this->median($timings)));
        $this->assertLessThan($budget, $this->median($timings));
    }

    private function median(array $xs): float
    {
        sort($xs);

        return $xs[intdiv(count($xs), 2)];
    }
}
