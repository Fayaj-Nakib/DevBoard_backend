<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Models\RecordType;
use App\Models\Workspace;
use App\Records\Import\FileParser;
use App\Records\Import\Importer;
use App\Records\Import\ImportFileException;
use App\Records\Import\Mapper;
use App\Records\Import\ParsedFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Spreadsheet / JSON import into one tracker: preview, apply, history and undo.
 *
 * The file is parsed in memory and never stored (only its SHA-256 is kept with the batch),
 * so the client sends it again to apply. Owners, admins and members import; guests have no
 * tracker access.
 */
class RecordImportController extends Controller
{
    use TrackerAccess;

    public function __construct(private Importer $importer) {}

    /** POST …/imports/preview  multipart: file, mapping (JSON), date_order, blank_clears */
    public function preview(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerMember($workspace);
        $type = $this->activeType($workspace, $recordType);
        [$file, $name, $mapping, $options] = $this->input($request, $type);

        $plan = $this->importer->plan($type, $file, $mapping, $options);
        $previous = ImportBatch::where('record_type_id', $type->id)->where('file_hash', $file->hash)
            ->whereNull('undone_at')->latest()->first(['id', 'created_at']);

        return response()->json([
            'file_name' => $name,
            'format' => $file->format,
            'devboard' => $file->devboard,
            'row_count' => count($file->rows),
            'columns' => $this->columns($file, $mapping),
            'targets' => Mapper::targets($type),
            'mapping' => (object) $mapping,
            'counts' => $plan['counts'],
            'unknown_options' => $plan['unknown_options'],
            'ambiguous_dates' => $plan['ambiguous_dates'],
            'already_imported_at' => $previous?->created_at,
            'rows' => array_map(
                fn ($r) => array_diff_key($r, ['input' => true, 'values' => true, 'version' => true, 'set_external_id' => true]),
                array_slice($plan['rows'], 0, Importer::PREVIEW_ROWS)
            ),
            'rows_truncated' => count($plan['rows']) > Importer::PREVIEW_ROWS,
        ]);
    }

    /** POST …/imports  the same fields as preview, plus skip_invalid */
    public function store(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->activeType($workspace, $recordType);
        [$file, $name, $mapping, $options] = $this->input($request, $type);

        $batch = $this->importer->apply($type, $file, $name, $mapping, $options, $user, $request->boolean('skip_invalid'));

        return response()->json($this->present($batch), 201);
    }

    /** GET …/imports  the last 50 imports into this tracker */
    public function index(Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);

        $batches = ImportBatch::where('record_type_id', $type->id)->with('creator:id,name')
            ->latest()->limit(50)->get();

        return response()->json(['data' => $batches->map(fn ($b) => $this->present($b))->values()]);
    }

    /** POST …/imports/{importBatch}/undo */
    public function undo(Workspace $workspace, RecordType $recordType, ImportBatch $importBatch): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        abort_if($importBatch->record_type_id !== $type->id, 404);

        $result = $this->importer->undo($importBatch, $user);

        return response()->json($result + ['batch' => $this->present($importBatch->refresh())]);
    }

    /* ── helpers ───────────────────────────────────────────────────────── */

    private function activeType(Workspace $workspace, RecordType $recordType): RecordType
    {
        $type = $this->typeIn($workspace, $recordType);
        if ($type->archived_at !== null) {
            throw ValidationException::withMessages(['tracker' => 'This tracker is archived. Restore it to import rows.']);
        }

        return $type;
    }

    /** @return array{0: ParsedFile, 1: string, 2: array<string, ?string>, 3: array} */
    private function input(Request $request, RecordType $type): array
    {
        $data = $request->validate([
            // A little over the parser's 2 MB so the parser gives the friendlier message.
            'file' => 'required|file|max:2100',
            'mapping' => 'nullable|string|max:20000',
            'date_order' => 'nullable|in:dmy,mdy',
            'blank_clears' => 'nullable|boolean',
            'skip_invalid' => 'nullable|boolean',
        ]);
        $upload = $data['file'];
        $name = mb_substr($upload->getClientOriginalName() ?: 'import', 0, 255);

        try {
            $file = FileParser::parse((string) file_get_contents($upload->getRealPath()), $name);
            $given = [];
            if (isset($data['mapping'])) {
                $given = json_decode($data['mapping'], true);
                if (! is_array($given) || array_is_list($given) && $given !== []) {
                    throw new ImportFileException('The mapping must be an object of column: field.');
                }
            }
            $mapping = Mapper::validate($type, $given, $file->columns);
        } catch (ImportFileException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        return [$file, $name, $mapping, [
            'date_order' => $data['date_order'] ?? null,
            'blank_clears' => $request->boolean('blank_clears'),
        ]];
    }

    /** Each column with up to three sample values and its current target. */
    private function columns(ParsedFile $file, array $mapping): array
    {
        $out = [];
        foreach ($file->columns as $column) {
            $samples = [];
            foreach ($file->rows as $row) {
                $v = $row['cells'][$column] ?? null;
                if (is_array($v)) {
                    $v = json_encode($v, JSON_UNESCAPED_UNICODE);
                }
                if ($v !== null && trim((string) $v) !== '') {
                    $samples[] = mb_substr((string) (is_bool($v) ? ($v ? 'true' : 'false') : $v), 0, 80);
                }
                if (count($samples) === 3) {
                    break;
                }
            }
            $out[] = ['name' => $column, 'samples' => $samples, 'target' => $mapping[$column] ?? null];
        }

        return $out;
    }

    private function present(ImportBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'file_name' => $batch->file_name,
            'format' => $batch->format,
            'created_count' => $batch->created_count,
            'updated_count' => $batch->updated_count,
            'restored_count' => $batch->restored_count,
            'summary' => $batch->summary,
            'created_by' => $batch->relationLoaded('creator') ? $batch->creator?->only('id', 'name') : null,
            'created_at' => $batch->created_at,
            'undone_at' => $batch->undone_at,
            'can_undo' => $batch->canUndo(),
            'undo_until' => $batch->created_at?->copy()->addDays(ImportBatch::UNDO_DAYS),
        ];
    }
}
