<?php

namespace App\Jobs;

use App\Events\NotificationCreated;
use App\Models\ImportJob;
use App\Models\Notification;
use App\Models\Task;
use App\Services\Import\ImportBlockedException;
use App\Services\Import\ImportValidationException;
use App\Services\Import\PlanImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ImportProjectJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public string $importJobId,
        public string $filePath,
        public string $format,
    ) {}

    public function handle(PlanImporter $importer): void
    {
        /** @var ImportJob $importJob */
        $importJob = ImportJob::findOrFail($this->importJobId);
        $importJob->update(['status' => 'processing']);

        try {
            $content = Storage::get($this->filePath);
            $report = null;

            if ($this->format === 'json') {
                $plan = $importer->parse((string) $content);
                $report = $importer->apply($importJob->project, $plan, $importJob->user);
                $tasksCreated = $report['applied']['tasks_created'];
            } else {
                $tasksCreated = $this->importCsv($importJob, (string) $content);
            }

            $importJob->update([
                'status' => 'completed',
                'tasks_created' => $tasksCreated,
                'report' => $report,
            ]);
        } catch (ImportValidationException|ImportBlockedException $e) {
            $importJob->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'report' => $e instanceof ImportBlockedException ? $e->report : ['errors' => $e->errors],
            ]);

            return;
        } catch (\Throwable $e) {
            // Don't surface raw SQL to the client; the transaction already rolled back.
            Log::error('Project import failed', ['import_job_id' => $importJob->id, 'exception' => $e]);
            $importJob->update([
                'status' => 'failed',
                'error_message' => 'Import failed unexpectedly. No changes were saved.',
            ]);

            return;
        } finally {
            Storage::delete($this->filePath);
        }

        // Notification failures must not mark a committed import as failed.
        try {
            $this->notifyUser($importJob, $tasksCreated);
        } catch (\Throwable $e) {
            Log::warning('Import notification failed', ['import_job_id' => $importJob->id, 'exception' => $e]);
        }
    }

    private function importCsv(ImportJob $importJob, string $content): int
    {
        $project = $importJob->project;
        $userId = $importJob->user_id;

        return DB::transaction(function () use ($content, $project, $userId) {
            $lines = array_filter(explode("\n", trim($content)));
            $header = null;
            $tasksCreated = 0;

            $defaultStatus = $project->statuses()->where('is_default', true)->first()
                ?? $project->statuses()->first();

            $statusCache = [];
            $milestoneCache = [];
            $sprintCache = [];

            foreach ($lines as $line) {
                $row = str_getcsv($line);

                if ($header === null) {
                    $header = $row;

                    continue;
                }

                $data = array_combine($header, $row);

                // Resolve status by name
                $statusName = $data['status'] ?? null;
                if ($statusName && ! isset($statusCache[$statusName])) {
                    $statusCache[$statusName] = $project->statuses()
                        ->where('name', $statusName)
                        ->value('id');
                }
                $statusId = $statusCache[$statusName] ?? $defaultStatus?->id;

                // Resolve milestone by name
                $milestoneName = $data['milestone'] ?? null;
                if ($milestoneName && ! isset($milestoneCache[$milestoneName])) {
                    $milestoneCache[$milestoneName] = $project->milestones()
                        ->where('name', $milestoneName)
                        ->value('id');
                }
                $milestoneId = $milestoneCache[$milestoneName] ?? null;

                // Resolve sprint by name
                $sprintName = $data['sprint'] ?? null;
                if ($sprintName && ! isset($sprintCache[$sprintName])) {
                    $sprintCache[$sprintName] = $project->sprints()
                        ->where('name', $sprintName)
                        ->value('id');
                }
                $sprintId = $sprintCache[$sprintName] ?? null;

                $title = $data['title'] ?? null;
                if (! $title) {
                    continue;
                }

                Task::create([
                    'project_id' => $project->id,
                    'created_by' => $userId,
                    'title' => $title,
                    'description' => $data['description'] ?: null,
                    'status' => $data['status'] ?: 'todo',
                    'priority' => $data['priority'] ?: 'medium',
                    'position' => 0,
                    'due_date' => $data['due_date'] ?: null,
                    'started_at' => $data['started_at'] ?: null,
                    'estimate' => is_numeric($data['estimate'] ?? '') ? (int) $data['estimate'] : null,
                    'project_status_id' => $statusId,
                    'milestone_id' => $milestoneId,
                    'sprint_id' => $sprintId,
                ]);
                $tasksCreated++;
            }

            return $tasksCreated;
        });
    }

    private function notifyUser(ImportJob $importJob, int $tasksCreated): void
    {
        $notification = Notification::create([
            'user_id' => $importJob->user_id,
            'type' => 'ImportCompleted',
            'data' => [
                'import_job_id' => $importJob->id,
                'project_id' => $importJob->project_id,
                'project_name' => $importJob->project->name,
                'workspace_id' => $importJob->project->workspace_id,
                'tasks_created' => $tasksCreated,
            ],
            'created_at' => now(),
        ]);
        broadcast(new NotificationCreated($notification));
    }
}
