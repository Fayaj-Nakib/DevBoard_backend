<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\RecordType;
use App\Models\User;
use App\Models\Workspace;
use App\Records\Templates\Templates;
use App\Records\Templates\TrackerTemplate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Ready-made trackers, the Higher Education setup, and a tracker's default task project. */
class RecordTemplateController extends Controller
{
    use TrackerAccess;

    public const HIGHER_EDUCATION = ['global_scholarships', 'university_applications'];

    /** GET /workspaces/{ws}/record-templates: every template, with the tracker it installed here, if any. */
    public function index(Workspace $workspace): JsonResponse
    {
        $this->trackerMember($workspace);
        $installed = RecordType::where('workspace_id', $workspace->id)->whereNotNull('template_key')
            ->get(['id', 'slug', 'template_key', 'archived_at'])->keyBy('template_key');

        return response()->json(array_values(array_map(fn (TrackerTemplate $t) => [
            'key' => $t->key(),
            'name' => $t->name(),
            'description' => $t->description(),
            'icon' => $t->icon(),
            'version' => $t->version(),
            'field_count' => count($t->fields('BDT')),
            'view_names' => array_column($t->views(), 'name'),
            'installed' => isset($installed[$t->key()])
                ? ['id' => $installed[$t->key()]->id, 'slug' => $installed[$t->key()]->slug, 'archived' => $installed[$t->key()]->archived_at !== null]
                : null,
        ], Templates::all())));
    }

    /** POST /workspaces/{ws}/record-templates/{templateKey}/install {currency?}: 201 new, 200 already installed. */
    public function install(Request $request, Workspace $workspace, string $templateKey): JsonResponse
    {
        $user = $this->trackerManager($workspace);
        $template = Templates::find($templateKey);
        abort_if($template === null, 404);
        $data = $request->validate(['currency' => 'nullable|string|size:3|alpha']);

        [$type, $created] = $this->installOnce($template, $workspace, $user, strtoupper($data['currency'] ?? 'BDT'));

        return response()->json($type, $created ? 201 : 200);
    }

    /**
     * POST /higher-education/setup {currency?}: a "Higher Education" workspace with the
     * scholarship and university trackers and an "Application Preparation" project for their
     * tasks. Done once per person: a second call answers 409 with the existing workspace.
     */
    public function setupHigherEducation(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['currency' => 'nullable|string|size:3|alpha']);
        $currency = strtoupper($data['currency'] ?? 'BDT');

        $existing = RecordType::whereIn('template_key', self::HIGHER_EDUCATION)
            ->whereIn('workspace_id', Workspace::where('owner_id', $user->id)->select('id'))
            ->value('workspace_id');
        if ($existing !== null) {
            return response()->json([
                'message' => 'You already set up Higher Education.',
                'workspace_id' => $existing,
            ], 409);
        }

        $result = DB::transaction(function () use ($user, $currency) {
            $workspace = Workspace::createOwnedBy($user, 'Higher Education');
            $project = Project::createFor($workspace, $user, 'Application Preparation',
                'Tasks for scholarship and university applications: documents, tests and submissions.');
            $trackers = [];
            foreach (self::HIGHER_EDUCATION as $key) {
                [$type] = Templates::install(Templates::find($key), $workspace, $user, $currency);
                $type->update(['default_project_id' => $project->id]);
                $trackers[] = $type->refresh();
            }

            return ['workspace' => $workspace, 'project' => $project, 'trackers' => $trackers];
        });

        return response()->json($result, 201);
    }

    /**
     * POST /workspaces/{ws}/record-types/{type}/default-project: the project "Create task" uses.
     * Made on first use (named by the template, e.g. "Job search"); an existing project of that
     * name is reused rather than duplicated.
     */
    public function defaultProject(Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);

        $project = $type->default_project_id ? Project::where('workspace_id', $workspace->id)->find($type->default_project_id) : null;
        if ($project !== null) {
            return response()->json($project);
        }

        $name = Templates::find($type->template_key)?->defaultProjectName() ?? mb_substr("{$type->name} tasks", 0, 255);
        $project = DB::transaction(function () use ($workspace, $user, $type, $name) {
            $project = Project::where('workspace_id', $workspace->id)->where('name', $name)->first()
                ?? Project::createFor($workspace, $user, $name);
            $type->update(['default_project_id' => $project->id]);

            return $project;
        });

        return response()->json($project, 201);
    }

    /** @return array{0: RecordType, 1: bool} */
    private function installOnce(TrackerTemplate $template, Workspace $workspace, User $user, string $currency): array
    {
        try {
            return Templates::install($template, $workspace, $user, $currency);
        } catch (UniqueConstraintViolationException) {
            // Two installs at once: the other one won, which is the same result.
            return [RecordType::where('workspace_id', $workspace->id)->where('template_key', $template->key())->firstOrFail()->load('fields'), false];
        }
    }
}
