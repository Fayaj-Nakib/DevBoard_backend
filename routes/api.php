<?php

use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AutomationRuleController;
use App\Http\Controllers\Api\BacklogController;
use App\Http\Controllers\Api\BulkTaskController;
use App\Http\Controllers\Api\BurndownController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\CommentController;
use App\Http\Controllers\Api\CustomFieldController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\GitHubController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\LabelController;
use App\Http\Controllers\Api\MilestoneController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectMemberController;
use App\Http\Controllers\Api\ProjectStatusController;
use App\Http\Controllers\Api\RecordController;
use App\Http\Controllers\Api\RecordDeadlineController;
use App\Http\Controllers\Api\RecordExportController;
use App\Http\Controllers\Api\RecordFieldController;
use App\Http\Controllers\Api\RecordImportController;
use App\Http\Controllers\Api\RecordLinkController;
use App\Http\Controllers\Api\RecordTemplateController;
use App\Http\Controllers\Api\RecordTypeController;
use App\Http\Controllers\Api\RecurringTaskController;
use App\Http\Controllers\Api\SavedViewController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SprintController;
use App\Http\Controllers\Api\StatsController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TaskDependencyController;
use App\Http\Controllers\Api\TaskTemplateController;
use App\Http\Controllers\Api\TimelineController;
use App\Http\Controllers\Api\TimeLogController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\Api\WorkloadController;
use App\Http\Controllers\Api\WorkspaceController;
use Illuminate\Support\Facades\Route;

// Public — GitHub webhook (no auth)
Route::post('webhooks/github/{workspace}', [GitHubController::class, 'webhook']);

// Public
Route::get('/auth/config', [AuthController::class, 'config']);

// Attachment files: no session, a signed and expiring link instead (see Attachment::url).
Route::get('attachments/{attachment}/file', [AttachmentController::class, 'file'])
    ->middleware(['signed:relative', 'throttle:api'])->name('attachments.file');
