<?php

namespace App\Services;

use App\Enums\MeetingResolutionType;
use App\Enums\MeetingStatus;
use App\Enums\ReportStatus;
use App\Models\MediaFile;
use App\Models\Meeting;
use App\Models\MeetingResolution;
use App\Models\Report;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Support\AccessRoles;
use App\Support\ListFilters;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ReportService
{
    public function __construct(private readonly TaskVisibilityService $taskVisibility) {}

    public function visibleQuery(User $actor): Builder
    {
        $query = Report::query();
        if (! $actor->isSuperAdmin() && ! $actor->hasAccessRole(AccessRoles::ADMIN)) {
            $query->where(function ($query) use ($actor): void {
                $query->where('reports.created_by', $actor->id)
                    ->orWhere('recipient_user_id', $actor->id)
                    ->orWhereHas('ccUsers', fn ($query) => $query->whereKey($actor->id))
                    ->orWhereHas('resolution.meeting', function ($query) use ($actor): void {
                        $query->where('created_by', $actor->id)
                            ->orWhere('chairman_user_id', $actor->id)
                            ->orWhere('secretary_user_id', $actor->id)
                            ->orWhereHas('attendees', fn ($query) => $query->whereKey($actor->id));
                    });
            });
        }

        return $query;
    }

    public function paginate(array $filters, User $actor): LengthAwarePaginator
    {
        $query = $this->visibleQuery($actor)->with($this->relations())->latest('reports.id');
        $this->withVisibleTaskCount($query, $actor);
        if (ListFilters::has($filters, 'search')) {
            $query->where(function (Builder $text) use ($filters): void {
                foreach (['reports.title', 'reports.report_number', 'reports.short_description', 'reports.description'] as $column) {
                    ListFilters::contains($text, $column, $filters['search'], 'or');
                }
                $text->orWhereHas('resolution', fn (Builder $resolution) => ListFilters::contains($resolution, 'meeting_resolutions.title', $filters['search']));
            });
        }
        ListFilters::textColumns($query, $filters, ['title' => 'reports.title']);
        if (ListFilters::has($filters, 'report_number')) {
            $cast = $query->getConnection()->getDriverName() === 'mysql' ? 'CHAR' : 'TEXT';
            ListFilters::containsExpression($query, 'COALESCE(reports.report_number, CAST(reports.id AS '.$cast.'))', $filters['report_number']);
        }
        foreach (['recipient_search' => 'recipient', 'creator_search' => 'creator'] as $parameter => $relation) {
            if (ListFilters::has($filters, $parameter)) {
                $query->whereHas($relation, fn (Builder $users) => ListFilters::fullName($users, $filters[$parameter]));
            }
        }
        foreach (['status' => 'status', 'creator_user_id' => 'created_by', 'recipient_user_id' => 'recipient_user_id', 'resolution_id' => 'meeting_resolution_id'] as $parameter => $column) {
            if (ListFilters::has($filters, $parameter)) {
                $query->where('reports.'.$column, $filters[$parameter]);
            }
        }
        if (ListFilters::has($filters, 'meeting_id')) {
            $query->whereHas('resolution', fn (Builder $resolution) => $resolution->where('meeting_id', $filters['meeting_id']));
        }
        if (ListFilters::has($filters, 'tag_id')) {
            $query->whereHas('tags', fn (Builder $tags) => $tags->whereKey($filters['tag_id']));
        }
        ListFilters::dateRange($query, $filters, 'reports.created_at', 'created_from', 'created_to', true);

        $query->reorder()->orderBy('reports.created_at', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')->orderBy('reports.id', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc');

        return $query->paginate((int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1));
    }

    public function find(Report $report): Report
    {
        $query = Report::query()->whereKey($report->id)->with($this->relations());
        if ($actor = auth()->user()) {
            $this->withVisibleTaskCount($query, $actor);
        }

        return $query->firstOrFail();
    }

    private function withVisibleTaskCount(Builder $query, User $actor): void
    {
        $query->withExists('tasks');
        $canViewTasks = Gate::forUser($actor)->allows('viewAny', Task::class);
        $query->withCount(['tasks' => function (Builder $tasks) use ($actor, $canViewTasks): void {
            if (! $canViewTasks) {
                $tasks->whereRaw('1 = 0');

                return;
            }
            $tasks->whereIn('tasks.id', $this->taskVisibility->visibleQuery($actor)->select('tasks.id'));
        }]);
    }

    public function create(Meeting $meeting, MeetingResolution $resolution, array $data, User $actor): Report
    {
        return DB::transaction(function () use ($meeting, $resolution, $data, $actor): Report {
            $meeting = Meeting::query()->lockForUpdate()->findOrFail($meeting->id);
            Gate::forUser($actor)->authorize('manageResolutions', $meeting);
            Gate::forUser($actor)->authorize('create', Report::class);
            $resolution = MeetingResolution::query()->lockForUpdate()->findOrFail($resolution->id);
            $this->ensureResolution($meeting, $resolution);
            app(MeetingExecutionService::class)->assertReady($meeting);
            app(MeetingExecutionService::class)->ensureMembers($meeting, $data, 'report');

            if ($resolution->resolution_type !== MeetingResolutionType::Report) {
                throw new ConflictHttpException('فقط برای مصوبه‌ای با نوع گزارش می‌توان گزارش ثبت کرد.');
            }
            if ($resolution->task_id !== null) {
                throw new ConflictHttpException('این مصوبه قبلاً به یک تسک متصل شده است.');
            }
            if ($existing = $resolution->report()->first()) {
                if (isset($data['submission_key']) && $existing->created_by === $actor->id
                    && $existing->submission_key === $data['submission_key']) {
                    return $this->find($existing);
                }
                throw new ConflictHttpException('برای این مصوبه قبلاً گزارش ثبت شده است.');
            }

            $report = $resolution->report()->create([
                ...Arr::only($data, ['title', 'short_description', 'description', 'recipient_user_id', 'action_type']),
                'submission_key' => $data['submission_key'] ?? null,
                'created_by' => $actor->id,
                'status' => $data['status'] ?? 'sent',
                'sent_at' => ($data['status'] ?? 'sent') === 'sent' ? now() : null,
            ]);
            $this->syncRelations($report, $data, true);
            $this->syncAttachments($report, $data, $actor);

            return $this->find($report);
        });
    }

    public function createStandalone(array $data, User $actor): Report
    {
        return DB::transaction(function () use ($data, $actor): Report {
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if (isset($data['submission_key'])) {
                $existing = Report::query()->where('created_by', $actor->id)
                    ->where('submission_key', $data['submission_key'])->first();
                if ($existing) {
                    return $this->find($existing);
                }
            }
            $report = Report::query()->create([
                ...Arr::only($data, ['title', 'short_description', 'description', 'recipient_user_id', 'action_type']),
                'submission_key' => $data['submission_key'] ?? null,
                'created_by' => $actor->id,
                'status' => $data['status'] ?? 'sent',
                'sent_at' => ($data['status'] ?? 'sent') === 'sent' ? now() : null,
            ]);
            $this->syncRelations($report, $data, true);
            $this->syncAttachments($report, $data, $actor);

            return $this->find($report);
        });
    }

    public function update(Report $report, array $data, User $actor): Report
    {
        return DB::transaction(function () use ($report, $data, $actor): Report {
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            $report->load('resolution.meeting');
            $this->ensureActive($report);
            if ($report->resolution !== null) {
                $this->ensureMeetingEditable($report->resolution->meeting);
            }
            $report->update(Arr::only($data, ['title', 'short_description', 'description', 'recipient_user_id', 'action_type']));
            $this->syncRelations($report, $data);
            $this->syncAttachments($report, $data, $actor);

            return $this->find($report);
        });
    }

    public function delete(Report $report): void
    {
        DB::transaction(function () use ($report): void {
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            $report->load('resolution.meeting');
            if ($report->resolution !== null) {
                $this->ensureMeetingEditable($report->resolution->meeting);
            }
            $report->delete();
        });
    }

    public function send(Report $report): Report
    {
        return DB::transaction(function () use ($report): Report {
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            if ($report->status !== ReportStatus::Draft) {
                throw new ConflictHttpException('فقط گزارش پیش‌نویس قابل ارسال است.');
            }
            $report->update(['status' => ReportStatus::Sent, 'sent_at' => now()]);

            return $this->find($report);
        });
    }

    public function deactivate(Report $report): Report
    {
        return DB::transaction(function () use ($report): Report {
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            if ($report->status !== ReportStatus::Inactive) {
                $report->update(['previous_status' => $report->status, 'status' => ReportStatus::Inactive]);
            }

            return $this->find($report);
        });
    }

    public function activate(Report $report): Report
    {
        return DB::transaction(function () use ($report): Report {
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            if ($report->status !== ReportStatus::Inactive) {
                throw new ConflictHttpException('فقط گزارش غیرفعال قابل فعال‌سازی است.');
            }
            if (! in_array($report->previous_status, [ReportStatus::Draft, ReportStatus::Sent, ReportStatus::Viewed], true)) {
                throw new ConflictHttpException('وضعیت قبلی گزارش برای فعال‌سازی معتبر نیست.');
            }
            $report->update(['status' => $report->previous_status, 'previous_status' => null]);

            return $this->find($report);
        });
    }

    public function ensureActive(Report $report): void
    {
        if ($report->status === ReportStatus::Inactive) {
            throw new ConflictHttpException('گزارش غیرفعال فقط قابل مشاهده است.');
        }
    }

    public function markViewed(Report $report, User $actor): Report
    {
        return DB::transaction(function () use ($report, $actor): Report {
            $report = Report::query()->lockForUpdate()->findOrFail($report->id);
            $this->ensureActive($report);
            if ($report->recipient_user_id === $actor->id && $report->status === ReportStatus::Sent) {
                $report->update(['status' => ReportStatus::Viewed, 'viewed_at' => now()]);
            }

            return $this->find($report);
        });
    }

    private function syncAttachments(Report $report, array $data, User $actor): void
    {
        if (! array_key_exists('attachment_file_ids', $data)) {
            return;
        }
        $ids = $data['attachment_file_ids'];
        $files = MediaFile::query()->whereKey($ids)->where('category', 'attachment')->lockForUpdate()->get();
        if ($files->count() !== count($ids)) {
            throw ValidationException::withMessages(['attachment_file_ids' => 'یکی از فایل‌های پیوست معتبر نیست.']);
        }
        $existingIds = $report->attachments()->pluck('media_files.id')->all();
        foreach ($files as $file) {
            if (! $actor->isSuperAdmin() && $file->uploaded_by !== $actor->id && ! in_array($file->id, $existingIds, true)) {
                abort(403, 'اتصال فایل متعلق به کاربر دیگر مجاز نیست.');
            }
        }
        $report->attachments()->sync($ids);
    }

    public function eligibleUsers(array $filters): LengthAwarePaginator
    {
        return User::query()
            ->where('is_active', true)
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('org_code', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%");
                });
            })
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->paginate($filters['per_page'] ?? 50);
    }

    private function syncRelations(Report $report, array $data, bool $creating = false): void
    {
        $ccIds = $data['cc_user_ids'] ?? $report->ccUsers()->pluck('users.id')->all();
        if (in_array($report->recipient_user_id, $ccIds)) {
            throw ValidationException::withMessages(['cc_user_ids' => 'گیرنده اصلی نباید هم‌زمان در رونوشت باشد.']);
        }
        if ($creating || array_key_exists('cc_user_ids', $data)) {
            $report->ccUsers()->sync(array_values(array_unique(array_map('intval', $data['cc_user_ids'] ?? []))));
        }
        if (! $creating && ! array_key_exists('tags', $data)) {
            return;
        }

        $tagIds = collect($data['tags'] ?? [])
            ->map(fn (string $title): string => trim($title))
            ->filter()
            ->unique(fn (string $title): string => mb_strtolower($title))
            ->map(function (string $title): int {
                $tag = Tag::query()->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])->first();

                return ($tag ?? Tag::query()->firstOrCreate(['title' => $title]))->id;
            })->all();
        $report->tags()->sync($tagIds);
    }

    private function ensureResolution(Meeting $meeting, MeetingResolution $resolution): void
    {
        if ($resolution->meeting_id !== $meeting->id) {
            abort(404);
        }
    }

    private function ensureMeetingEditable(Meeting $meeting): void
    {
        if ($meeting->status !== MeetingStatus::Scheduled) {
            throw new ConflictHttpException('مدیریت گزارش فقط برای جلسه زمان‌بندی‌شده مجاز است.');
        }
    }

    /** @return list<string> */
    private function relations(): array
    {
        return ['resolution.meeting.attendees', 'resolution.agendaItem', 'recipient', 'ccUsers', 'tags', 'creator', 'attachments'];
    }
}
