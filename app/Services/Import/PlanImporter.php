<?php

namespace App\Services\Import;

use App\Models\Label;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Idempotent JSON plan import (statuses, milestones, sprints, tasks).
 *
 * Reconciliation rules — the same code path runs for preview and apply, so a
 * preview is exactly what apply will do:
 *
 *  - Every source record gets a stable key: its `external_id`, else its `id`,
 *    else (tasks only) a hash of its normalised title. Keys are stored in
 *    `external_id`, unique per project.
 *  - A record whose key already exists in the project is MATCHED. Nothing about
 *    it is changed — status, progress, dates and user edits are preserved.
 *    Field differences against the source are reported as CONFLICTS (the
 *    existing value is kept).
 *  - A record with no key match is matched by name/title against records that
 *    have no external_id yet. Exactly one candidate → it is LINKED (only its
 *    external_id is set). Several candidates → AMBIGUOUS: never guessed.
 *  - Anything else is CREATED.
 *  - Ambiguous statuses/milestones/sprints block apply, because task
 *    associations would be guesswork. Ambiguous tasks are skipped and reported.
 *
 * Re-running an applied import therefore creates nothing.
 */
class PlanImporter
{
    public const MAX_TASKS = 5000;

    public const MAX_ERRORS = 50;

    private const TASK_STATUS_SLUGS = ['todo', 'in_progress', 'in_review', 'done'];

    private const PRIORITIES = ['low', 'medium', 'high'];

    private const LABEL_COLORS = ['#3B82F6', '#10B981', '#F59E0B', '#EF4444', '#8B5CF6', '#EC4899', '#14B8A6', '#F97316', '#6366F1', '#84CC16'];

    private const SPRINT_STATUS = [
        'planning' => 'planning', 'planned' => 'planning',
        'active' => 'active',
        'completed' => 'completed', 'complete' => 'completed', 'closed' => 'completed', 'done' => 'completed',
    ];

    private const MILESTONE_STATUS = [
        'open' => 'open', 'planned' => 'open', 'active' => 'open',
        'closed' => 'closed', 'completed' => 'closed', 'done' => 'closed',
    ];

    /** @var list<string> */
    private array $errors = [];

    // ── Parsing & validation ────────────────────────────────────────────────

    /**
     * Decode and validate a JSON plan. Returns a normalised plan.
     *
     * @throws ImportValidationException
     */
    public function parse(string $content): array
    {
        $this->errors = [];
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content); // strip UTF-8 BOM

        try {
            $data = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ImportValidationException(['File is not valid JSON: '.$e->getMessage()]);
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new ImportValidationException(['Top level must be a JSON object with "statuses", "milestones", "sprints" and/or "tasks" arrays.']);
        }

        foreach (['statuses', 'milestones', 'sprints', 'tasks'] as $section) {
            if (isset($data[$section]) && ! (is_array($data[$section]) && array_is_list($data[$section]))) {
                $this->errors[] = "\"{$section}\" must be an array.";
            }
        }
        if ($this->errors) {
            throw new ImportValidationException($this->errors);
        }

        if (empty($data['tasks']) && empty($data['sprints']) && empty($data['milestones']) && empty($data['statuses'])) {
            throw new ImportValidationException(['File contains no statuses, milestones, sprints or tasks.']);
        }
        if (count($data['tasks'] ?? []) > self::MAX_TASKS) {
            throw new ImportValidationException(['Too many tasks in one file (max '.self::MAX_TASKS.').']);
        }

        $plan = ['statuses' => [], 'milestones' => [], 'sprints' => [], 'tasks' => []];

        foreach ($data['statuses'] ?? [] as $i => $s) {
            $p = "statuses[{$i}]";
            if (! $this->isObject($s, $p)) {
                continue;
            }
            $name = $this->str($s, 'name', $p, 255, true);
            $plan['statuses'][] = [
                'ref' => $this->ref($s, $p),
                'name' => $name,
                'slug' => $this->str($s, 'slug', $p, 255) ?? ($name !== null ? Str::slug($name, '_') : null),
                'color' => $this->color($s, $p),
                'position' => $this->int($s, 'position', $p, 0, 100000) ?? 99,
                'is_done' => (bool) ($s['is_done'] ?? false),
            ];
        }

