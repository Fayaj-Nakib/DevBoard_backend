<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\TaskTimeLog;
use App\Models\Workspace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces project-level roles (project_members.role) on every route that touches a
 * project, whether the route names the project ({project}) or reaches it through a
 * task ({task}) or a time log ({timeLog}).
 *
 *   viewer  → read-only (may still watch/unwatch tasks)
 *   editor  → read + create/edit work items; no project settings, members, import
 *   manager → everything
 *
 * Workspace owners/admins bypass project roles. A workspace member without a
 * project_members row keeps the workspace-level behaviour (controllers decide).
 * Workspace guests must be project members. Users outside the project's workspace
 * are refused here, which also covers task-scoped routes whose controllers had no
 * check of their own.
 */
class EnforceProjectRole
{
    private const LEVEL = ['viewer' => 1, 'editor' => 2, 'manager' => 3];

    private const VIEW = 1;

    private const EDIT = 2;

    private const MANAGE = 3;

    /** Project sub-resources that only managers may change. */
    private const MANAGE_SEGMENTS = '#^api/workspaces/\{workspace\}/projects/\{project\}/(statuses|members|custom-fields|automation-rules|github/repo|import)(/|$)#';

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $user = $request->user();
        if (! $route || ! $user) {
            return $next($request);
        }

        $routeProject = $route->parameter('project');
        $task = $route->parameter('task');
        $timeLog = $route->parameter('timeLog');

        $project = match (true) {
            $routeProject instanceof Project => $routeProject,
            $task instanceof Task => $task->project,
            $timeLog instanceof TaskTimeLog => $timeLog->task?->project,
            default => null,
        };
        if (! $project instanceof Project) {
            return $next($request);
        }

        // Path consistency: the project must belong to the named workspace, and a nested
        // task to the named project. Otherwise an ID from elsewhere could slip through.
        $workspace = $route->parameter('workspace');
        if ($workspace instanceof Workspace && $project->workspace_id !== $workspace->id) {
            abort(404);
        }
        if ($routeProject instanceof Project && $task instanceof Task && $task->project_id !== $routeProject->id) {
            abort(404);
        }

        $wsRole = $project->workspace->userRole($user);
        abort_if($wsRole === null, 403);

        if (in_array($wsRole, ['owner', 'admin'], true)) {
            return $next($request);
        }

        $projectRole = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $user->id)
            ->value('role');

        if ($projectRole === null) {
            abort_if($wsRole === 'guest', 403);

            return $next($request);  // workspace member: controllers apply workspace rules
        }

        $required = $this->requiredLevel($request);
        abort_if((self::LEVEL[$projectRole] ?? 0) < $required, 403, 'Your project role does not allow this action.');

        return $next($request);
    }

    private function requiredLevel(Request $request): int
    {
        if ($request->isMethodSafe()) {
            return self::VIEW;
        }

        $uri = $request->route()->uri();

        if (preg_match('#^api/tasks/\{task\}/watch$#', $uri)) {
            return self::VIEW;
        }
        if ($uri === 'api/workspaces/{workspace}/projects/{project}') {
            return self::MANAGE;  // update / delete the project itself
        }
        if (preg_match(self::MANAGE_SEGMENTS, $uri)) {
            return self::MANAGE;
        }

        return self::EDIT;
    }
}
