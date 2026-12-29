<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Task;
use App\Models\User;
use App\Support\AttachmentFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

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
        $limits = config('devboard.attachments');
        $request->validate([
            'file' => ['required', 'file', 'max:'.$limits['max_file_kb']],
        ]);

        $workspace = $task->project->workspace;
        /** @var User $user */
        $user = $request->user();
        abort_if(! in_array($workspace->userRole($user), ['owner', 'admin', 'member']), 403);

        $file = $request->file('file');
        $size = (int) $file->getSize();
        // The bytes go into the database, so its storage is shared by every workspace.
        if (AttachmentFiles::usedBytes($workspace->id) + $size > $limits['workspace_quota_mb'] * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => "This workspace has reached its {$limits['workspace_quota_mb']} MB attachment limit. Delete files you no longer need."]);
        }
        if (AttachmentFiles::usedBytes() + $size > $limits['total_quota_mb'] * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'File storage is full. Delete files you no longer need, or try again later.']);
        }

        $attachment = DB::transaction(function () use ($task, $user, $file, $size) {
            $attachment = $task->attachments()->create([
                'uploaded_by' => $user->id,
                'original_name' => $file->getClientOriginalName(),
                'stored_path' => AttachmentFiles::IN_DATABASE,
                'mime_type' => $file->getMimeType(),
                'size' => $size,
            ]);
            AttachmentFiles::put($attachment, (string) file_get_contents($file->getRealPath()));

            return $attachment;
        });

        return response()->json($attachment->load('uploader:id,name'), 201);
    }

    /**
     * The file itself, through a signed link from Attachment::url (no session: images and
     * downloads are plain browser requests). Only raster images are shown inline; anything
     * else, SVG and HTML included, is a download, and nothing in it may run.
     */
    public function file(Attachment $attachment): Response
    {
        $bytes = AttachmentFiles::read($attachment);
        abort_if($bytes === null, 404, 'This file is no longer available.');

        $mime = $attachment->mime_type ?: 'application/octet-stream';
        $inline = in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true);
        $name = str_replace(['/', '\\'], '-', (string) $attachment->original_name) ?: 'file';
        $fallback = preg_replace('/[^\x20-\x7e]|%/', '_', $name) ?: 'file';

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $name, $fallback),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
        ]);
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