        foreach ($data['milestones'] ?? [] as $i => $m) {
            $p = "milestones[{$i}]";
            if (! $this->isObject($m, $p)) {
                continue;
            }
            $name = $this->str($m, 'name', $p, 255, true);
            $plan['milestones'][] = [
                'ref' => $this->ref($m, $p),
                'key' => $this->key($m, $p, $name !== null ? 'name:'.sha1($this->norm($name)) : null),
                'name' => $name,
                'description' => $this->str($m, 'description', $p, 65535),
                'due_date' => $this->date($m, 'due_date', $p),
                'status' => $this->enum($m, 'status', $p, self::MILESTONE_STATUS, 'open'),
            ];
        }

        foreach ($data['sprints'] ?? [] as $i => $s) {
            $p = "sprints[{$i}]";
            if (! $this->isObject($s, $p)) {
                continue;
            }
            $name = $this->str($s, 'name', $p, 255, true);
            $start = $this->date($s, 'start_date', $p);
            $end = $this->date($s, 'end_date', $p);
            if ($start && $end && $start > $end) {
                $this->errors[] = "{$p}: start_date ({$start}) is after end_date ({$end}).";
            }
            $plan['sprints'][] = [
                'ref' => $this->ref($s, $p),
                'key' => $this->key($s, $p, $name !== null ? 'name:'.sha1($this->norm($name)) : null),
                'name' => $name,
                'goal' => $this->str($s, 'goal', $p, 65535),
                'start_date' => $start,
                'end_date' => $end,
                'status' => $this->enum($s, 'status', $p, self::SPRINT_STATUS, 'planning'),
            ];
        }

        $refs = [
            'status' => array_filter(array_column($plan['statuses'], 'ref')),
            'milestone' => array_filter(array_column($plan['milestones'], 'ref')),
            'sprint' => array_filter(array_column($plan['sprints'], 'ref')),
        ];

        foreach ($data['tasks'] ?? [] as $i => $t) {
            $p = "tasks[{$i}]";
            if (! $this->isObject($t, $p)) {
                continue;
            }
            $title = $this->str($t, 'title', $p, 255, true);
            $plan['tasks'][] = [
                'index' => $i,
                'key' => $this->key($t, $p, $title !== null ? 'title:'.sha1($this->norm($title)) : null),
                'title' => $title,
                'description' => $this->str($t, 'description', $p, 65535),
                'status' => $this->str($t, 'status', $p, 255),
                'priority' => $this->enum($t, 'priority', $p, array_combine(self::PRIORITIES, self::PRIORITIES), 'medium'),
                'position' => $this->int($t, 'position', $p, 0, 2147483647),
                'due_date' => $this->date($t, 'due_date', $p),
                'started_at' => $this->date($t, 'started_at', $p),
                'estimate' => $this->int($t, 'estimate', $p, 0, 32767),
                'planned_minutes' => $this->plannedMinutes($t, $p),
                'labels' => $this->labels($t, $p),
                'status_ref' => $this->reference($t, 'project_status_id', $p, $refs['status']),
                'milestone_ref' => $this->reference($t, 'milestone_id', $p, $refs['milestone']),
                'sprint_ref' => $this->reference($t, 'sprint_id', $p, $refs['sprint']),
            ];
        }

        $this->assertUnique($plan['statuses'], 'ref', 'statuses', 'id');
        $this->assertUnique($plan['milestones'], 'ref', 'milestones', 'id');
        $this->assertUnique($plan['milestones'], 'key', 'milestones', 'key (id, or name when no id)');
        $this->assertUnique($plan['sprints'], 'ref', 'sprints', 'id');
        $this->assertUnique($plan['sprints'], 'key', 'sprints', 'key (id, or name when no id)');
        $this->assertUnique($plan['tasks'], 'key', 'tasks', 'key (external_id/id, or title when neither is given)');

        if ($this->errors) {
            throw new ImportValidationException(array_slice($this->errors, 0, self::MAX_ERRORS));
        }

