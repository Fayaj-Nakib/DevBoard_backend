<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\RecordType;
use App\Models\Workspace;
use App\Records\Export\TrackerBackup;
use App\Records\Export\TrackerExport;
use App\Records\RecordQuery;
use App\Support\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Tracker exports (CSV / JSON, the whole tracker or the current view) and the workspace tracker backup. */
class RecordExportController extends Controller
{
    use TrackerAccess;

    public const MAX_BACKUP_BYTES = 8 * 1024 * 1024;

    /** GET …/record-types/{recordType}/export?format=csv|json&q=&filters=&sort=&archived=&fields= */
    public function export(Request $request, Workspace $workspace, RecordType $recordType): StreamedResponse
    {
        $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $format = $request->query('format', 'csv');
        if (! in_array($format, ['csv', 'json'], true)) {
            throw ValidationException::withMessages(['format' => 'The format must be csv or json.']);
        }

        $query = new RecordQuery($type, LocalDate::today($request));
        $spec = $query->specFromInput($request->query());
        $live = $type->liveFields();
        // In the tracker's column order. (Eloquent's only() would filter by primary key.)
        $fields = $spec['fields'] === null ? $live->values() : $live->filter(fn ($f) => in_array($f->key, $spec['fields'], true))->values();
        $export = new TrackerExport($type, $fields, $spec['archived'] !== 'exclude');
        $records = $query->builder($spec);

        $name = (Str::slug($type->name) ?: 'tracker').'-'.now()->format('Y-m-d').'.'.$format;

        return response()->streamDownload(function () use ($export, $records, $format) {
            $out = fopen('php://output', 'w');
            $format === 'csv' ? $export->writeCsv($out, $records) : $export->writeJson($out, $records);
            fclose($out);
        }, $name, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** GET workspaces/{workspace}/tracker-backup */
    public function backup(Workspace $workspace, TrackerBackup $backup): StreamedResponse
    {
        $this->trackerManager($workspace);
        $name = 'devboard-trackers-'.(Str::slug($workspace->name) ?: 'workspace').'-'.now()->format('Y-m-d').'.json';
        $data = $backup->export($workspace);

        return response()->streamDownload(function () use ($data) {
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        }, $name, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }

    /** POST workspaces/{workspace}/tracker-backup/restore  multipart: file */
    public function restore(Request $request, Workspace $workspace, TrackerBackup $backup): JsonResponse
    {
        $user = $this->trackerManager($workspace);
        $request->validate(['file' => 'required|file|max:'.(self::MAX_BACKUP_BYTES / 1024)]);
        $content = (string) file_get_contents($request->file('file')->getRealPath());
        if (strlen($content) > self::MAX_BACKUP_BYTES) {
            throw ValidationException::withMessages(['file' => 'The backup is larger than 8 MB.']);
        }
        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['file' => 'The file is not valid JSON.']);
        }
        if (! is_array($data)) {
            throw ValidationException::withMessages(['file' => 'This is not a DevBoard tracker backup.']);
        }

        return response()->json($backup->restore($workspace, $data, $user), 201);
    }
}
