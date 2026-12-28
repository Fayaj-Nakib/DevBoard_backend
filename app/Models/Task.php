<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

class Task extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'project_id', 'parent_id', 'milestone_id', 'sprint_id', 'project_status_id', 'created_by',
        'title', 'description', 'status', 'priority', 'position',
        'due_date', 'started_at', 'estimate',
        'is_backlog', 'backlog_position',
        'recurrence_rule', 'recurrence_ends_at', 'recurrence_parent_id',
        'github_issue_number', 'github_pr_number', 'github_pr_state',
        'external_id', 'planned_minutes', 'original_due_date', 'completed_at',
    ];

    protected $casts = [
        'due_date' => 'date:Y-m-d',
        'started_at' => 'date:Y-m-d',
        'estimate' => 'integer',
        'is_backlog' => 'boolean',
        'backlog_position' => 'integer',
        'recurrence_ends_at' => 'datetime',
        'github_issue_number' => 'integer',
        'github_pr_number' => 'integer',
        'planned_minutes' => 'integer',
        'original_due_date' => 'date:Y-m-d',
        'completed_at' => 'datetime',
    ];

    /** Legacy `status` values the tasks_status_check constraint allows. */
    public const STATUS_SLUGS = ['todo', 'in_progress', 'in_review', 'done'];

    /**
     * Keep `status` (legacy enum used by stats/filters) and `project_status_id`
     * (board column) consistent on every Eloquent write path — task update,
     * drag-and-drop reorder, bulk actions, dashboard toggle — and record each
     * column change in task_status_history so burndown/reporting can rely on it.
     */
    protected static function booted(): void
    {
        static::saving(function (Task $task) {
            $task->syncStatusAndColumn();

            if ($task->isDirty('status') || ! $task->exists) {
                if ($task->status === 'done') {
                    if (! $task->isDirty('completed_at') && ($task->getOriginal('status') !== 'done' || ! $task->completed_at)) {
                        $task->completed_at = now();
                    }
                } else {
                    $task->completed_at = null;
                }
            }

            if ($task->due_date && ! $task->original_due_date) {
                $task->original_due_date = $task->due_date;
            }
        });

        static::updated(function (Task $task) {
            if ($task->wasChanged('project_status_id') && $task->project_status_id) {
                TaskStatusHistory::create([
                    'task_id' => $task->id,
                    'from_status_id' => $task->getOriginal('project_status_id'),
                    'to_status_id' => $task->project_status_id,
                    'changed_by' => auth()->id() ?? $task->created_by,
                    'changed_at' => now(),
                ]);
            }
        });
    }

    private function syncStatusAndColumn(): void
    {
        if (! $this->project_id) {
            return;
        }

        if ($this->isDirty('project_status_id') && $this->project_status_id) {
            $column = ProjectStatus::where('project_id', $this->project_id)->find($this->project_status_id);
            if (! $column) {
                throw ValidationException::withMessages(['project_status_id' => 'The status does not belong to this project.']);
            }
            $this->status = in_array($column->slug, self::STATUS_SLUGS, true)
                ? $column->slug
                : ($column->is_done ? 'done' : 'todo');

            return;
        }

        if (! $this->isDirty('status') || ! $this->status) {
            return;
        }

        // Status changed without a column (e.g. dashboard checkbox, bulk move): move the card too.
        $current = $this->project_status_id ? ProjectStatus::find($this->project_status_id) : null;
        if ($current && ($current->slug === $this->status || ($this->status === 'done') === (bool) $current->is_done && ! in_array($current->slug, self::STATUS_SLUGS, true))) {
            return;
        }

        $columns = ProjectStatus::where('project_id', $this->project_id)->orderBy('position')->get();
        $target = $columns->firstWhere('slug', $this->status)
            ?? ($this->status === 'done'
                ? $columns->firstWhere('is_done', true)
                : ($columns->where('is_done', false)->firstWhere('is_default', true) ?? $columns->firstWhere('is_done', false)));

        if ($target) {
            $this->project_status_id = $target->id;
        }
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function milestone(): BelongsTo
    {
        return $this->belongsTo(Milestone::class);
    }

    public function sprint(): BelongsTo
    {
        return $this->belongsTo(Sprint::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Task::class, 'parent_id')->orderBy('position');
    }

    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_assignees')
            ->select('users.id', 'users.name', 'users.email');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->latest();
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class, 'label_task');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function watchers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_watchers')
            ->select('users.id', 'users.name', 'users.email');
    }

    public function blockedBy(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'task_dependencies', 'task_id', 'depends_on_id')
            ->withPivot('type');
    }

    public function blocking(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'task_dependencies', 'depends_on_id', 'task_id')
            ->withPivot('type');
    }

    public function projectStatus(): BelongsTo
    {
        return $this->belongsTo(ProjectStatus::class);
    }

    public function recurrenceParent(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'recurrence_parent_id');
    }

    public function recurrenceInstances(): HasMany
    {
        return $this->hasMany(Task::class, 'recurrence_parent_id');
    }

    public function timeLogs(): HasMany
    {
        return $this->hasMany(TaskTimeLog::class)->latest('started_at');
    }

    public function getTotalLoggedMinutesAttribute(): int
    {
        return (int) $this->timeLogs()
            ->whereNotNull('duration_minutes')
            ->sum('duration_minutes');
    }

    public function customFieldValues(): HasMany
    {
        return $this->hasMany(CustomFieldValue::class);
    }

    /**
     * Fields every task notification carries, so the client can build a link to the task
     * (workspace and project ids) without guessing.
     */
    public function notificationContext(): array
    {
        $project = $this->project;

        return [
            'task_id' => $this->id,
            'task_title' => $this->title,
            'project' => $project?->name,          // kept for older clients
            'project_name' => $project?->name,
            'project_id' => $this->project_id,
            'workspace_id' => $project?->workspace_id,
        ];
    }
}
