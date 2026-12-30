<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectQueryRequest;
use App\Http\Requests\SaveProjectTagRequest;
use App\Http\Resources\ReportResource;
use App\Models\Tag;
use App\Models\User;
use App\Services\DashboardProjectStatistics;
use App\Services\DashboardScheduleStatistics;
use App\Services\ReportService;
use App\Services\TagService;
use App\Services\TaskVisibilityService;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProjectController extends Controller
{
    public function __construct(private TaskVisibilityService $visibility, private ReportService $reports, private DashboardProjectStatistics $progress, private DashboardScheduleStatistics $schedule, private TagService $tags) {}

    private function assignments(User $user): Builder
    {
        return $this->visibility->visibleQuery($user)->where('submission_type', 'assignment');
    }

    private function tagsQuery(): Builder
    {
        // Match the existing task-tags catalog: tags have no per-user ACL.
        // Record visibility is applied separately when querying project data.
        return Tag::query();
    }

    private function ids(ProjectQueryRequest $request): array
    {
        $ids = $request->validated('tag_ids', []);
        abort_if(count($ids) !== $this->tagsQuery()->whereKey($ids)->count(), 404, 'پروژه یافت نشد.');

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
        $query = $this->tagsQuery();
        if ($ids = $request->validated('tag_ids')) {
            $query->whereKey($ids);
        }
        if ($search = $request->validated('search')) {
            $query->where('title', 'like', '%'.$search.'%');
        }
        $canManage = $request->user()->hasPermission(Permissions::PROJECT_UPDATE)
            || $request->user()->hasPermission(Permissions::PROJECT_DELETE);
        if ($canManage) {
            $query->withExists(['tasks', 'reports']);
        }
        $page = $query->orderBy('title')->orderBy('id')->paginate($request->integer('per_page', 20));
        $pending = $canManage ? $this->tags->pendingTitles($page->getCollection()->pluck('title')->all()) : [];

        return $this->page($page, $page->getCollection()->map(fn (Tag $tag) => [
            ...$tag->only(['id', 'title', 'is_active']),
            ...($canManage ? [
                'in_use' => $tag->tasks_exists || $tag->reports_exists || isset($pending[mb_strtolower($tag->title)]),
                'has_pending_execution' => isset($pending[mb_strtolower($tag->title)]),
            ] : []),
        ]));
    }

    public function storeTag(SaveProjectTagRequest $request): JsonResponse
    {
        $tag = $this->saveTag(new Tag, $request->validated('title'));

        return $this->ok(['tag' => $tag->only(['id', 'title', 'is_active'])], 'پروژه ایجاد شد.', 201);
    }

    public function updateTag(SaveProjectTagRequest $request, Tag $tag): JsonResponse
    {
        $fields = $request->validated();
        $tag = DB::transaction(function () use ($tag, $fields): Tag {
            $locked = Tag::query()->lockForUpdate()->findOrFail($tag->id);
            if (array_key_exists('is_active', $fields)) {
                $locked->is_active = $fields['is_active'];
            }
            if (isset($fields['title']) && $fields['title'] !== $locked->title) {
                abort_if($this->tags->pendingTitles([$locked->title]) !== [], 409, 'این تگ در فرم اجرایی یک مصوبه ثبت شده است. پس از ساخت خروجی مصوبه، عنوان آن را تغییر دهید.');

                return $this->saveTag($locked, $fields['title']);
            }
            $locked->save();

            return $locked;
        });

        $message = array_key_exists('is_active', $fields)
            ? ($tag->is_active ? 'پروژه فعال شد.' : 'پروژه غیرفعال شد.')
            : 'عنوان پروژه ذخیره شد.';

        return $this->ok(['tag' => $tag->only(['id', 'title', 'is_active'])], $message);
    }

    public function destroyTag(Tag $tag): JsonResponse
    {
        DB::transaction(function () use ($tag): void {
            $locked = Tag::query()->lockForUpdate()->findOrFail($tag->id);
            $linked = DB::table('tag_task')->where('tag_id', $locked->id)->exists()
                || DB::table('report_tag')->where('tag_id', $locked->id)->exists()
                || $this->tags->pendingTitles([$locked->title]) !== [];
            abort_if($linked, 409, 'این پروژه در حال استفاده است. می‌توانید آن را غیرفعال کنید.');
            $locked->delete();
        });

        return $this->ok([], 'پروژه حذف شد.');
    }

    private function saveTag(Tag $tag, string $title): Tag
    {
        $sameTitle = Tag::query()->whereRaw('LOWER(title) = ?', [mb_strtolower($title)]);
        if ($tag->exists) {
            $sameTitle->whereKeyNot($tag->id);
        }
        $duplicate = ['title' => 'پروژه‌ای با این عنوان وجود دارد.'];
        if ($sameTitle->exists()) {
            throw ValidationException::withMessages($duplicate);
        }
        try {
            $tag->title = $title;
            $tag->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages($duplicate);
        }

        return $tag;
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

    private function ok(array $data, string $message = 'اطلاعات پروژه‌ها', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
