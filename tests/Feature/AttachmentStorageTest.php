<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Attachment bytes are stored in the database so they survive deploys, and are served
 * through signed, expiring links. All data is synthetic.
 */
class AttachmentStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Workspace $ws;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->owner = User::factory()->create();
        $this->ws = Workspace::factory()->create(['owner_id' => $this->owner->id]);
        WorkspaceMember::create(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
        $project = Project::factory()->create(['workspace_id' => $this->ws->id, 'created_by' => $this->owner->id]);
        $this->task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $this->owner->id]);
    }

    private function upload(UploadedFile $file, ?Task $task = null): TestResponse
    {
        return $this->actingAs($this->owner)->post('/api/tasks/'.($task ?? $this->task)->id.'/attachments', ['file' => $file], ['Accept' => 'application/json']);
    }

    /** The relative path of the signed link the API hands out. */
    private function link(string $id): string
    {
        $url = $this->actingAs($this->owner)->getJson("/api/tasks/{$this->task->id}/attachments")->assertOk()->collect()->firstWhere('id', $id)['url'];

        return (string) preg_replace('#^https?://[^/]+#', '', $url);
    }

    public function test_an_upload_is_stored_in_the_database_and_served_back_byte_for_byte(): void
    {
        $bytes = random_bytes(4096)."\x00\xff binary";
        $id = $this->upload(UploadedFile::fake()->createWithContent('data.bin', $bytes))->assertCreated()->json('id');

        Storage::disk('public')->assertDirectoryEmpty('/');
        $this->assertSame('database', Attachment::findOrFail($id)->stored_path);
        $this->assertTrue(DB::table('attachment_contents')->where('attachment_id', $id)->exists());

        $this->app['auth']->forgetGuards();
        $response = $this->get($this->link($id))->assertOk();
        $this->assertSame($bytes, $response->getContent());
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
    }

    public function test_raster_images_are_inline_and_everything_else_is_a_download(): void
    {
        $onePixelPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $png = $this->upload(UploadedFile::fake()->createWithContent('photo.png', $onePixelPng))->assertCreated()->json('id');
        $svg = $this->upload(UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->assertCreated()->json('id');
        $html = $this->upload(UploadedFile::fake()->createWithContent('page.html', '<html><script>alert(1)</script></html>'))->assertCreated()->json('id');

        $this->app['auth']->forgetGuards();
        $this->assertStringStartsWith('inline;', $this->get($this->link($png))->assertOk()->headers->get('Content-Disposition'));
        foreach ([$svg, $html] as $id) {
            $r = $this->get($this->link($id))->assertOk();
            $this->assertStringStartsWith('attachment;', $r->headers->get('Content-Disposition'));
            $r->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        }
    }

    public function test_the_file_link_needs_a_valid_unexpired_signature(): void
    {
        $id = $this->upload(UploadedFile::fake()->createWithContent('a.txt', 'secret'))->assertCreated()->json('id');
        $link = $this->link($id);
        $this->app['auth']->forgetGuards();

        $this->get("/api/attachments/{$id}/file")->assertForbidden();
        $this->get(preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $link))->assertForbidden();
        $other = $this->upload(UploadedFile::fake()->createWithContent('b.txt', 'other'))->assertCreated()->json('id');
        $this->app['auth']->forgetGuards();
        $this->get(str_replace($id, $other, $link))->assertForbidden(); // a signature is for one file

        $this->travel(config('devboard.attachments.link_minutes') + 1)->minutes();
        $this->get($link)->assertForbidden();
    }

    public function test_only_people_who_can_see_the_task_get_a_link(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('a.txt', 'x'))->assertCreated();
        $stranger = User::factory()->create();
        $this->app['auth']->forgetGuards();
        $this->actingAs($stranger)->getJson("/api/tasks/{$this->task->id}/attachments")->assertForbidden();
    }

    public function test_deleting_an_attachment_deletes_its_bytes(): void
    {
        $id = $this->upload(UploadedFile::fake()->createWithContent('a.txt', 'x'))->assertCreated()->json('id');
        $link = $this->link($id);
        $this->deleteJson("/api/tasks/{$this->task->id}/attachments/{$id}")->assertNoContent();

        $this->assertSame(0, DB::table('attachment_contents')->count());
        $this->app['auth']->forgetGuards();
        $this->get($link)->assertNotFound();
    }

    public function test_an_old_attachment_is_served_from_disk_while_its_file_exists(): void
    {
        Storage::disk('public')->put("attachments/{$this->task->id}/old.txt", 'from disk');
        $old = $this->task->attachments()->create(['uploaded_by' => $this->owner->id, 'original_name' => 'old.txt', 'stored_path' => "attachments/{$this->task->id}/old.txt", 'mime_type' => 'text/plain', 'size' => 9]);
        $path = (string) preg_replace('#^https?://[^/]+#', '', $old->url);

        $this->assertSame('from disk', $this->get($path)->assertOk()->getContent());
        Storage::disk('public')->delete($old->stored_path); // lost with an earlier deploy
        $this->get($path)->assertNotFound();
    }

    public function test_file_size_and_storage_limits(): void
    {
        config(['devboard.attachments.max_file_kb' => 10, 'devboard.attachments.workspace_quota_mb' => 2, 'devboard.attachments.total_quota_mb' => 3]);
        $this->upload(UploadedFile::fake()->create('big.bin', 11))->assertUnprocessable()->assertJsonValidationErrors('file');

        // Fill the workspace to just under 2 MB (sizes are what count).
        $first = $this->upload(UploadedFile::fake()->create('a.bin', 9))->assertCreated()->json('id');
        Attachment::whereKey($first)->update(['size' => 2 * 1024 * 1024 - 100]);
        $this->upload(UploadedFile::fake()->create('b.bin', 1))->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'This workspace has reached its 2 MB attachment limit. Delete files you no longer need.');

        // Another workspace still has room, until everything together reaches 3 MB.
        $them = User::factory()->create();
        $theirWs = Workspace::factory()->create(['owner_id' => $them->id]);
        WorkspaceMember::create(['workspace_id' => $theirWs->id, 'user_id' => $them->id, 'role' => 'owner']);
        $theirTask = Task::factory()->create(['project_id' => Project::factory()->create(['workspace_id' => $theirWs->id, 'created_by' => $them->id])->id, 'created_by' => $them->id]);
        $this->app['auth']->forgetGuards();
        $post = fn () => $this->actingAs($them)->post("/api/tasks/{$theirTask->id}/attachments", ['file' => UploadedFile::fake()->create('c.bin', 1)], ['Accept' => 'application/json']);
        $second = $post()->assertCreated()->json('id');
        Attachment::whereKey($second)->update(['size' => 1024 * 1024]);
        $post()->assertUnprocessable()->assertJsonPath('errors.file.0', 'File storage is full. Delete files you no longer need, or try again later.');
    }

    public function test_a_malformed_attachment_id_is_not_found(): void
    {
        $path = URL::temporarySignedRoute('attachments.file', now()->addMinute(), ['attachment' => 'not-a-uuid'], absolute: false);
        $this->get($path)->assertNotFound();
    }
}
