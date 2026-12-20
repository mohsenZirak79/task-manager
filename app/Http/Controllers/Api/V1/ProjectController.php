<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectQueryRequest;
use App\Http\Resources\ReportResource;
use App\Models\Tag;
use App\Models\User;
use App\Services\DashboardProjectStatistics;
use App\Services\DashboardScheduleStatistics;
use App\Services\ReportService;
use App\Services\TaskVisibilityService;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ProjectController extends Controller
{
    public function __construct(private TaskVisibilityService $visibility, private ReportService $reports, private DashboardProjectStatistics $progress, private DashboardScheduleStatistics $schedule) {}

    private function assignments(User $user): Builder
    {
        return $this->visibility->visibleQuery($user)->where('submission_type', 'assignment');
    }

    private function tagsQuery(User $user): Builder
    {
        $tasks = $this->assignments($user)->select('tasks.id');

        return Tag::query()->where(function (Builder $tags) use ($user, $tasks): void {
            $tags->whereHas('tasks', fn (Builder $q) => $q->whereIn('tasks.id', $tasks));
            if ($user->hasPermission(Permissions::REPORTS_VIEW)) {
                $tags->orWhereHas('reports', fn (Builder $q) => $q->whereIn('reports.id', $this->reports->visibleQuery($user)->select('reports.id')));
            }
        });
    }

    private function ids(ProjectQueryRequest $request): array
    {
        $ids = $request->validated('tag_ids', []);
        abort_if(count($ids) !== $this->tagsQuery($request->user())->whereKey($ids)->count(), 404, 'پروژه یافت نشد.');

        return $ids;
    }

    private function selected(ProjectQueryRequest $request): Builder
    {
        $ids = $this->ids($request);

        return $this->assignments($request->user())->whereHas('tags', fn (Builder $q) => $q->whereIn('tags.id', $ids));
    }

    private function page($paginator, $items): JsonResponse
    {
        return $this->ok(['items' => $items, 'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]]);
    }

    public function tags(ProjectQueryRequest $request): JsonResponse
    {
        $query = $this->tagsQuery($request->user());
        if ($ids = $request->validated('tag_ids')) {
            $query->whereKey($ids);
        }
        if ($search = $request->validated('search')) {
            $query->where('title', 'like', '%'.$search.'%');
        }
        $page = $query->orderBy('title')->orderBy('id')->paginate($request->integer('per_page', 20));

        return $this->page($page, $page->getCollection()->map(fn ($tag) => ['id' => $tag->id, 'title' => $tag->title]));
    }

    public function summary(ProjectQueryRequest $request): JsonResponse
    {
        $query = $this->selected($request);
        $counts = (clone $query)->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $total = (int) $counts->sum();

        return $this->ok(['progress_percentage' => $this->progress->average($query), 'tasks_count' => $total,
            'task_statuses' => ['available' => true, 'total' => $total, 'items' => array_map(fn ($status) => ['key' => $status->value, 'label' => $status->label(), 'count' => (int) ($counts[$status->value] ?? 0), 'percentage' => $total ? round(($counts[$status->value] ?? 0) * 100 / $total, 2) : 0], TaskStatus::cases())],
            'task_schedule' => $this->schedule->build($query, CarbonImmutable::now('Asia/Tehran'))]);
    }

    public function timeline(ProjectQueryRequest $request): JsonResponse
    {
        $query = $this->selected($request);
        if ($from = $request->validated('from_date')) {
            $query->where('due_date', '>=', $from);
        }
        if ($to = $request->validated('to_date')) {
            $query->where('due_date', '<=', $to);
        }
        $page = $query->orderBy('due_date')->orderBy('id')->paginate($request->integer('per_page', 30));
        $now = CarbonImmutable::now('Asia/Tehran');
        $buckets = $this->schedule->classified($this->assignments($request->user())->whereKey($page->getCollection()->modelKeys()), $now)->pluck('bucket', 'id');

        return $this->page($page, $page->getCollection()->map(function ($task) use ($buckets) {
            $bucket = $buckets[$task->id] ?? null;
            if (! in_array($bucket, ['on_schedule', 'critical', 'overdue'], true)) {
                $bucket = null;
            }
            $days = $task->duration_minutes > 0 ? (int) ceil($task->duration_minutes / 480) : null;

            return ['id' => $task->id, 'task_number' => $task->task_number, 'title' => $task->title,
                'status' => $task->status->value, 'progress_percentage' => $task->progress_percentage,
                'started_at' => $task->started_at, 'due_date' => $task->due_date?->toDateString(), 'duration_minutes' => $task->duration_minutes,
                'completed_at' => $task->completed_at, 'schedule_status' => $bucket,
                'estimated_start_date' => $days && $task->due_date ? CarbonImmutable::parse($task->due_date)->subDays($days)->toDateString() : null,
                'start_is_estimated' => true];
        }));
    }

    public function reports(ProjectQueryRequest $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission(Permissions::REPORTS_VIEW), 403);
        $ids = $this->ids($request);
        $page = $this->reports->visibleQuery($request->user())->whereHas('tags', fn (Builder $q) => $q->whereIn('tags.id', $ids))
            ->with(['creator', 'recipient', 'ccUsers', 'tags', 'attachments', 'resolution.meeting.attendees', 'resolution.agendaItem'])->withExists('tasks')->latest('reports.id')->paginate($request->integer('per_page', 15));
        foreach ($page as $report) {
            Gate::authorize('view', $report);
        }

        return $this->page($page, ReportResource::collection($page->getCollection()));
    }

    private function ok(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'اطلاعات پروژه‌ها', 'data' => $data]);
    }
}
