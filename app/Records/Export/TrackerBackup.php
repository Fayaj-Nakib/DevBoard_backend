<?php

namespace App\Records\Export;

use App\Fields\FieldType;
use App\Fields\FieldValueException;
use App\Models\ActivityLog;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordField;
use App\Models\RecordLink;
use App\Models\RecordType;
use App\Models\SavedView;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Records\Dedup;
use App\Records\RecordQuery;
use App\Records\RecordWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Every tracker of a workspace as one JSON document, and its restore into a workspace that has
 * no trackers yet: trackers, fields (archived ones too), shared views, rows (archived ones
 * too) and links. Values are restored exactly as stored; every part is validated first, as
 * the file may have been edited by hand.
 */
final class TrackerBackup
{
    public const FORMAT = 'devboard-tracker-backup';

    public const VERSION = 1;

    public const MAX_RECORDS = 20000;

    public function __construct(private RecordWriter $writer) {}

    public function export(Workspace $workspace): array
    {
        $types = RecordType::where('workspace_id', $workspace->id)->with('fields')->orderBy('position')->orderBy('created_at')->get();
        $ids = Record::whereIn('record_type_id', $types->pluck('id'))->pluck('id');

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => now()->toIso8601String(),
            'workspace' => ['name' => $workspace->name],
            'trackers' => $types->map(fn (RecordType $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'icon' => $t->icon,
                'template_key' => $t->template_key,
                'template_version' => $t->template_version,
                'title_field_key' => $t->title_field_key,
                'title_fields' => $t->title_fields,
                'dedup_fields' => $t->dedup_fields ?? [],
                'archived' => $t->archived_at !== null,
                'default_project_id' => $t->default_project_id,
                'fields' => $t->fields->map(fn (RecordField $f) => [
                    'key' => $f->key, 'label' => $f->label, 'type' => $f->type, 'config' => (object) ($f->config ?? []),
                    'required' => $f->required, 'archived' => $f->archived_at !== null,
                ])->values(),
                'views' => SavedView::where('record_type_id', $t->id)->where('is_shared', true)->orderBy('position')->get()
                    ->map(fn (SavedView $v) => $v->only('name', 'layout', 'columns', 'filters', 'sort', 'search', 'template_key', 'position'))->values(),
                'records' => Record::where('record_type_id', $t->id)->orderBy('created_at')->orderBy('id')->get()
                    ->map(fn (Record $r) => [
                        'id' => $r->id, 'external_id' => $r->external_id, 'title' => $r->title,
                        'archived' => $r->archived_at !== null, 'values' => (object) ($r->values ?? []),
                    ])->values(),
            ])->values(),
            'links' => RecordLink::where('workspace_id', $workspace->id)->whereIn('record_id', $ids)->with('task:id,title')
                ->orderBy('created_at')->get()
                ->map(fn (RecordLink $l) => [
                    'record_id' => $l->record_id, 'target_record_id' => $l->target_record_id,
                    'task_id' => $l->task_id, 'task_title' => $l->task?->title, 'relation' => $l->relation,
                ])->values(),
        ];
    }

    /**
     * @return array{trackers: int, fields: int, views: int, records: int, links: int, links_skipped: int}
     */
    public function restore(Workspace $workspace, array $data, User $user): array
    {
        if (($data['format'] ?? null) !== self::FORMAT || ($data['version'] ?? null) !== self::VERSION) {
            throw ValidationException::withMessages(['file' => 'This is not a DevBoard tracker backup.']);
        }
        if (RecordType::where('workspace_id', $workspace->id)->exists()) {
            throw ValidationException::withMessages(['file' => 'This workspace already has trackers. Restore a backup into a workspace without trackers.']);
        }
        $trackers = $data['trackers'] ?? null;
        if (! is_array($trackers) || ! array_is_list($trackers) || count($trackers) > RecordType::MAX_PER_WORKSPACE) {
            throw ValidationException::withMessages(['file' => 'The backup must list at most '.RecordType::MAX_PER_WORKSPACE.' trackers.']);
        }
        $total = array_sum(array_map(fn ($t) => is_array($t['records'] ?? null) ? count($t['records']) : 0, $trackers));
        if ($total > self::MAX_RECORDS) {
            throw ValidationException::withMessages(['file' => 'The backup has more than '.self::MAX_RECORDS.' rows.']);
        }

        return DB::transaction(function () use ($workspace, $trackers, $data, $user) {
            $counts = ['trackers' => 0, 'fields' => 0, 'views' => 0, 'records' => 0, 'links' => 0, 'links_skipped' => 0];
            $recordIds = []; // backup id => new id

            foreach ($trackers as $i => $t) {
                $where = 'Tracker '.($i + 1);
                if (! is_array($t)) {
                    $this->fail("{$where} is not valid.");
                }
                $type = $this->restoreType($workspace, $t, $i, $user, $where);
                $counts['trackers']++;
                $counts['fields'] += $type->fields->count();
                $counts['views'] += $this->restoreViews($type, $t['views'] ?? [], $user, $where);

                $records = $t['records'] ?? [];
                if (! is_array($records) || ! array_is_list($records)) {
                    $this->fail("{$where}: rows must be a list.");
                }
                $externals = [];
                foreach ($records as $j => $r) {
                    $new = $this->restoreRecord($type, is_array($r) ? $r : [], $user, "{$where}, row ".($j + 1), $externals);
                    if (isset($r['id']) && is_string($r['id'])) {
                        $recordIds[$r['id']] = $new->id;
                    }
                    $counts['records']++;
                }
            }

            $links = $data['links'] ?? [];
            if (! is_array($links) || ! array_is_list($links)) {
                $this->fail('Links must be a list.');
            }
            $seen = [];
            foreach ($links as $l) {
                $from = is_array($l) ? ($recordIds[$l['record_id'] ?? ''] ?? null) : null;
                $relation = is_array($l) && in_array($l['relation'] ?? null, RecordLink::RELATIONS, true) ? $l['relation'] : 'related';
                $target = $from !== null ? ($recordIds[$l['target_record_id'] ?? ''] ?? null) : null;
                $task = $from !== null && $target === null && is_string($l['task_id'] ?? null) && Str::isUuid($l['task_id'])
                    ? Task::whereKey($l['task_id'])->whereHas('project', fn ($q) => $q->where('workspace_id', $workspace->id))->value('id')
                    : null;
                $key = $from.'|'.($target ?? $task);
                if ($from === null || ($target === null && $task === null) || $target === $from || isset($seen[$key])) {
                    $counts['links_skipped']++;

                    continue;
                }
                $seen[$key] = true;
                RecordLink::create([
                    'workspace_id' => $workspace->id, 'record_id' => $from, 'task_id' => $task,
                    'target_record_id' => $target, 'relation' => $relation, 'created_by' => $user->id,
                ]);
                $counts['links']++;
            }

            ActivityLog::create([
                'workspace_id' => $workspace->id,
                'user_id' => $user->id,
                'subject_type' => 'workspace',
                'subject_id' => $workspace->id,
                'action' => 'trackers_restored',
                'payload' => $counts,
                'created_at' => now(),
            ]);

            return $counts;
        });
    }

    private function restoreType(Workspace $workspace, array $t, int $position, User $user, string $where): RecordType
    {
        $name = is_string($t['name'] ?? null) ? trim($t['name']) : '';
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail("{$where} needs a name of at most 80 characters.");
        }
        $fields = $t['fields'] ?? null;
        if (! is_array($fields) || ! array_is_list($fields) || $fields === [] || count($fields) > RecordField::MAX_PER_TYPE) {
            $this->fail("{$where} needs 1 to ".RecordField::MAX_PER_TYPE.' fields.');
        }
        $prepared = [];
        foreach ($fields as $k => $f) {
            $label = is_array($f) && is_string($f['label'] ?? null) ? trim($f['label']) : '';
            $key = is_array($f) ? ($f['key'] ?? null) : null;
            $type = is_array($f) ? FieldType::tryFrom((string) ($f['type'] ?? '')) : null;
            if ($label === '' || mb_strlen($label) > 80 || $type === null || ! is_string($key)
                || ! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key) || isset($prepared[$key])) {
                $this->fail("{$where}, field ".($k + 1).' is not valid.');
            }
            try {
                $config = $type->normaliseConfig(is_array($f['config'] ?? null) ? $f['config'] : []);
            } catch (FieldValueException $e) {
                $this->fail("{$where}, field {$label}: ".$e->getMessage());
            }
            $prepared[$key] = [
                'key' => $key, 'label' => $label, 'type' => $type->value, 'config' => $config,
                'required' => (bool) ($f['required'] ?? false), 'position' => $k,
                'archived_at' => ! empty($f['archived']) ? now() : null,
            ];
        }
        $live = array_filter($prepared, fn ($f) => $f['archived_at'] === null);
        $titleKey = $t['title_field_key'] ?? null;
        if (! is_string($titleKey) || ($live[$titleKey]['type'] ?? null) !== FieldType::Text->value) {
            $this->fail("{$where}: the row title must be a text field.");
        }
        $titleFields = $t['title_fields'] ?? null;
        if ($titleFields !== null && (! is_array($titleFields) || count($titleFields) > 3
            || array_diff($titleFields, array_keys($live)) !== [])) {
            $this->fail("{$where}: the title fields are not valid.");
        }
        $dedup = $t['dedup_fields'] ?? [];
        if (! is_array($dedup) || count($dedup) > Dedup::MAX_FIELDS) {
            $this->fail("{$where}: the duplicate rule is not valid.");
        }
        foreach ($dedup as $key) {
            $ft = FieldType::tryFrom((string) ($live[$key]['type'] ?? ''));
            if ($ft === null || ! $ft->dedupable()) {
                $this->fail("{$where}: the duplicate rule is not valid.");
            }
        }
        $template = $t['template_key'] ?? null;
        $project = is_string($t['default_project_id'] ?? null) && Str::isUuid($t['default_project_id'])
            ? Project::whereKey($t['default_project_id'])->where('workspace_id', $workspace->id)->value('id') : null;

        $type = RecordType::create([
            'workspace_id' => $workspace->id,
            'name' => $name,
            'slug' => RecordType::uniqueSlug($workspace->id, $name),
            'icon' => is_string($t['icon'] ?? null) && preg_match('/^[a-z0-9-]{1,40}$/', $t['icon']) ? $t['icon'] : null,
            'template_key' => is_string($template) && preg_match('/^[a-z_]{1,50}$/', $template) ? $template : null,
            'template_version' => is_int($t['template_version'] ?? null) ? $t['template_version'] : null,
            'title_field_key' => $titleKey,
            'title_fields' => $titleFields === null ? null : array_values($titleFields),
            'dedup_fields' => array_values($dedup),
            'position' => $position,
            'created_by' => $user->id,
            'archived_at' => ! empty($t['archived']) ? now() : null,
            'default_project_id' => $project,
        ]);
        foreach ($prepared as $f) {
            $type->fields()->create($f);
        }

        return $type->load('fields');
    }

    private function restoreViews(RecordType $type, mixed $views, User $user, string $where): int
    {
        if (! is_array($views) || ! array_is_list($views) || count($views) > SavedView::MAX_PER_USER_AND_TYPE) {
            $this->fail("{$where}: views must be a list of at most ".SavedView::MAX_PER_USER_AND_TYPE.'.');
        }
        $keys = $type->liveFields()->keys()->all();
        $query = new RecordQuery($type, CarbonImmutable::today());
        $n = 0;
        foreach ($views as $k => $v) {
            $name = is_array($v) && is_string($v['name'] ?? null) ? trim($v['name']) : '';
            $columns = is_array($v) ? ($v['columns'] ?? null) : null;
            if ($name === '' || mb_strlen($name) > 80 || ($columns !== null && (! is_array($columns)
                || array_diff(array_map(fn ($c) => is_array($c) ? ($c['key'] ?? null) : null, $columns), $keys) !== []))) {
                $this->fail("{$where}, view ".($k + 1).' is not valid.');
            }
            try {
                $spec = $query->validate(['q' => $v['search'] ?? null, 'filters' => $v['filters'] ?? null, 'sort' => $v['sort'] ?? []]);
            } catch (ValidationException) {
                $this->fail("{$where}, view {$name}: its filters or sort do not fit the tracker.");
            }
            $template = $v['template_key'] ?? null;
            SavedView::create([
                'record_type_id' => $type->id,
                'user_id' => $user->id,
                'name' => $name,
                'layout' => 'table',
                'columns' => $columns === null ? null : array_map(fn ($c) => array_filter([
                    'key' => $c['key'],
                    'width' => is_int($c['width'] ?? null) ? max(60, min(800, $c['width'])) : null,
                    'hidden' => isset($c['hidden']) ? (bool) $c['hidden'] : null,
                ], fn ($x) => $x !== null), $columns),
                'filters' => ($v['filters'] ?? null) === null ? null : $spec['filters'],
                'sort' => $spec['sort'],
                'search' => $spec['q'],
                'is_shared' => true,
                'template_key' => is_string($template) && preg_match('/^[a-z_]{1,50}$/', $template) ? $template : null,
                'position' => $k,
            ]);
            $n++;
        }

        return $n;
    }

    private function restoreRecord(RecordType $type, array $r, User $user, string $where, array &$externals): Record
    {
        $raw = $r['values'] ?? null;
        if (! is_array($raw) || (array_is_list($raw) && $raw !== [])) {
            $this->fail("{$where} has no values.");
        }
        // Archived fields keep their values, so every field (archived too) is accepted here.
        $fields = $type->fields->keyBy('key');
        $values = [];
        foreach ($raw as $key => $value) {
            $field = $fields[(string) $key] ?? null;
            if ($field === null) {
                $this->fail("{$where}: {$key} is not a field of this tracker.");
            }
            try {
                $v = $field->fieldType()->normalise($value, $field->config ?? []);
            } catch (FieldValueException $e) {
                $this->fail("{$where}, {$field->label}: ".$e->getMessage());
            }
            if ($v !== null) {
                $values[$field->key] = $v;
            }
        }
        if (strlen((string) json_encode((object) $values)) > Record::MAX_VALUES_BYTES) {
            $this->fail("{$where} is larger than 64 KB.");
        }
        $external = $r['external_id'] ?? null;
        if ($external !== null && (! is_string($external) || mb_strlen($external) > 120 || isset($externals[$external]))) {
            $this->fail("{$where}: the external id is not valid or not unique.");
        }
        if ($external !== null) {
            $externals[$external] = true;
        }

        $record = Record::create([
            'workspace_id' => $type->workspace_id,
            'record_type_id' => $type->id,
            'title' => $type->titleFor($values),
            'values' => (object) $values,
            'external_id' => $external,
            'dedup_key' => Dedup::key($type, $values),
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'archived_at' => ! empty($r['archived']) ? now() : null,
        ]);
        $this->writer->log($record, $user, 'created', 'backup', $this->writer->diff([], $values));

        return $record;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
