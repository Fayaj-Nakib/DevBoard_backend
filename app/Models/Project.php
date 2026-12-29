<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    /** Project statuses every new project starts with. */
    public const DEFAULT_STATUSES = [
        ['slug' => 'todo',        'name' => 'To Do',       'color' => '#9CA3AF', 'is_done' => false, 'is_default' => true,  'position' => 1],
        ['slug' => 'in_progress', 'name' => 'In Progress', 'color' => '#3B82F6', 'is_done' => false, 'is_default' => false, 'position' => 2],
        ['slug' => 'in_review',   'name' => 'In Review',   'color' => '#8B5CF6', 'is_done' => false, 'is_default' => false, 'position' => 3],
        ['slug' => 'done',        'name' => 'Done',        'color' => '#10B981', 'is_done' => true,  'is_default' => false, 'position' => 4],
    ];

    /** A new project with the default statuses; its creator becomes the project manager. */
    public static function createFor(Workspace $workspace, User $user, string $name, ?string $description = null): self
    {
        $project = self::create([
            'workspace_id' => $workspace->id,
            'created_by' => $user->id,
            'name' => $name,
            'description' => $description,
        ]);
        foreach (self::DEFAULT_STATUSES as $d) {
            ProjectStatus::create(['project_id' => $project->id] + $d);
        }
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $user->id, 'role' => 'manager']);

        return $project;
    }

    use HasFactory, HasUuid;

    protected $fillable = [
        'workspace_id', 'created_by', 'name', 'description', 'status', 'github_repo',
    ];

    protected $casts = ['archived_at' => 'datetime'];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    public function milestones()
    {
        return $this->hasMany(Milestone::class);
    }

    public function sprints()
    {
        return $this->hasMany(Sprint::class)->orderBy('start_date');
    }

    public function statuses()
    {
        return $this->hasMany(ProjectStatus::class)->orderBy('position');
    }

    public function taskTemplates()
    {
        return $this->hasMany(TaskTemplate::class)->orderBy('name');
    }

    public function automationRules()
    {
        return $this->hasMany(AutomationRule::class);
    }

    public function projectMembers()
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function customFieldDefinitions()
    {
        return $this->hasMany(CustomFieldDefinition::class)->orderBy('position');
    }

    public function importJobs()
    {
        return $this->hasMany(ImportJob::class);
    }

    /** Returns the project-level role for a user, or null if not explicitly set. */
    public function userRole(User $user): ?string
    {
        return $this->projectMembers()
            ->where('user_id', $user->id)
            ->value('role');
    }

    /**
     * The role the user effectively has in this project, for the UI:
     * manager (workspace owner/admin, or project manager), editor, viewer, or null.
     * Workspace members without a project row act as editors.
     */
    public function effectiveRole(User $user, ?string $workspaceRole = null): ?string
    {
        $workspaceRole ??= $this->workspace->userRole($user);
        if (in_array($workspaceRole, ['owner', 'admin'], true)) {
            return 'manager';
        }
        if ($workspaceRole === null) {
            return null;
        }

        return $this->userRole($user) ?? ($workspaceRole === 'member' ? 'editor' : null);
    }
}