Route::prefix('auth')->middleware('throttle:auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/two-factor-challenge', [AuthController::class, 'twoFactorChallenge']);
});
Route::prefix('auth')->middleware('throttle:password-reset')->group(function () {
    Route::post('/forgot-password', [PasswordResetController::class, 'forgot']);
    Route::post('/reset-password', [PasswordResetController::class, 'reset']);
});
Route::get('/auth/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware('throttle:verification')->name('verification.verify');

// Protected
Route::middleware(['auth:sanctum', 'throttle:api', 'project.role'])->group(function () {

    // Auth
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:verification');
    Route::patch('/auth/me', [AuthController::class, 'updateMe']);
    Route::put('/auth/password', [AuthController::class, 'updatePassword'])->middleware('throttle:auth');
    Route::post('/auth/logout-others', [AuthController::class, 'logoutOthers']);

    // Workspaces
    // Creating workspaces, adding people and importing need a verified email.
    Route::post('workspaces', [WorkspaceController::class, 'store'])->middleware('verified');
    Route::apiResource('workspaces', WorkspaceController::class)->except('store');
    Route::post('workspaces/{workspace}/members', [WorkspaceController::class, 'addMember'])->middleware('verified');
    Route::delete('workspaces/{workspace}/members/{user}', [WorkspaceController::class, 'removeMember']);
    Route::get('workspaces/{workspace}/members', [WorkspaceController::class, 'listMembers']);
    Route::patch('workspaces/{workspace}/security', [WorkspaceController::class, 'updateSecurity']);

    // Labels (workspace-scoped)
    Route::get('workspaces/{workspace}/labels', [LabelController::class, 'index']);
    Route::post('workspaces/{workspace}/labels', [LabelController::class, 'store']);
    Route::patch('workspaces/{workspace}/labels/{label}', [LabelController::class, 'update']);
    Route::delete('workspaces/{workspace}/labels/{label}', [LabelController::class, 'destroy']);

    // Projects
    Route::apiResource('workspaces/{workspace}/projects', ProjectController::class);

    // Project statuses
    Route::get('workspaces/{workspace}/projects/{project}/statuses', [ProjectStatusController::class, 'index']);
    Route::post('workspaces/{workspace}/projects/{project}/statuses', [ProjectStatusController::class, 'store']);
    Route::patch('workspaces/{workspace}/projects/{project}/statuses/reorder', [ProjectStatusController::class, 'reorder']);
    Route::patch('workspaces/{workspace}/projects/{project}/statuses/{status}', [ProjectStatusController::class, 'update']);
    Route::delete('workspaces/{workspace}/projects/{project}/statuses/{status}', [ProjectStatusController::class, 'destroy']);

    // Task templates
    Route::get('workspaces/{workspace}/projects/{project}/templates', [TaskTemplateController::class, 'index']);
    Route::post('workspaces/{workspace}/projects/{project}/templates', [TaskTemplateController::class, 'store']);
    Route::patch('workspaces/{workspace}/projects/{project}/templates/{template}', [TaskTemplateController::class, 'update']);
    Route::delete('workspaces/{workspace}/projects/{project}/templates/{template}', [TaskTemplateController::class, 'destroy']);

    // Backlog
    Route::get('workspaces/{workspace}/projects/{project}/backlog', [BacklogController::class, 'index']);
    Route::patch('workspaces/{workspace}/projects/{project}/backlog/reorder', [BacklogController::class, 'reorder']);
    Route::patch('workspaces/{workspace}/projects/{project}/tasks/{task}/backlog-toggle', [BacklogController::class, 'toggle']);

    // Timeline
    Route::get('workspaces/{workspace}/projects/{project}/timeline', [TimelineController::class, 'index']);

    // Calendar
    Route::get('workspaces/{workspace}/projects/{project}/calendar', [CalendarController::class, 'index']);

    // Workload
    Route::get('workspaces/{workspace}/projects/{project}/workload', [WorkloadController::class, 'index']);

    // Analytics / Stats
    Route::get('workspaces/{workspace}/projects/{project}/stats', [StatsController::class, 'projectStats']);
    Route::get('workspaces/{workspace}/stats', [StatsController::class, 'workspaceStats']);
    Route::get('workspaces/{workspace}/dashboard', [DashboardController::class, 'show']);
    Route::get('workspaces/{workspace}/projects/{project}/velocity', [StatsController::class, 'velocity']);

    // Milestones
    Route::apiResource('workspaces/{workspace}/projects/{project}/milestones', MilestoneController::class);

    // Sprints
    Route::get('workspaces/{workspace}/projects/{project}/sprints', [SprintController::class, 'index']);
    Route::post('workspaces/{workspace}/projects/{project}/sprints', [SprintController::class, 'store']);
    Route::get('workspaces/{workspace}/projects/{project}/sprints/{sprint}', [SprintController::class, 'show']);
    Route::patch('workspaces/{workspace}/projects/{project}/sprints/{sprint}', [SprintController::class, 'update']);
    Route::delete('workspaces/{workspace}/projects/{project}/sprints/{sprint}', [SprintController::class, 'destroy']);
    Route::post('workspaces/{workspace}/projects/{project}/sprints/{sprint}/complete', [SprintController::class, 'complete']);
    Route::post('workspaces/{workspace}/projects/{project}/sprints/{sprint}/tasks', [SprintController::class, 'addTask']);
    Route::delete('workspaces/{workspace}/projects/{project}/sprints/{sprint}/tasks/{task}', [SprintController::class, 'removeTask']);
    Route::get('workspaces/{workspace}/projects/{project}/sprints/{sprint}/burndown', [BurndownController::class, 'show']);

    // Workspace-level cross-project task list (used by dashboard)
    Route::get('workspaces/{workspace}/tasks', [TaskController::class, 'workspaceIndex']);

    // Tasks (static segments must be registered before the resource to avoid {task} binding)
    Route::patch('workspaces/{workspace}/projects/{project}/tasks/reorder', [TaskController::class, 'reorder']);
    Route::post('workspaces/{workspace}/projects/{project}/tasks/bulk', [BulkTaskController::class, '__invoke']);
    Route::apiResource('workspaces/{workspace}/projects/{project}/tasks', TaskController::class);

    // Sub-tasks
    Route::get('workspaces/{workspace}/projects/{project}/tasks/{task}/subtasks', [TaskController::class, 'indexSubtasks']);
    Route::post('workspaces/{workspace}/projects/{project}/tasks/{task}/subtasks', [TaskController::class, 'storeSubtask']);

    // Task — labels attach/detach
    Route::post('tasks/{task}/labels/{label}', [LabelController::class, 'attach']);
    Route::delete('tasks/{task}/labels/{label}', [LabelController::class, 'detach']);

    // Task — recurrence
    Route::patch('tasks/{task}/recurrence', [RecurringTaskController::class, 'update']);

    // Task — watchers
    Route::post('tasks/{task}/watch', [TaskController::class, 'watch']);
    Route::delete('tasks/{task}/watch', [TaskController::class, 'unwatch']);

    // Task — attachments
    Route::get('tasks/{task}/attachments', [AttachmentController::class, 'index']);
    Route::post('tasks/{task}/attachments', [AttachmentController::class, 'store']);
    Route::delete('tasks/{task}/attachments/{attachment}', [AttachmentController::class, 'destroy']);

    // Task — dependencies
    Route::get('tasks/{task}/dependencies', [TaskDependencyController::class, 'index']);
    Route::post('tasks/{task}/dependencies', [TaskDependencyController::class, 'store']);
    Route::delete('tasks/{task}/dependencies/{dependency}', [TaskDependencyController::class, 'destroy']);

    // Comments
    Route::apiResource('tasks/{task}/comments', CommentController::class)
        ->only(['index', 'store', 'destroy']);

    // Time logs
    Route::get('tasks/{task}/time-logs', [TimeLogController::class, 'index']);
    Route::post('tasks/{task}/time-logs', [TimeLogController::class, 'store']);
    Route::patch('time-logs/{timeLog}', [TimeLogController::class, 'update']);
    Route::delete('time-logs/{timeLog}', [TimeLogController::class, 'destroy']);
    Route::get('time-logs/active', [TimeLogController::class, 'activeTimer']);
    Route::get('workspaces/{workspace}/projects/{project}/time-logs', [TimeLogController::class, 'projectLogs']);

    // Activity logs
    Route::get('tasks/{task}/activity', [ActivityController::class, 'forTask']);
    Route::get('workspaces/{workspace}/projects/{project}/activity', [ActivityController::class, 'forProject']);
    Route::get('workspaces/{workspace}/activity', [ActivityController::class, 'forWorkspace']);

    // Global search
    Route::get('search', [SearchController::class, 'search']);

    // Automation rules
    Route::get('workspaces/{workspace}/projects/{project}/automation-rules', [AutomationRuleController::class, 'index']);
    Route::post('workspaces/{workspace}/projects/{project}/automation-rules', [AutomationRuleController::class, 'store']);
    Route::get('workspaces/{workspace}/projects/{project}/automation-rules/{automationRule}', [AutomationRuleController::class, 'show']);
    Route::patch('workspaces/{workspace}/projects/{project}/automation-rules/{automationRule}', [AutomationRuleController::class, 'update']);
    Route::delete('workspaces/{workspace}/projects/{project}/automation-rules/{automationRule}', [AutomationRuleController::class, 'destroy']);

    // Webhooks
    Route::get('workspaces/{workspace}/webhooks', [WebhookController::class, 'index']);
    Route::post('workspaces/{workspace}/webhooks', [WebhookController::class, 'store']);
    Route::get('workspaces/{workspace}/webhooks/{webhook}', [WebhookController::class, 'show']);
    Route::patch('workspaces/{workspace}/webhooks/{webhook}', [WebhookController::class, 'update']);
    Route::delete('workspaces/{workspace}/webhooks/{webhook}', [WebhookController::class, 'destroy']);
    Route::post('workspaces/{workspace}/webhooks/{webhook}/test', [WebhookController::class, 'test']);

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);

    // Project members (per-project roles)
    Route::get('workspaces/{workspace}/projects/{project}/members', [ProjectMemberController::class, 'index']);
    Route::post('workspaces/{workspace}/projects/{project}/members', [ProjectMemberController::class, 'store']);
    Route::patch('workspaces/{workspace}/projects/{project}/members/{user}', [ProjectMemberController::class, 'update']);
    Route::delete('workspaces/{workspace}/projects/{project}/members/{user}', [ProjectMemberController::class, 'destroy']);

    // Custom field definitions
    Route::get('workspaces/{workspace}/projects/{project}/custom-fields', [CustomFieldController::class, 'index']);
    Route::post('workspaces/{workspace}/projects/{project}/custom-fields', [CustomFieldController::class, 'store']);
    Route::patch('workspaces/{workspace}/projects/{project}/custom-fields/reorder', [CustomFieldController::class, 'reorder']);
    Route::patch('workspaces/{workspace}/projects/{project}/custom-fields/{field}', [CustomFieldController::class, 'update']);
    Route::delete('workspaces/{workspace}/projects/{project}/custom-fields/{field}', [CustomFieldController::class, 'destroy']);

    // Custom field values (on a task)
    Route::put('tasks/{task}/custom-fields', [CustomFieldController::class, 'upsertValues']);

    // Two-factor authentication
    Route::post('/user/two-factor-authentication', [TwoFactorController::class, 'enable']);
    Route::post('/user/confirmed-two-factor-authentication', [TwoFactorController::class, 'confirm']);
    Route::delete('/user/two-factor-authentication', [TwoFactorController::class, 'disable']);
    Route::get('/user/two-factor-recovery-codes', [TwoFactorController::class, 'recoveryCodes']);
    Route::post('/user/two-factor-recovery-codes', [TwoFactorController::class, 'regenerateCodes']);
    Route::get('/user/two-factor-status', [TwoFactorController::class, 'status']);

    // Export / Import
    Route::get('workspaces/{workspace}/projects/{project}/export', [ExportController::class, 'export']);
    Route::post('workspaces/{workspace}/projects/{project}/import', [ImportController::class, 'import'])->middleware('verified');
    Route::get('import-jobs/{importJob}', [ImportController::class, 'status']);

    // GitHub integration
    Route::get('workspaces/{workspace}/github', [GitHubController::class, 'status']);
    Route::post('workspaces/{workspace}/github', [GitHubController::class, 'connect']);
    Route::delete('workspaces/{workspace}/github', [GitHubController::class, 'disconnect']);
    Route::patch('workspaces/{workspace}/projects/{project}/github/repo', [GitHubController::class, 'linkRepo']);
    Route::get('workspaces/{workspace}/projects/{project}/github/issues', [GitHubController::class, 'listIssues']);
    Route::patch('tasks/{task}/github', [GitHubController::class, 'linkTask']);

    // Trackers (M3): record types, their fields, records and saved views. No guest access.
    Route::prefix('workspaces/{workspace}/record-types')->group(function () {
        Route::get('/', [RecordTypeController::class, 'index']);
        Route::post('/', [RecordTypeController::class, 'store']);
        Route::get('{recordType}', [RecordTypeController::class, 'show']);
        Route::patch('{recordType}', [RecordTypeController::class, 'update']);
        Route::post('{recordType}/archive', [RecordTypeController::class, 'archive']);
        Route::post('{recordType}/restore', [RecordTypeController::class, 'restore']);
        Route::delete('{recordType}', [RecordTypeController::class, 'destroy']);

        Route::post('{recordType}/fields', [RecordFieldController::class, 'store']);
        Route::post('{recordType}/fields/reorder', [RecordFieldController::class, 'reorder']);
        Route::patch('{recordType}/fields/{recordField}', [RecordFieldController::class, 'update']);
        Route::post('{recordType}/fields/{recordField}/convert', [RecordFieldController::class, 'convert']);
        Route::post('{recordType}/fields/{recordField}/archive', [RecordFieldController::class, 'archive']);
        Route::post('{recordType}/fields/{recordField}/restore', [RecordFieldController::class, 'restore']);

        Route::get('{recordType}/records', [RecordController::class, 'index']);
        Route::post('{recordType}/records', [RecordController::class, 'store']);
        Route::post('{recordType}/records/bulk', [RecordController::class, 'bulk']);
        Route::get('{recordType}/records/{record}', [RecordController::class, 'show']);
        Route::patch('{recordType}/records/{record}', [RecordController::class, 'update']);
        Route::post('{recordType}/records/{record}/archive', [RecordController::class, 'archive']);
        Route::post('{recordType}/records/{record}/restore', [RecordController::class, 'restore']);
        Route::post('{recordType}/records/{record}/duplicate', [RecordController::class, 'duplicate']);

        Route::get('{recordType}/views', [SavedViewController::class, 'index']);
        Route::post('{recordType}/views', [SavedViewController::class, 'store']);
        Route::delete('{recordType}/views/default', [SavedViewController::class, 'clearDefault']);
        Route::patch('{recordType}/views/{savedView}', [SavedViewController::class, 'update']);
        Route::delete('{recordType}/views/{savedView}', [SavedViewController::class, 'destroy']);
        Route::put('{recordType}/views/{savedView}/default', [SavedViewController::class, 'makeDefault']);

        // M5: links between rows and tasks/rows, and the tracker's task project.
        Route::post('{recordType}/default-project', [RecordTemplateController::class, 'defaultProject']);
        Route::get('{recordType}/records/{record}/links', [RecordLinkController::class, 'index']);
        Route::post('{recordType}/records/{record}/links', [RecordLinkController::class, 'store']);
        Route::delete('{recordType}/records/{record}/links/{recordLink}', [RecordLinkController::class, 'destroy']);

        // M6: import (preview, apply, history, undo) and export.
        Route::post('{recordType}/imports/preview', [RecordImportController::class, 'preview'])->middleware(['verified', 'throttle:import-preview']);
        Route::post('{recordType}/imports', [RecordImportController::class, 'store'])->middleware(['verified', 'throttle:import-apply']);
        Route::get('{recordType}/imports', [RecordImportController::class, 'index']);
        Route::post('{recordType}/imports/{importBatch}/undo', [RecordImportController::class, 'undo'])->middleware('verified');
        Route::get('{recordType}/export', [RecordExportController::class, 'export']);
    });

    // M6: every tracker of a workspace as one JSON backup, and its restore into a workspace without trackers.
    Route::get('workspaces/{workspace}/tracker-backup', [RecordExportController::class, 'backup']);
    Route::post('workspaces/{workspace}/tracker-backup/restore', [RecordExportController::class, 'restore'])->middleware(['verified', 'throttle:import-apply']);

    // Tracker templates, the Higher Education setup, row search and the dashboard deadlines card (M5).
    Route::get('workspaces/{workspace}/record-templates', [RecordTemplateController::class, 'index']);
    Route::post('workspaces/{workspace}/record-templates/{templateKey}/install', [RecordTemplateController::class, 'install'])
        ->where('templateKey', '[a-z_]{1,50}');
    Route::post('higher-education/setup', [RecordTemplateController::class, 'setupHigherEducation'])->middleware('verified');
    Route::get('workspaces/{workspace}/record-search', [RecordLinkController::class, 'search']);
    Route::get('workspaces/{workspace}/record-deadlines', [RecordDeadlineController::class, 'index']);
    Route::get('tasks/{task}/record-links', [RecordLinkController::class, 'forTask']);
});
