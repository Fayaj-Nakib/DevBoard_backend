<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Task;
use App\Models\User;
use App\Support\AttachmentFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttachmentController extends Controller
{
    public function index(Task $task): JsonResponse
    {
        $this->taskGuestCheck($task);

        return response()->json(
            $task->attachments()->with('uploader:id,name')->get()
        );
    }

    public function store(Request $request, Task $task): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|max:20480', // 20 MB max
        ]);

        $workspace = $task->project->workspace;
        /** @var User $user */
        $user = $request->user();
        abort_if(! in_array($workspace->userRole($user), ['owner', 'admin', 'member']), 403);

        $file = $request->file('file');
        $path = $file->store("attachments/{$task->id}", 'public');

        $attachment = $task->attachments()->create([
            'uploaded_by' => $user->id,
            'original_name' => $file->getClientOriginalName(),
            'stored_path' => $path,
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ]);

        return response()->json($attachment->load('uploader:id,name'), 201);
    }

    public function destroy(Request $request, Task $task, Attachment $attachment): JsonResponse
    {
        // The attachment must belong to the task in the URL: otherwise an admin of one
        // workspace could delete another workspace's files through their own task.
        abort_if($attachment->attachable_type !== Task::class || $attachment->attachable_id !== $task->id, 404);

        $workspace = $task->project->workspace;
        /** @var User $user */
        $user = $request->user();
        $role = $workspace->userRole($user);
        $isUploader = $attachment->uploaded_by === $user->id;
        $isAdmin = in_array($role, ['owner', 'admin']);

        // Uploaders who have left the workspace can no longer delete.
        abort_if(! in_array($role, ['owner', 'admin', 'member'], true) || (! $isUploader && ! $isAdmin), 403);

        $attachment->delete();
        AttachmentFiles::purge();

        return response()->json(null, 204);
    }
}
