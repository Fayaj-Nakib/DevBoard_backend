<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\AttachmentFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Attachments go with their task or comment, however it is deleted (directly, in bulk, or by
 * the database when a project or workspace is deleted), and their files go with them.
 */
class AttachmentCleanupTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2027_01_03_000001_clean_up_attachments_with_their_owner.php';

    private User $owner;

    private Workspace $ws;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->owner = User::factory()->create();
        $this->ws = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        WorkspaceMember::create(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
        $this->project = Project::findOrFail($this->actingAs($this->owner)
            ->postJson("/api/workspaces/{$this->ws->id}/projects", ['name' => 'Synthetic'])->assertCreated()->json('id'));
    }

    private function task(?Project $project = null, ?User $by = null): Task
    {
        return Task::factory()->create(['project_id' => ($project ?? $this->project)->id, 'created_by' => ($by ?? $this->owner)->id]);
    }

    /** Upload through the API, as the app does. Returns the attachment. */
    private function upload(Task $task, ?User $as = null): Attachment
    {
        $this->app['auth']->forgetGuards();
        $id = $this->actingAs($as ?? $this->owner)->post("/api/tasks/{$task->id}/attachments", [
            'file' => UploadedFile::fake()->create('notes.pdf', 12, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner);

        return Attachment::findOrFail($id);
    }

    private function assertGone(Attachment $a): void
    {
        $this->assertNull(Attachment::find($a->id), 'the attachment row is gone');
        $this->assertFalse(DB::table('attachment_contents')->where('attachment_id', $a->id)->exists(), 'its stored bytes are gone');
        if (str_starts_with($a->stored_path, 'attachments/')) {
            // Attachments from before database storage: the file on disk goes too,
            // and the task's folder with its last file.
            Storage::disk('public')->assertMissing($a->stored_path);
            if (! Attachment::where('stored_path', 'like', dirname($a->stored_path).'/%')->exists()) {
                Storage::disk('public')->assertMissing(dirname($a->stored_path));
            }
        }
    }

    private function assertKept(Attachment $a): void
    {
        $this->assertNotNull(Attachment::find($a->id), 'the attachment row is kept');
        $this->assertNotNull(AttachmentFiles::read($a), 'its file can still be read');
    }

    public function test_deleting_a_task_deletes_its_attachments_and_files(): void
    {
        $task = $this->task();
        $other = $this->task();
        [$a, $b] = [$this->upload($task), $this->upload($task)];
        $keep = $this->upload($other);

        $this->deleteJson("/api/workspaces/{$this->ws->id}/projects/{$this->project->id}/tasks/{$task->id}")->assertNoContent();

        $this->assertGone($a);
        $this->assertGone($b);
        $this->assertKept($keep);
        $this->assertSame(0, DB::table('attachment_file_deletions')->count());
    }

    public function test_attachment_urls_are_absolute_urls_on_the_api_host(): void
    {
        // The frontend links to `url` directly, from its own domain: a relative path
        // would point at the frontend, not the API that serves the file.
        config(['app.url' => 'https://api.example.test']);
        $a = $this->upload($this->task());

        $url = $this->getJson("/api/tasks/{$a->attachable_id}/attachments")->assertOk()->json('0.url');
        $this->assertStringStartsWith("https://api.example.test/api/attachments/{$a->id}/file?expires=", $url);
        $this->assertStringContainsString('&signature=', $url);
    }

    public function test_bulk_delete_deletes_attachments(): void
    {
        [$t1, $t2, $t3] = [$this->task(), $this->task(), $this->task()];
        [$a1, $a2, $a3] = [$this->upload($t1), $this->upload($t2), $this->upload($t3)];

        $this->postJson("/api/workspaces/{$this->ws->id}/projects/{$this->project->id}/tasks/bulk", [
            'task_ids' => [$t1->id, $t2->id], 'action' => 'delete',
        ])->assertOk();

        $this->assertGone($a1);
        $this->assertGone($a2);
        $this->assertKept($a3);
    }

    public function test_deleting_a_project_or_workspace_deletes_attachments_through_the_database_cascade(): void
    {
        $other = Project::findOrFail($this->postJson("/api/workspaces/{$this->ws->id}/projects", ['name' => 'Other'])->assertCreated()->json('id'));
        $inProject = $this->upload($this->task());
        $subTask = $this->task();
        $inOther = $this->upload($this->task($other));

        $this->deleteJson("/api/workspaces/{$this->ws->id}/projects/{$this->project->id}")->assertNoContent();
        $this->assertGone($inProject);
        $this->assertNull(Task::find($subTask->id));
        $this->assertKept($inOther);

        // Another workspace's attachments are untouched by deleting this one.
        $them = User::factory()->create();
        $theirWs = Workspace::factory()->create(['owner_id' => $them->id]);
        WorkspaceMember::create(['workspace_id' => $theirWs->id, 'user_id' => $them->id, 'role' => 'owner']);
        $theirProject = Project::factory()->create(['workspace_id' => $theirWs->id, 'created_by' => $them->id]);
        $theirs = $this->upload($this->task($theirProject, $them), $them);

        $this->deleteJson("/api/workspaces/{$this->ws->id}")->assertNoContent();
        $this->assertGone($inOther);
        $this->assertKept($theirs);
    }

    public function test_comment_attachments_go_with_the_comment_and_with_its_task(): void
    {
        $task = $this->task();
        $make = function () use ($task): array {
            $comment = Comment::create(['task_id' => $task->id, 'user_id' => $this->owner->id, 'body' => 'Synthetic']);
            Storage::disk('public')->put("attachments/c-{$comment->id}/a.txt", 'x');
            $a = $comment->attachments()->create([
                'uploaded_by' => $this->owner->id, 'original_name' => 'a.txt', 'stored_path' => "attachments/c-{$comment->id}/a.txt", 'size' => 1,
            ]);

            return [$comment, $a];
        };

        [$comment, $a] = $make();
        $this->deleteJson("/api/tasks/{$task->id}/comments/{$comment->id}")->assertNoContent();
        $this->assertGone($a);

        [, $b] = $make();
        $this->deleteJson("/api/workspaces/{$this->ws->id}/projects/{$this->project->id}/tasks/{$task->id}")->assertNoContent();
        $this->assertGone($b);
    }

    public function test_deletes_outside_the_app_are_cleaned_up_by_the_database_and_the_purge_command(): void
    {
        $a = $this->upload($this->task());
        DB::table('projects')->where('id', $this->project->id)->delete();

        $this->assertGone($a); // its bytes went with the row
        $this->assertSame([$a->stored_path], DB::table('attachment_file_deletions')->pluck('stored_path')->all());

        // An attachment from before database storage: its file waits for the purge.
        $task = $this->task(Project::factory()->create(['workspace_id' => $this->ws->id, 'created_by' => $this->owner->id]));
        Storage::disk('public')->put("attachments/{$task->id}/old.txt", 'x');
        $old = $task->attachments()->create(['uploaded_by' => $this->owner->id, 'original_name' => 'old.txt', 'stored_path' => "attachments/{$task->id}/old.txt", 'size' => 1]);
        DB::table('tasks')->where('id', $task->id)->delete();
        Storage::disk('public')->assertExists($old->stored_path);

        $this->artisan('attachments:purge')->expectsOutput('Deleted 2 attachment file(s).')->assertSuccessful();
        $this->assertGone($old);
        $this->assertSame(0, DB::table('attachment_file_deletions')->count());
    }

    public function test_purge_never_deletes_outside_the_attachments_folder(): void
    {
        Storage::disk('public')->put('avatars/keep.png', 'x');
        DB::table('attachment_file_deletions')->insert([['stored_path' => 'avatars/keep.png'], ['stored_path' => 'attachments/../avatars/keep.png']]);
        AttachmentFiles::purge();
        Storage::disk('public')->assertExists('avatars/keep.png');
        $this->assertSame(0, DB::table('attachment_file_deletions')->count());
    }

    public function test_an_attachment_can_only_be_deleted_through_its_own_task(): void
    {
        // An admin of another workspace, using a task of their own, cannot delete our file.
        $them = User::factory()->create();
        $theirWs = Workspace::factory()->create(['owner_id' => $them->id]);
        WorkspaceMember::create(['workspace_id' => $theirWs->id, 'user_id' => $them->id, 'role' => 'owner']);
        $theirTask = $this->task(Project::factory()->create(['workspace_id' => $theirWs->id, 'created_by' => $them->id]), $them);
        $ours = $this->upload($this->task());

        $this->app['auth']->forgetGuards();
        $this->actingAs($them)->deleteJson("/api/tasks/{$theirTask->id}/attachments/{$ours->id}")->assertNotFound();
        $this->assertKept($ours);

        // Another task in the same workspace is not the right task either.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner)->deleteJson("/api/tasks/{$this->task()->id}/attachments/{$ours->id}")->assertNotFound();
        $this->assertKept($ours);
    }

    public function test_uploaders_delete_their_own_files_while_they_are_members(): void
    {
        $member = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->ws->id, 'user_id' => $member->id, 'role' => 'member']);
        $task = $this->task();
        [$mine, $alsoMine] = [$this->upload($task, $member), $this->upload($task, $member)];
        $owners = $this->upload($task);

        $this->app['auth']->forgetGuards();
        $this->actingAs($member)->deleteJson("/api/tasks/{$task->id}/attachments/{$owners->id}")->assertForbidden();
        $this->actingAs($member)->deleteJson("/api/tasks/{$task->id}/attachments/{$mine->id}")->assertNoContent();
        $this->assertGone($mine);
        $this->assertKept($owners);

        WorkspaceMember::where('user_id', $member->id)->delete();
        $this->app['auth']->forgetGuards();
        $this->actingAs($member)->deleteJson("/api/tasks/{$task->id}/attachments/{$alsoMine->id}")->assertForbidden();
        $this->assertKept($alsoMine);
    }

    public function test_the_migration_removes_existing_orphans_only_and_is_reversible(): void
    {
        $kept = $this->upload($this->task());
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasTable('attachment_file_deletions'));

        // The old behaviour: the task goes, its attachment stays.
        $doomed = $this->task();
        $orphan = $this->upload($doomed);
        $doomed->delete();
        $this->assertNotNull(Attachment::find($orphan->id));
        $tasksBefore = DB::table('tasks')->orderBy('id')->get()->toArray();

        $migration->up();
        $this->assertNull(Attachment::find($orphan->id));
        $this->assertKept($kept);
        $this->assertSame([$orphan->stored_path], DB::table('attachment_file_deletions')->pluck('stored_path')->all());
        $this->assertEquals($tasksBefore, DB::table('tasks')->orderBy('id')->get()->toArray(), 'no task is touched');

        AttachmentFiles::purge();
        $this->assertGone($orphan);
        $this->assertKept($kept);
    }
}