        return $plan;
    }

    // ── Reconciliation ──────────────────────────────────────────────────────

    /** Report what apply() would do. Writes nothing. */
    public function preview(Project $project, array $plan): array
    {
        return $this->run($project, $plan, null);
    }

    /**
     * Apply the plan in one transaction. Any error rolls back everything.
     *
     * @throws ImportBlockedException
     */
    public function apply(Project $project, array $plan, User $user): array
    {
        return DB::transaction(function () use ($project, $plan, $user) {
            // Serialise concurrent imports into the same project.
            Project::whereKey($project->id)->lockForUpdate()->first();

            return $this->run($project, $plan, $user);
        });
    }

    private function run(Project $project, array $plan, ?User $user): array
    {
        $apply = $user !== null;
        $report = [
            'dry_run' => ! $apply,
            'project' => ['id' => $project->id, 'name' => $project->name],
            'source' => [
                'statuses' => count($plan['statuses']),
                'milestones' => count($plan['milestones']),
                'sprints' => count($plan['sprints']),
                'tasks' => count($plan['tasks']),
            ],
            'summary' => [],
            'linked' => ['milestones' => 0, 'sprints' => 0, 'tasks' => 0],
            'conflicts' => [],
            'ambiguous' => [],
            'blocking' => false,
        ];

        // ── Statuses: match by slug, then by name; never modified ──────────
        $existingStatuses = $project->statuses()->get();
        $statusIds = [];   // source ref => existing/created id (null when pending create)
        $statusMeta = [];  // source ref => ['slug' => , 'is_done' => ]
        $counts = ['create' => 0, 'match' => 0, 'conflict' => 0, 'ambiguous' => 0];
        $nextPosition = (int) $existingStatuses->max('position');

        foreach ($plan['statuses'] as $s) {
            $candidates = $existingStatuses->filter(fn ($e) => $s['slug'] !== null && $e->slug === $s['slug']);
            if ($candidates->isEmpty()) {
                $candidates = $existingStatuses->filter(fn ($e) => $this->norm($e->name) === $this->norm($s['name']));
            }

            if ($candidates->count() > 1) {
                $counts['ambiguous']++;
                $report['blocking'] = true;
                $report['ambiguous'][] = ['type' => 'status', 'source' => $s['name'], 'candidate_ids' => $candidates->pluck('id')->values()];

                continue;
            }

            if ($existing = $candidates->first()) {
                $diff = $this->diff(['is_done' => [$existing->is_done, $s['is_done']]]);
                $diff ? $counts['conflict']++ : $counts['match']++;
                if ($diff) {
                    $report['conflicts'][] = ['type' => 'status', 'existing_id' => $existing->id, 'name' => $existing->name, 'fields' => $diff];
                }
                $this->rememberRef($statusIds, $s['ref'], $existing->id);
                $this->rememberRef($statusMeta, $s['ref'], ['slug' => $existing->slug, 'is_done' => (bool) $existing->is_done]);

                continue;
            }

            $counts['create']++;
            $newId = null;
            if ($apply) {
                $newId = ProjectStatus::create([
                    'project_id' => $project->id,
                    'name' => $s['name'],
                    'color' => $s['color'],
                    'position' => ++$nextPosition,
                    'is_default' => false,
                    'is_done' => $s['is_done'],
                    'slug' => $s['slug'],
                ])->id;
            }
            $this->rememberRef($statusIds, $s['ref'], $newId);
            $this->rememberRef($statusMeta, $s['ref'], ['slug' => $s['slug'], 'is_done' => $s['is_done']]);
        }
        $report['summary']['statuses'] = $counts;

        // ── Milestones & sprints ─────────────────────────────────────────────
        [$milestoneIds, $milestoneNames] = $this->reconcileContainers(
            $project, $plan['milestones'], 'milestone', Milestone::class,
            ['description', 'due_date'], $user, $report,
        );
        [$sprintIds, $sprintNames] = $this->reconcileContainers(
            $project, $plan['sprints'], 'sprint', Sprint::class,
            ['goal', 'start_date', 'end_date'], $user, $report,
        );

        if ($apply && $report['blocking']) {
            throw new ImportBlockedException($report);
        }

        // ── Tasks ────────────────────────────────────────────────────────────
        $existingTasks = $project->tasks()
            ->get(['id', 'parent_id', 'external_id', 'title', 'description', 'priority', 'due_date', 'started_at', 'estimate', 'milestone_id', 'sprint_id']);
        $byKey = $existingTasks->whereNotNull('external_id')->keyBy('external_id');
        $unlinkedByTitle = $existingTasks->whereNull('external_id')->whereNull('parent_id')
            ->groupBy(fn ($t) => $this->norm($t->title));
        $claimed = [];
        $allMilestoneNames = $project->milestones()->pluck('name', 'id');
        $allSprintNames = $project->sprints()->pluck('name', 'id');

        $defaultStatus = $existingStatuses->firstWhere('is_default', true) ?? $existingStatuses->sortBy('position')->first();
        $counts = ['create' => 0, 'match' => 0, 'conflict' => 0, 'ambiguous' => 0];
        $rows = [];
        $rowLabels = [];
        $previewLabels = [];
        $now = Carbon::now();
        $nextTaskPosition = (int) $project->tasks()->max('position');

        foreach ($plan['tasks'] as $t) {
            $existing = $byKey->get($t['key']);
            $linked = false;

            if (! $existing) {
                $candidates = ($unlinkedByTitle->get($this->norm($t['title'])) ?? collect())
                    ->reject(fn ($c) => isset($claimed[$c->id]));
                if ($candidates->count() > 1) {
                    $counts['ambiguous']++;
                    $report['ambiguous'][] = ['type' => 'task', 'source' => $t['title'], 'candidate_ids' => $candidates->pluck('id')->values()];

                    continue;
                }
                $existing = $candidates->first();
                $linked = $existing !== null;
            }

            $milestoneId = $t['milestone_ref'] !== null ? ($milestoneIds[$t['milestone_ref']] ?? null) : null;
            $sprintId = $t['sprint_ref'] !== null ? ($sprintIds[$t['sprint_ref']] ?? null) : null;

            if ($existing) {
                $claimed[$existing->id] = true;
                $diff = $this->diff([
                    'title' => [$existing->title, $t['title']],
                    'description' => [$existing->description, $t['description']],
                    'priority' => [$existing->priority, $t['priority']],
                    'due_date' => [$existing->due_date?->toDateString(), $t['due_date']],
                    'started_at' => [$existing->started_at?->toDateString(), $t['started_at']],
                    'estimate' => [$existing->estimate, $t['estimate']],
                    'milestone' => [
                        $allMilestoneNames[$existing->milestone_id] ?? null,
                        $t['milestone_ref'] !== null ? ($milestoneNames[$t['milestone_ref']] ?? null) : null,
                        $this->sameRef($existing->milestone_id, $t['milestone_ref'], $milestoneId),
                    ],
                    'sprint' => [
                        $allSprintNames[$existing->sprint_id] ?? null,
                        $t['sprint_ref'] !== null ? ($sprintNames[$t['sprint_ref']] ?? null) : null,
                        $this->sameRef($existing->sprint_id, $t['sprint_ref'], $sprintId),
                    ],
                ]);
                $diff ? $counts['conflict']++ : $counts['match']++;
                if ($diff) {
                    $report['conflicts'][] = ['type' => 'task', 'existing_id' => $existing->id, 'name' => $existing->title, 'fields' => $diff];
                }
                if ($linked) {
                    $report['linked']['tasks']++;
                    if ($apply) {
                        // Raw update: set the key only, without touching updated_at.
                        DB::table('tasks')->where('id', $existing->id)->update(['external_id' => $t['key']]);
                    }
                }

                continue;
            }

            $counts['create']++;
            if (! $apply) {
                $previewLabels[] = $t['labels'];

                continue;
            }

            // Resolve the board column: explicit reference, then slug, then default.
            $statusId = null;
            $meta = null;
            if ($t['status_ref'] !== null) {
                $statusId = $statusIds[$t['status_ref']] ?? null;
                $meta = $statusMeta[$t['status_ref']] ?? null;
            }
            if ($statusId === null && $t['status'] !== null) {
                $bySlug = $project->statuses()->where('slug', $t['status'])->first();
                if ($bySlug) {
                    $statusId = $bySlug->id;
                    $meta = ['slug' => $bySlug->slug, 'is_done' => (bool) $bySlug->is_done];
                }
            }
            if ($statusId === null && $defaultStatus) {
                $statusId = $defaultStatus->id;
                $meta = ['slug' => $defaultStatus->slug, 'is_done' => (bool) $defaultStatus->is_done];
            }
            $slug = $meta['slug'] ?? $t['status'];
            $legacyStatus = in_array($slug, self::TASK_STATUS_SLUGS, true)
                ? $slug
                : (($meta['is_done'] ?? false) ? 'done' : 'todo');

            $rowLabels[count($rows)] = $t['labels'];
            $rows[] = [
                'id' => (string) Str::uuid(),
                'project_id' => $project->id,
                'created_by' => $user->id,
                'external_id' => $t['key'],
                'title' => $t['title'],
                'description' => $t['description'],
                'status' => $legacyStatus,
                'priority' => $t['priority'],
                'position' => $t['position'] ?? ++$nextTaskPosition,
                'due_date' => $t['due_date'],
                'started_at' => $t['started_at'],
                'estimate' => $t['estimate'],
                'planned_minutes' => $t['planned_minutes'],
                'original_due_date' => $t['due_date'],
                'completed_at' => $legacyStatus === 'done' ? $now : null,
                'project_status_id' => $statusId,
                'milestone_id' => $milestoneId,
                'sprint_id' => $sprintId,
                'is_backlog' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // ── Labels (workspace-wide, matched by name; only attached to tasks created now) ──
        $labelNames = [];
        foreach ([...$rowLabels, ...$previewLabels] as $names) {
            foreach ($names as $name) {
                $labelNames[$this->norm($name)] ??= $name;
            }
        }
        $existingLabels = $labelNames
            ? Label::where('workspace_id', $project->workspace_id)->get(['id', 'name'])->groupBy(fn ($l) => $this->norm($l->name))
            : collect();
        $labelIds = [];
        $labelCounts = ['create' => 0, 'match' => 0];
        foreach ($labelNames as $norm => $name) {
            if ($found = $existingLabels->get($norm)?->first()) {
                $labelIds[$norm] = $found->id;
                $labelCounts['match']++;
            } else {
                $labelCounts['create']++;
                if ($apply) {
                    $labelIds[$norm] = Label::create([
                        'workspace_id' => $project->workspace_id,
                        'created_by' => $user->id,
                        'name' => $name,
                        'color' => self::LABEL_COLORS[($labelCounts['create'] - 1) % count(self::LABEL_COLORS)],
                    ])->id;
                }
            }
        }
        $report['summary']['labels'] = $labelCounts;

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('tasks')->insert($chunk);
        }

        if ($apply && $labelIds) {
            $pivot = [];
            foreach ($rows as $i => $row) {
                foreach ($rowLabels[$i] ?? [] as $name) {
                    $pivot[$row['id'].'|'.$labelIds[$this->norm($name)]] = ['task_id' => $row['id'], 'label_id' => $labelIds[$this->norm($name)]];
                }
            }
            foreach (array_chunk(array_values($pivot), 500) as $chunk) {
                DB::table('label_task')->insert($chunk);
            }
        }

        $report['summary']['tasks'] = $counts;

        if ($apply) {
            $report['applied'] = [
                'statuses_created' => $report['summary']['statuses']['create'],
                'milestones_created' => $report['summary']['milestones']['create'],
                'sprints_created' => $report['summary']['sprints']['create'],
                'tasks_created' => count($rows),
                'labels_created' => $labelCounts['create'],
                'records_linked' => array_sum($report['linked']),
            ];
        }

        return $report;
    }

    /**
     * Shared reconciliation for milestones and sprints.
     *
     * @return array{0: array<string, ?string>, 1: array<string, string>} [ref => id, ref => name]
     */
    private function reconcileContainers(
        Project $project, array $items, string $type, string $modelClass,
        array $compare, ?User $user, array &$report,
    ): array {
        $plural = $type.'s';
        $existing = $modelClass::where('project_id', $project->id)->get();
        $byKey = $existing->whereNotNull('external_id')->keyBy('external_id');
        $unlinkedByName = $existing->whereNull('external_id')->groupBy(fn ($e) => $this->norm($e->name));
        $ids = [];
        $names = [];
        $counts = ['create' => 0, 'match' => 0, 'conflict' => 0, 'ambiguous' => 0];

        foreach ($items as $item) {
            $match = $byKey->get($item['key']);
            $linked = false;

            if (! $match) {
                $candidates = $unlinkedByName->get($this->norm($item['name'])) ?? collect();
                if ($candidates->count() > 1) {
                    $counts['ambiguous']++;
                    $report['blocking'] = true;
                    $report['ambiguous'][] = ['type' => $type, 'source' => $item['name'], 'candidate_ids' => $candidates->pluck('id')->values()];

                    continue;
                }
                $match = $candidates->first();
                $linked = $match !== null;
            }

            if ($match) {
                $pairs = [];
                foreach ($compare as $field) {
                    $value = $match->{$field};
                    $pairs[$field] = [$value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value, $item[$field]];
                }
                $pairs['name'] = [$match->name, $item['name']];
                $diff = $this->diff($pairs);
                $diff ? $counts['conflict']++ : $counts['match']++;
                if ($diff) {
                    $report['conflicts'][] = ['type' => $type, 'existing_id' => $match->id, 'name' => $match->name, 'fields' => $diff];
                }
                if ($linked) {
                    $report['linked'][$plural]++;
                    if ($user) {
                        DB::table($plural)->where('id', $match->id)->update(['external_id' => $item['key']]);
                    }
                }
                $this->rememberRef($ids, $item['ref'], $match->id);
                $this->rememberRef($names, $item['ref'], $match->name);

                continue;
            }

            $counts['create']++;
            $newId = null;
            if ($user) {
                $attrs = [
                    'project_id' => $project->id,
                    'created_by' => $user->id,
                    'external_id' => $item['key'],
                    'name' => $item['name'],
                    'status' => $item['status'],
                ];
                foreach ($compare as $field) {
                    $attrs[$field] = $item[$field];
                }
                $newId = $modelClass::create($attrs)->id;
            }
            $this->rememberRef($ids, $item['ref'], $newId);
            $this->rememberRef($names, $item['ref'], $item['name']);
        }

        $report['summary'][$plural] = $counts;

        return [$ids, $names];
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * @param  array<string, array{0: mixed, 1: mixed, 2?: bool}>  $pairs  field => [existing, source, (optional) equal?]
     * @return array<string, array{existing: mixed, source: mixed}>
     */
    private function diff(array $pairs): array
    {
        $out = [];
        foreach ($pairs as $field => $pair) {
            [$a, $b] = $pair;
            $equal = $pair[2] ?? ($this->normValue($a) === $this->normValue($b));
            if (! $equal) {
                $out[$field] = ['existing' => $a, 'source' => $b];
            }
        }

        return $out;
    }

    /** Does an existing association equal the source's (which may still be pending creation)? */
    private function sameRef(?string $existingId, ?string $sourceRef, ?string $resolvedId): bool
    {
        if ($sourceRef === null) {
            return $existingId === null;
        }

        return $resolvedId !== null && $existingId === $resolvedId;
    }

    private function normValue(mixed $v): mixed
    {
        if (is_string($v)) {
            $v = str_replace("\r\n", "\n", trim($v));

            return $v === '' ? null : $v;
        }

        return $v;
    }

    private function norm(?string $s): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $s)));
    }

    private function rememberRef(array &$map, ?string $ref, mixed $value): void
    {
        if ($ref !== null) {
            $map[$ref] = $value;
        }
    }

    private function isObject(mixed $v, string $path): bool
    {
        if (! is_array($v) || (array_is_list($v) && $v !== [])) {
            $this->errors[] = "{$path}: must be an object.";

            return false;
        }

        return true;
    }

    private function str(array $o, string $field, string $path, int $max, bool $required = false): ?string
    {
        $v = $o[$field] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                $this->errors[] = "{$path}.{$field}: is required.";
            }

            return null;
        }
        if (! is_string($v) && ! is_int($v) && ! is_float($v)) {
            $this->errors[] = "{$path}.{$field}: must be a string.";

            return null;
        }
        $v = trim((string) $v);
        if (mb_strlen($v) > $max) {
            $this->errors[] = "{$path}.{$field}: is longer than {$max} characters.";

            return null;
        }

        return $v;
    }

    private function int(array $o, string $field, string $path, int $min, int $max): ?int
    {
        $v = $o[$field] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_int($v) && ! (is_string($v) && preg_match('/^-?\d+$/', $v))) {
            $this->errors[] = "{$path}.{$field}: must be a whole number.";

            return null;
        }
        $v = (int) $v;
        if ($v < $min || $v > $max) {
            $this->errors[] = "{$path}.{$field}: must be between {$min} and {$max}.";

            return null;
        }

        return $v;
    }

    /** Accepts YYYY-MM-DD, or an ISO-8601 timestamp (as produced by export) whose date part is used. */
    /**
     * planned_minutes field, else a "Planned minutes: N" line in the description
     * (the format the Career Recovery plan uses). Null when neither is present.
     */
    private function plannedMinutes(array $o, string $path): ?int
    {
        if (array_key_exists('planned_minutes', $o) && $o['planned_minutes'] !== null) {
            return $this->int($o, 'planned_minutes', $path, 0, 1440);
        }
        $desc = $o['description'] ?? null;
        if (is_string($desc) && preg_match('/Planned minutes:\s*(\d{1,4})\b/i', $desc, $m)) {
            return min((int) $m[1], 1440);
        }

        return null;
    }

    /** Optional list of label names (e.g. career categories). */
    private function labels(array $o, string $path): array
    {
        if (! array_key_exists('labels', $o) || $o['labels'] === null) {
            return [];
        }
        if (! is_array($o['labels']) || ! array_is_list($o['labels']) || count($o['labels']) > 10) {
            $this->errors[] = "{$path}.labels: must be a list of at most 10 names";

            return [];
        }
        $out = [];
        foreach ($o['labels'] as $j => $name) {
            if (! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 50) {
                $this->errors[] = "{$path}.labels[{$j}]: must be a non-empty name of at most 50 characters";

                continue;
            }
            $out[$this->norm($name)] = trim($name);
        }

        return array_values($out);
    }

    private function date(array $o, string $field, string $path): ?string
    {
        $v = $o[$field] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/', $v, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        $this->errors[] = "{$path}.{$field}: \"".(is_scalar($v) ? $v : gettype($v)).'" is not a valid date (expected YYYY-MM-DD).';

        return null;
    }

    private function enum(array $o, string $field, string $path, array $map, string $default): string
    {
        $v = $o[$field] ?? null;
        if ($v === null || $v === '') {
            return $default;
        }
        $k = is_string($v) ? strtolower(trim($v)) : null;
        if ($k === null || ! isset($map[$k])) {
            $this->errors[] = "{$path}.{$field}: \"".(is_scalar($v) ? $v : gettype($v)).'" is not one of: '.implode(', ', array_keys($map)).'.';

            return $default;
        }

        return $map[$k];
    }

    private function color(array $o, string $path): string
    {
        $v = $o['color'] ?? null;
        if ($v === null) {
            return '#9CA3AF';
        }
        if (! is_string($v) || ! preg_match('/^#[0-9A-Fa-f]{6}$/', $v)) {
            $this->errors[] = "{$path}.color: must be a hex colour like #3B82F6.";

            return '#9CA3AF';
        }

        return $v;
    }

    private function ref(array $o, string $path): ?string
    {
        $v = $o['id'] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_string($v) && ! is_int($v)) {
            $this->errors[] = "{$path}.id: must be a string or number.";

            return null;
        }

        return (string) $v;
    }

    private function key(array $o, string $path, ?string $fallback): ?string
    {
        foreach (['external_id', 'id'] as $field) {
            $v = $o[$field] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            if (! is_string($v) && ! is_int($v)) {
                $this->errors[] = "{$path}.{$field}: must be a string or number.";

                return null;
            }
            $v = (string) $v;
            if (strlen($v) > 191) {
                $this->errors[] = "{$path}.{$field}: is longer than 191 characters.";

                return null;
            }

            return $v;
        }

        return $fallback;
    }

    private function reference(array $o, string $field, string $path, array $known): ?string
    {
        $v = $o[$field] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        $v = is_scalar($v) ? (string) $v : null;
        if ($v === null || ! in_array($v, $known, true)) {
            $this->errors[] = "{$path}.{$field}: refers to \"".($v ?? 'non-scalar').'", which is not defined in this file.';

            return null;
        }

        return $v;
    }

    private function assertUnique(array $items, string $field, string $section, string $label): void
    {
        $seen = [];
        foreach ($items as $i => $item) {
            $v = $item[$field] ?? null;
            if ($v === null) {
                continue;
            }
            if (isset($seen[$v])) {
                $this->errors[] = "{$section}[{$i}]: duplicate {$label} \"{$v}\" (also used by {$section}[{$seen[$v]}]).";
            } else {
                $seen[$v] = $i;
            }
        }
    }
}
