<?php

namespace App\Planning;

use App\Access\Actor;
use App\Data\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class TasksController
{
    public function __construct(private PlanService $plans)
    {
    }

    public function reference(): array
    {
        return ['roles' => DB::table('roles')->get(), 'priorities' => DB::table('priority_levels')->get(), 'statuses' => DB::table('task_statuses')->get()];
    }

    public function index(Request $request)
    {
        $actor = Actor::working($request);
        $filters = $request->validate([
            'assignee_id' => 'sometimes|required|uuid', 'status_code' => 'sometimes|required|in:planned,active,done',
            'priority_code' => 'sometimes|required|in:low,medium,high', 'due_date' => 'sometimes|required|date_format:Y-m-d',
            'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $size = $filters['per_page'] ?? 50;
        unset($filters['per_page'], $filters['page']);

        return Team::snapshot($actor, fn ($revision) => [
            ...Task::visible($actor)->withFact()->with('days')->where($filters)->orderBy('due_date')->orderBy('id')
                ->paginate($size)->through(fn (Task $task) => $task->payload())->toArray(),
            'revision' => $revision,
        ]);
    }

    public function show(Request $request, string $task): array
    {
        $actor = Actor::working($request);

        return Team::snapshot($actor, fn () => Task::visible($actor)->withFact()->with('days')->findOrFail($task)->payload());
    }

    public function preview(Request $request): array
    {
        $actor = Actor::working($request);
        $fields = $request->validate(['expected_revision' => 'required|integer|min:0', 'task_id' => 'nullable|uuid',
            'from' => 'sometimes|required|date_format:Y-m-d']);
        $from = $fields['from'] ?? null;
        $id = $fields['task_id'] ?? null;
        return $this->plans->preview($actor, $id, $request->all(), $fields['expected_revision'], new ManualPlan, $from);
    }

    public function save(Request $request, ?string $task = null)
    {
        $actor = Actor::working($request);
        $expected = $request->validate(['expected_revision' => 'required|integer|min:0'])['expected_revision'];
        $result = $this->plans->apply($actor, $task, $request->all(), $expected, new ManualPlan);

        return response()->json($result, $task ? 200 : 201);
    }
}
