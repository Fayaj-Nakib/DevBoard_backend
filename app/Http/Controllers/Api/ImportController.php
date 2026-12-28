<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ImportProjectJob;
use App\Models\ImportJob;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Import\ImportValidationException;
use App\Services\Import\PlanImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ImportController extends Controller
{
    /**
     * POST /workspaces/{workspace}/projects/{project}/import
     *
     * JSON imports are validated and reconciled synchronously first:
     *  - dry_run=1 → 200 with the reconciliation report; nothing is written.
     *  - otherwise → 422 on invalid input, 409 if the plan is ambiguous,
     *    else the import is queued (202). Re-importing the same file is safe.
     */
    public function import(Request $request, Workspace $workspace, Project $project, PlanImporter $importer): JsonResponse
    {
        $user = $this->projectRoleGate($workspace, $project, ['owner', 'admin', 'member']);

        // Explicit read-only project members may not import into the project.
        abort_if(
            ProjectMember::where('project_id', $project->id)
                ->where('user_id', $user->id)
                ->where('role', 'viewer')
                ->exists(),
            403,
        );

        $request->validate([
            'file' => 'required|file|mimes:json,csv,txt|max:10240',
            'format' => 'required|in:json,csv',
            'dry_run' => 'sometimes|boolean',
        ]);

        $dryRun = $request->boolean('dry_run');

        if ($request->format === 'json') {
            try {
                $plan = $importer->parse((string) $request->file('file')->get());
            } catch (ImportValidationException $e) {
                return response()->json([
                    'message' => 'The import file is invalid. Nothing was imported.',
                    'errors' => $e->errors,
                ], 422);
            }

            $preview = $importer->preview($project, $plan);

            if ($dryRun) {
                return response()->json($preview);
            }

            if ($preview['blocking']) {
                return response()->json([
                    'message' => 'Some statuses, milestones or sprints match more than one existing record. Nothing was imported.',
                    'report' => $preview,
                ], 409);
            }
        } elseif ($dryRun) {
            return response()->json(['message' => 'Preview is only available for JSON imports.'], 422);
        }

        $path = $request->file('file')->store('imports');

        $importJob = ImportJob::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'status' => 'pending',
            'format' => $request->format,
        ]);

        ImportProjectJob::dispatch($importJob->id, $path, $request->format);

        return response()->json(['job_id' => $importJob->id], 202);
    }

    public function status(ImportJob $importJob): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        // Only a member of the project's workspace can poll status
        $workspace = $importJob->project->workspace;
        abort_if($workspace->userRole($user) === null, 403);

        return response()->json([
            'id' => $importJob->id,
            'status' => $importJob->status,
            'format' => $importJob->format,
            'tasks_created' => $importJob->tasks_created,
            'error_message' => $importJob->error_message,
            'report' => $importJob->report,
            'created_at' => $importJob->created_at,
            'updated_at' => $importJob->updated_at,
        ]);
    }
}
