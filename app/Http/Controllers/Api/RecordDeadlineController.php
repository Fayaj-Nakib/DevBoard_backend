<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\RecordType;
use App\Models\Workspace;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The dashboard's "Follow-ups & deadlines" card: dates of fields marked for the dashboard
 * (follow-ups, deadlines) that are overdue or due within the window, by the person's local
 * date. Rows in a closed state (Rejected, Awarded, …) and archived rows are left out.
 * One query across every tracker of the workspace.
 */
class RecordDeadlineController extends Controller
{
    use TrackerAccess;

    public const LIMIT = 10;

    public const DAYS = 14;

    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $this->trackerMember($workspace);
        $today = LocalDate::today($request);
        $until = $today->addDays(self::DAYS)->format('Y-m-d');

        $types = RecordType::where('workspace_id', $workspace->id)->whereNull('archived_at')->with('fields')->get();
        $parts = [];
        $bindings = [];
        $labels = [];
        foreach ($types as $type) {
            $live = $type->liveFields();
            // Rows whose select value is a "closed" option are finished: no reminders for them.
            $closed = [];
            foreach ($live as $f) {
                if ($f->type === 'select') {
                    $ids = array_values(array_column(array_filter($f->config['options'] ?? [], fn ($o) => ($o['group'] ?? null) === 'closed'), 'id'));
                    if ($ids !== []) {
                        $closed[$f->key] = $ids;
                    }
                }
            }
            foreach ($live as $f) {
                if ($f->type !== 'date' || empty($f->config['dashboard'])) {
                    continue;
                }
                $labels[$type->id][$f->key] = $f->label;
                $date = "CASE WHEN (r.\"values\"->>?) ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}\$' THEN CAST(r.\"values\"->>? AS date) END";
                $sql = "SELECT r.id, r.title, CAST(? AS uuid) AS record_type_id, CAST(? AS text) AS field_key, ({$date}) AS due
                    FROM records r WHERE r.record_type_id = ? AND r.archived_at IS NULL AND ({$date}) <= CAST(? AS date)";
                // Bindings follow the placeholders in order.
                $b = [$type->id, $f->key, $f->key, $f->key, $type->id, $f->key, $f->key, $until];
                foreach ($closed as $key => $ids) {
                    $sql .= " AND COALESCE(r.\"values\"->>?, '') NOT IN (".implode(',', array_fill(0, count($ids), '?')).')';
                    array_push($b, $key, ...$ids);
                }
                $parts[] = $sql;
                array_push($bindings, ...$b);
            }
        }

        if ($parts === []) {
            return response()->json(['items' => [], 'total' => 0, 'days' => self::DAYS, 'today' => $today->format('Y-m-d')]);
        }

        $rows = DB::select(
            'SELECT d.*, count(*) OVER () AS total FROM ('.implode(' UNION ALL ', $parts).') d ORDER BY d.due, d.title, d.id LIMIT '.self::LIMIT,
            $bindings,
        );
        $byId = $types->keyBy('id');
        $todayStr = $today->format('Y-m-d');

        return response()->json([
            'items' => array_map(function ($r) use ($byId, $labels, $today, $todayStr) {
                $type = $byId[$r->record_type_id];

                return [
                    'record_id' => $r->id,
                    'title' => $r->title,
                    'record_type' => ['id' => $type->id, 'slug' => $type->slug, 'name' => $type->name, 'icon' => $type->icon],
                    'field_key' => $r->field_key,
                    'field_label' => $labels[$type->id][$r->field_key] ?? $r->field_key,
                    'date' => $r->due,
                    'overdue' => $r->due < $todayStr,
                    'days' => (int) $today->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', $r->due, 'UTC'), false),
                ];
            }, $rows),
            'total' => (int) ($rows[0]->total ?? 0),
            'days' => self::DAYS,
            'today' => $todayStr,
        ]);
    }
}
