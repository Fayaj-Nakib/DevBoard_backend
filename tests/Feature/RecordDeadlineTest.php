<?php

namespace Tests\Feature;

use App\Models\Record;
use App\Models\RecordType;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTrackers;
use Tests\TestCase;

/** The dashboard's "Follow-ups & deadlines" card (M5), by the person's local date. */
class RecordDeadlineTest extends TestCase
{
    use BuildsTrackers, RefreshDatabase;

    private Workspace $ws;

    private array $u;

    private RecordType $jobs;

    protected function setUp(): void
    {
        parent::setUp();
        // 23:30 UTC on 10 March: some people are already on 11 March.
        CarbonImmutable::setTestNow('2027-03-10 23:30:00');
        [$this->ws, $this->u] = $this->workspaceWith(['owner', 'member', 'guest']);
        $this->actingAs($this->u['owner']);
        $this->jobs = RecordType::findOrFail($this->postJson("/api/workspaces/{$this->ws->id}/record-templates/job_applications/install")->assertCreated()->json('id'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function row(array $values, ?RecordType $type = null): array
    {
        return $this->addRecord($this->ws, $type ?? $this->jobs, $this->u['owner'], $values);
    }

    private function card(?string $localDate = null, ?User $as = null): array
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($as ?? $this->u['member'])
            ->withHeaders($localDate ? ['X-Local-Date' => $localDate] : [])
            ->getJson("/api/workspaces/{$this->ws->id}/record-deadlines")->assertOk()->json();
    }

    public function test_the_card_lists_overdue_and_upcoming_dates_and_skips_closed_archived_and_far_rows(): void
    {
        $this->row(['company' => 'Overdue follow-up', 'follow_up_on' => '2027-03-01', 'stage' => 'opt_stage_applied']);
        $this->row(['company' => 'Due today', 'deadline' => '2027-03-10']);
        $this->row(['company' => 'In two weeks', 'follow_up_on' => '2027-03-24']);
        $this->row(['company' => 'Too far', 'follow_up_on' => '2027-03-25']);
        $this->row(['company' => 'Rejected', 'follow_up_on' => '2027-03-05', 'stage' => 'opt_stage_rejected']);
        $this->row(['company' => 'Not on the dashboard', 'applied_on' => '2027-03-09']);
        $gone = $this->row(['company' => 'Archived', 'follow_up_on' => '2027-03-05']);
        Record::whereKey($gone['id'])->update(['archived_at' => now()]);

        $card = $this->card('2027-03-10');
        $this->assertSame('2027-03-10', $card['today']);
        $this->assertSame(3, $card['total']);
        $this->assertSame(['Overdue follow-up', 'Due today', 'In two weeks'], array_column($card['items'], 'title'));
        $this->assertSame([true, false, false], array_column($card['items'], 'overdue'));
        $this->assertSame([-9, 0, 14], array_column($card['items'], 'days'));
        $this->assertSame(['Follow-up date', 'Application deadline', 'Follow-up date'], array_column($card['items'], 'field_label'));
        $this->assertSame('job_applications', RecordType::find($card['items'][0]['record_type']['id'])->template_key);
    }

    public function test_the_card_follows_the_local_date_across_midnight(): void
    {
        $this->row(['company' => 'Due 10 March', 'follow_up_on' => '2027-03-10']);
        $this->row(['company' => 'Due 25 March', 'follow_up_on' => '2027-03-25']);

        // Still 10 March locally (UTC, or west of it).
        $before = $this->card('2027-03-10');
        $this->assertSame(['Due 10 March'], array_column($before['items'], 'title'));
        $this->assertSame([false], array_column($before['items'], 'overdue'));
        $this->assertSame($before, $this->card()); // no header: the server's UTC date

        // Already 11 March locally (east of UTC): yesterday's follow-up is overdue, and 25 March comes into the window.
        $after = $this->card('2027-03-11');
        $this->assertSame(['Due 10 March', 'Due 25 March'], array_column($after['items'], 'title'));
        $this->assertSame([true, false], array_column($after['items'], 'overdue'));
        $this->assertSame([-1, 14], array_column($after['items'], 'days'));

        // A local date more than a day from UTC is not believed.
        $this->assertSame($before, $this->card('2027-03-20'));
    }

    public function test_the_card_covers_every_tracker_and_is_capped(): void
    {
        $this->postJson("/api/workspaces/{$this->ws->id}/record-templates/global_scholarships/install")->assertCreated();
        $grants = RecordType::where('template_key', 'global_scholarships')->sole();
        $this->row(['scholarship' => 'Grant deadline', 'deadline' => '2027-03-12', 'internal_deadline' => '2027-03-11', 'status' => 'opt_status_preparing'], $grants);
        $this->row(['scholarship' => 'Grant awarded', 'deadline' => '2027-03-12', 'status' => 'opt_status_awarded'], $grants);
        for ($i = 1; $i <= 12; $i++) {
            $this->row(['company' => sprintf('Job %02d', $i), 'follow_up_on' => '2027-03-1'.($i % 5)]);
        }

        $card = $this->card('2027-03-10');
        $this->assertSame(14, $card['total']);
        $this->assertCount(10, $card['items']);
        // Both of the grant's dates appear, each under its own label; the awarded one is closed.
        $grantItems = array_values(array_filter($card['items'], fn ($i) => $i['title'] === 'Grant deadline'));
        $this->assertSame(['My target date', 'Deadline'], array_column($grantItems, 'field_label'));
        $this->assertNotContains('Grant awarded', array_column($card['items'], 'title'));
        $dates = array_column($card['items'], 'date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);

        // An archived tracker drops out.
        $grants->update(['archived_at' => now()]);
        $this->assertSame(12, $this->card('2027-03-10')['total']);
    }

    public function test_a_workspace_without_dashboard_dates_answers_empty_and_guests_and_outsiders_are_refused(): void
    {
        [$empty, $e] = $this->workspaceWith(['owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($e['owner'])->getJson("/api/workspaces/{$empty->id}/record-deadlines")->assertOk()
            ->assertJsonPath('items', [])->assertJsonPath('total', 0);

        $this->row(['company' => 'Secret', 'follow_up_on' => '2027-03-10']);
        foreach ([$this->u['guest'], $e['owner']] as $user) {
            $this->app['auth']->forgetGuards();
            $res = $this->actingAs($user)->getJson("/api/workspaces/{$this->ws->id}/record-deadlines");
            $this->assertContains($res->status(), [403, 404]);
            $this->assertStringNotContainsString('Secret', (string) $res->getContent());
        }
    }
}
