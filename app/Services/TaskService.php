<?php

namespace App\Services;

use App\Enums\TaskParticipantRole;
use App\Enums\TaskStatus;
use App\Enums\TaskSubmissionType;
use App\Models\MediaFile;
use App\Models\OrgPosition;
use App\Models\Report;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskPlanningItem;
use App\Models\User;
use App\Support\ListFilters;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class TaskService
{
    public function __construct(private readonly TaskVisibilityService $visibility) {}

    public function listingQuery(array $filters, User $actor): Builder
    {
        $scope = $this->visibility->resolveScope($filters['scope'] ?? null, $filters['submission_type'] ?? null);
        $query = $this->visibility->apply($this->visibility->visibleQuery($actor), $actor, $scope);
        if (ListFilters::has($filters, 'submission_type')) {
            $query->where('submission_type', $filters['submission_type']);
        }

        return $query;
    }

    public function paginate(array $filters, User $actor, ?Report $sourceReport = null): LengthAwarePaginator
    {
        $query = ($sourceReport === null ? $this->listingQuery($filters, $actor)
            : $this->visibility->visibleQuery($actor)->where('source_report_id', $sourceReport->id))
            ->with($this->summaryRelations());
        if (ListFilters::has($filters, 'search')) {
            $query->where(function (Builder $text) use ($filters): void {
                foreach (['tasks.title', 'tasks.task_number', 'tasks.short_description', 'tasks.request_description'] as $column) {
                    ListFilters::contains($text, $column, $filters['search'], 'or');
                }
            });
        }
        ListFilters::textColumns($query, $filters, ['title' => 'tasks.title', 'number' => 'tasks.task_number']);
        if (ListFilters::has($filters, 'actor_role')) {
            $role = $filters['actor_role'];
            if (in_array($role, ['assignee', 'follower', 'supervisor'], true)) {
                $query->whereHas('participantRecords', fn (Builder $people) => $people->where('user_id', $actor->id)->where('role', $role));
            } elseif ($role === 'team_member') {
                $query->whereHas('teamMembers', fn (Builder $people) => $people->whereKey($actor->id));
            } else {
                $column = match ($role) {
                    'creator' => 'created_by',
                    'requester' => 'requester_id',
                    'financial_provider' => 'financial_provider_user_id',
                    'equipment_provider' => 'equipment_provider_user_id',
                };
                $query->where('tasks.'.$column, $actor->id);
                if ($role === 'requester') {
                    $query->where('tasks.submission_type', TaskSubmissionType::Request->value);
                }
            }
        }
        if (ListFilters::has($filters, 'description')) {
            $grammar = $query->getQuery()->getGrammar();
            ListFilters::containsExpression($query, 'COALESCE('.$grammar->wrap('tasks.short_description').', '.$grammar->wrap('tasks.request_description').", '')", $filters['description']);
        }
        if (ListFilters::has($filters, 'status')) {
            $query->where('tasks.status', $filters['status']);
        }
        if (ListFilters::has($filters, 'user_id')) {
            $query->where(function (Builder $people) use ($filters): void {
                foreach (['created_by', 'requester_id', 'financial_provider_user_id', 'equipment_provider_user_id'] as $column) {
                    $people->orWhere('tasks.'.$column, $filters['user_id']);
                }
                $people->orWhereHas('participantRecords', fn (Builder $person) => $person->where('user_id', $filters['user_id']));
            });
        }
        foreach (['assignee_id' => TaskParticipantRole::Assignee, 'follower_id' => TaskParticipantRole::Follower, 'supervisor_id' => TaskParticipantRole::Supervisor] as $parameter => $role) {
            if (ListFilters::has($filters, $parameter)) {
                $query->whereHas('participantRecords', fn (Builder $person) => $person->where('user_id', $filters[$parameter])->where('role', $role->value));
            }
        }
        if (ListFilters::has($filters, 'assignee_search')) {
            $query->whereHas('assignees', fn (Builder $users) => ListFilters::fullName($users, $filters['assignee_search']));
        }
        foreach (['financial' => 'financialProvider', 'equipment' => 'equipmentProvider'] as $prefix => $relation) {
            $search = $prefix.'_search';
            if (ListFilters::has($filters, $search)) {
                $query->where(function (Builder $combined) use ($filters, $search, $prefix, $relation): void {
                    ListFilters::contains($combined, 'tasks.'.$prefix.'_resources', $filters[$search]);
                    $combined->orWhereHas($relation, fn (Builder $users) => ListFilters::fullName($users, $filters[$search]));
                });
            }
            $id = $prefix.'_provider_user_id';
            if (ListFilters::has($filters, $id)) {
                $query->where('tasks.'.$id, $filters[$id]);
            }
            ListFilters::numberRange($query, $filters, 'tasks.'.$prefix.'_estimated_cost', $prefix.'_estimated_cost_min', $prefix.'_estimated_cost_max');
        }
        if (ListFilters::has($filters, 'tag')) {
            $query->whereHas('tags', fn (Builder $tags) => ListFilters::contains($tags, 'tags.title', $filters['tag']));
        }
        ListFilters::numberRange($query, $filters, 'tasks.duration_minutes', 'duration_minutes_min', 'duration_minutes_max');
        ListFilters::dateRange($query, $filters, 'tasks.due_date', 'due_from', 'due_to');
        ListFilters::dateRange($query, $filters, 'tasks.created_at', 'created_from', 'created_to', true);
        match ($filters['sort'] ?? 'newest') {
            'earliest_due' => $query->orderBy('due_date')->latest('tasks.id'),
            'latest_due' => $query->orderByDesc('due_date')->latest('tasks.id'),
            'oldest' => $query->oldest('tasks.created_at')->oldest('tasks.id'),
            'longest_duration' => $query->orderByDesc('duration_minutes')->latest('tasks.id'),
            'shortest_duration' => $query->orderBy('duration_minutes')->latest('tasks.id'),
            'highest_progress' => $query->orderByDesc('progress_percentage')->latest('tasks.id'),
            'lowest_progress' => $query->orderBy('progress_percentage')->latest('tasks.id'),
            default => $query->latest('tasks.created_at')->latest('tasks.id'),
        };

        return $query->paginate((int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1));
    }

    public function prepareCreation(array $data, User $actor): array
    {
        $data = $this->prepareAssignmentData($data, $actor);
        $this->ensureRequesterCanBeSelected($actor, (int) ($data['requester_id'] ?? $actor->id));
        $this->ensureOrganizationParticipants($actor, $data);
        app(TaskTeamService::class)->validate($data);

        return $data;
    }

    public function create(array $data, User $actor): Task
    {
        return DB::transaction(function () use ($data, $actor): Task {
            $data = $this->prepareCreation($data, $actor);
            $submit = (bool) ($data['submit'] ?? false);
            $requesterId = (int) ($data['requester_id'] ?? $actor->id);

            $task = Task::query()->create([
                ...$this->taskAttributes($data),
                'requester_id' => $requesterId,
                'created_by' => $actor->id,
                'status' => TaskStatus::Draft,
                'submission_type' => $data['submission_type'],
            ]);

            $this->syncParticipants($task, $data, true);
            $task->teamMembers()->sync($data['team_member_ids'] ?? []);
            $this->syncTags($task, $data, true);
            $this->syncAttachments($task, $data, $actor, true);
            $this->syncPlanningItems($task, $data, true);

            if ($submit) {
                $this->submit($task, $actor);
            }

            return $this->loadTask($task);
        });
    }

    public function update(Task $task, array $data, User $actor): Task
    {
        return DB::transaction(function () use ($task, $data, $actor): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            Gate::forUser($actor)->authorize('update', $task);

            if (array_key_exists('submission_type', $data)
                && $data['submission_type'] !== $task->submission_type?->value
                && $task->status !== TaskStatus::Draft) {
                throw new HttpException(409, 'نوع تسک فقط در وضعیت پیش‌نویس قابل تغییر است.');
            }

            $data = $this->prepareAssignmentData($data, $actor, $task);

            if (array_key_exists('requester_id', $data)) {
                $requesterId = (int) ($data['requester_id'] ?? $actor->id);
                $this->ensureRequesterCanBeSelected($actor, $requesterId);
                $data['requester_id'] = $requesterId;
            }

            $this->ensureOrganizationParticipants($actor, [
                ...$data,
                'submission_type' => $data['submission_type'] ?? $task->submission_type?->value,
                'assignee_ids' => $data['assignee_ids'] ?? $task->participantRecords()->where('role', TaskParticipantRole::Assignee->value)->pluck('user_id')->all(),
            ]);
            $this->ensureMeetingAssignees($task, $data);
            app(TaskTeamService::class)->validate($data, $task);

            if ($task->submission_type !== TaskSubmissionType::Assignment
                && in_array($task->status, [TaskStatus::RevisionRequested, TaskStatus::Rejected], true)) {
                $from = $task->status;
                $task->update([
                    'status' => TaskStatus::Draft,
                    'rejection_reason' => null,
                ]);
                $this->recordHistory($task, $actor, 'revision_edit_started', $from, TaskStatus::Draft);
            }

            $oldDueDate = $task->due_date?->toDateString();
            $task->update($this->taskAttributes($data));
            if ($task->wasChanged('due_date')) {
                $this->recordHistory($task, $actor, 'deadline_updated', context: [
                    'old_due_date' => $oldDueDate, 'new_due_date' => $task->due_date?->toDateString(),
                ]);
            }
            $this->syncParticipants($task, $data);
            if (array_key_exists('team_member_ids', $data)) {
                $task->teamMembers()->sync($data['team_member_ids']);
            }
            $this->syncTags($task, $data);
            $this->syncAttachments($task, $data, $actor);
            $this->syncPlanningItems($task, $data);

            if ((bool) ($data['submit'] ?? false)) {
                $this->submit($task, $actor);
            }

            return $this->loadTask($task);
        });
    }

    public function updatePlanning(Task $task, array $data, User $actor): Task
    {
        return DB::transaction(function () use ($task, $data, $actor): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            Gate::forUser($actor)->authorize('updatePlanning', $task);
            $items = $data['planning_items'] ?? [];
            $deleteIds = $data['delete_planning_item_ids'] ?? [];
            app(TaskTeamService::class)->validate($data, $task, false);
            $updateIds = array_column($items, 'id');
            $ids = array_values(array_unique([...$updateIds, ...$deleteIds]));
            if ($task->planningItems()->whereKey($ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['planning_items' => 'آیتم برنامه‌ریزی باید متعلق به همین تسک باشد.']);
            }
            if (array_intersect($updateIds, $deleteIds) !== []) {
                throw ValidationException::withMessages(['delete_planning_item_ids' => 'ویرایش و حذف هم‌زمان یک آیتم مجاز نیست.']);
            }
            foreach ($items as $index => $item) {
                $attributes = Arr::only($item, ['title', 'weight', 'sort_order', 'assignee_user_id']);
                if (isset($item['id'])) {
                    $task->planningItems()->whereKey($item['id'])->firstOrFail()->update($attributes);
                } else {
                    $task->planningItems()->create([
                        ...$attributes,
                        'sort_order' => $item['sort_order'] ?? $index,
                        'progress_percentage' => 0,
                    ]);
                }
            }
            $task->planningItems()->whereKey($deleteIds)->delete();
            $task->update(['progress_percentage' => $this->calculatePlanningProgress($task)]);

            return $this->loadTask($task);
        });
    }

    public function find(Task $task): Task
    {
        return $this->loadTask($task, true);
    }

    public function delete(Task $task): void
    {
        DB::transaction(function () use ($task): void {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            if ($task->status !== TaskStatus::Draft) {
                throw new HttpException(409, 'فقط پیش‌نویس تسک قابل حذف است.');
            }
            $task->delete();
        });
    }

    public function approve(Task $task, User $actor): Task
    {
        return DB::transaction(function () use ($task, $actor): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);

            if ($task->status !== TaskStatus::PendingApproval) {
                throw new HttpException(409, 'این درخواست دیگر در انتظار تأیید نیست.');
            }

            $from = $task->status;
            if ($task->submission_type === TaskSubmissionType::Assignment) {
                $task->update([
                    'status' => TaskStatus::ReadyToStart,
                    'registered_at' => now(),
                    'rejection_reason' => null,
                ]);
                $this->recordHistory($task, $actor, 'assignee_approved', $from, TaskStatus::ReadyToStart);
            } elseif ($task->submission_type === TaskSubmissionType::Request) {
                $task->update([
                    'status' => TaskStatus::ReadyToStart,
                    'registered_at' => now(),
                    'rejection_reason' => null,
                ]);
                $this->recordHistory($task, $actor, 'approved', $from, TaskStatus::ReadyToStart);
            } else {
                throw new HttpException(409, 'نوع گردش کار تسک معتبر نیست.');
            }

            return $this->loadTask($task);
        });
    }

    public function reject(Task $task, User $actor, string $reason): Task
    {
        return DB::transaction(function () use ($task, $actor, $reason): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);

            if ($task->submission_type !== TaskSubmissionType::Request || $task->status !== TaskStatus::PendingApproval) {
                throw new HttpException(409, 'این درخواست دیگر در انتظار تأیید نیست.');
            }

            $from = $task->status;
            $task->update(['status' => TaskStatus::Rejected, 'rejection_reason' => $reason]);
            $this->recordHistory($task, $actor, 'rejected', $from, TaskStatus::Rejected, reason: $reason);

            return $this->loadTask($task);
        });
    }

    public function requestRevision(Task $task, User $actor, string $reason): Task
    {
        return DB::transaction(function () use ($task, $actor, $reason): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);

            if ($task->status !== TaskStatus::PendingApproval) {
                throw new HttpException(409, 'فقط درخواست در انتظار تأیید قابل اصلاح است.');
            }

            $from = $task->status;
            $task->update([
                'status' => TaskStatus::RevisionRequested,
                'rejection_reason' => $reason,
            ]);
            $action = $task->submission_type === TaskSubmissionType::Assignment
                ? 'assignee_revision'
                : 'revision_requested';
            $this->recordHistory($task, $actor, $action, $from, TaskStatus::RevisionRequested, reason: $reason);

            return $this->loadTask($task);
        });
    }

    public function eligibleUsers(?string $search, User $actor, ?TaskSubmissionType $submissionType = null): array
    {
        $activeUsers = User::query()->where('is_active', true);
        if ($search) {
            $activeUsers->where(function ($query) use ($search): void {
                $query->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('org_code', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%");
            });
        }

        if ($actor->isSuperAdmin()) {
            $all = $activeUsers->orderBy('first_name')->orderBy('last_name')->get();

            return $this->filterEligibleGroups([
                'assignment_targets' => $all,
                'request_targets' => $all,
                'participants' => $all,
            ], $submissionType, $actor);
        }

        $ancestorIds = $this->ancestorPositionIds($actor);
        $descendantIds = $this->descendantPositionIds($actor);
        $positionIds = array_values(array_unique([...$ancestorIds, ...$descendantIds]));
        $load = fn (array $ids): Collection => (clone $activeUsers)
            ->where(function ($query) use ($actor, $ids): void {
                $query->whereKey($actor->id)->orWhereHas('orgPositions', fn ($query) => $query->whereIn('org_positions.id', $ids));
            })
            ->orderBy('first_name')->orderBy('last_name')->get();

        return $this->filterEligibleGroups([
            'assignment_targets' => $load($descendantIds),
            'request_targets' => $load($this->requestPositionIds($actor)),
            'participants' => $load($positionIds),
        ], $submissionType, $actor);
    }

    private function filterEligibleGroups(array $groups, ?TaskSubmissionType $submissionType, User $actor): array
    {
        $groups['assignment_targets'] = $groups['assignment_targets']
            ->filter(fn (User $user): bool => $user->id === $actor->id)->values();
        $groups['request_targets'] = $groups['request_targets']
            ->reject(fn (User $user): bool => $user->id === $actor->id)->values();
        if ($submissionType === TaskSubmissionType::Assignment) {
            $groups['request_targets'] = new Collection;
        } elseif ($submissionType === TaskSubmissionType::Request) {
            $groups['assignment_targets'] = new Collection;
        }

        return $groups;
    }

    public function changeStatus(Task $task, User $actor, TaskStatus $status): Task
    {
        return DB::transaction(function () use ($task, $actor, $status): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);

            if ($status === TaskStatus::Closed) {
                Gate::forUser($actor)->authorize('close', $task);
                if ($task->submission_type !== TaskSubmissionType::Request
                    || $task->status !== TaskStatus::Rejected) {
                    throw new HttpException(409, 'فقط درخواست ردشده قابل بستن است.');
                }

                $from = $task->status;
                $task->update([
                    'status' => TaskStatus::Closed,
                    'closed_at' => now(),
                ]);
                $this->recordHistory($task, $actor, 'closed', $from, TaskStatus::Closed);

                return $this->loadTask($task);
            }

            Gate::forUser($actor)->authorize('changeStatus', [$task, $status]);
            if ($task->submission_type === TaskSubmissionType::Assignment) {
                if ($task->status !== TaskStatus::ReadyToStart || $status !== TaskStatus::InProgress) {
                    throw new HttpException(409, 'تغییر وضعیت در این مرحله از گردش کار مجاز نیست.');
                }

                $from = $task->status;
                $task->update([
                    'status' => TaskStatus::InProgress,
                    'started_at' => $task->started_at ?? now(),
                ]);
                $this->recordHistory($task, $actor, 'task_started', $from, TaskStatus::InProgress);

                return $this->loadTask($task);
            }

            $allowed = match ($task->status) {
                TaskStatus::ReadyToStart => [TaskStatus::InProgress],
                TaskStatus::InProgress => [TaskStatus::Completed, TaskStatus::NotCompleted],
                TaskStatus::NotCompleted => [TaskStatus::InProgress],
                default => [],
            };

            if (! in_array($status, $allowed, true)) {
                throw new HttpException(409, 'تغییر وضعیت در این مرحله از گردش کار مجاز نیست.');
            }

            $from = $task->status;
            $attributes = ['status' => $status];
            if ($status === TaskStatus::InProgress) {
                $attributes['started_at'] = $task->started_at ?? now();
            }
            $task->update($attributes);
            $this->recordHistory($task, $actor, 'status_changed', $from, $status);

            return $this->loadTask($task);
        });
    }

    public function updateProgress(Task $task, User $actor, int $progress): Task
    {
        return DB::transaction(function () use ($task, $actor, $progress): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);

            if ($task->status !== TaskStatus::InProgress) {
                throw new HttpException(409, 'درصد پیشرفت فقط برای تسک در حال انجام قابل ثبت است.');
            }

            if ($task->planningItems()->exists()) {
                throw new HttpException(409, 'برای این تسک، پیشرفت باید از طریق آیتم‌های برنامه‌ریزی ثبت شود.');
            }

            $oldProgress = $task->progress_percentage;
            $task->update(['progress_percentage' => $progress]);
            $this->recordHistory(
                $task,
                $actor,
                'progress_updated',
                oldProgress: $oldProgress,
                newProgress: $progress,
            );

            return $this->loadTask($task);
        });
    }

    public function updatePlanningProgress(
        Task $task,
        TaskPlanningItem $planningItem,
        User $actor,
        int $progress,
    ): Task {
        return DB::transaction(function () use ($task, $planningItem, $actor, $progress): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            $planningItem = TaskPlanningItem::query()
                ->where('task_id', $task->id)
                ->lockForUpdate()
                ->findOrFail($planningItem->id);
            Gate::forUser($actor)->authorize('updatePlanningProgress', [$task, $planningItem]);

            if (! in_array($task->status, [TaskStatus::ReadyToStart, TaskStatus::InProgress], true)) {
                throw new HttpException(409, 'در این مرحله امکان ثبت پیشرفت آیتم برنامه‌ریزی وجود ندارد.');
            }

            $fromStatus = $task->status;
            if ($task->status === TaskStatus::ReadyToStart && $progress > 0) {
                $task->update([
                    'status' => TaskStatus::InProgress,
                    'started_at' => $task->started_at ?? now(),
                ]);
                $this->recordHistory($task, $actor, 'task_started', $fromStatus, TaskStatus::InProgress);
            }

            $oldTaskProgress = $task->progress_percentage;
            $planningItem->update(['progress_percentage' => $progress]);
            $newTaskProgress = $this->calculatePlanningProgress($task);
            $task->update(['progress_percentage' => $newTaskProgress]);
            $this->recordHistory(
                $task,
                $actor,
                'planning_progress',
                oldProgress: $oldTaskProgress,
                newProgress: $newTaskProgress,
            );

            return $this->loadTask($task);
        });
    }

    public function requestCompletion(Task $task, User $actor): Task
    {
        return DB::transaction(function () use ($task, $actor): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            if ($task->submission_type !== TaskSubmissionType::Assignment || $task->status !== TaskStatus::InProgress) {
                throw new HttpException(409, 'فقط تسک در حال انجام قابل ارسال برای تأیید پایان است.');
            }

            $this->ensureCompletionProgress($task);

            $from = $task->status;
            $task->update([
                'status' => TaskStatus::PendingCompletionApproval,
                'completion_requested_at' => now(),
                'rejection_reason' => null,
            ]);
            $this->recordHistory($task, $actor, 'completion_requested', $from, TaskStatus::PendingCompletionApproval);

            return $this->loadTask($task);
        });
    }

    public function approveCompletion(Task $task, User $actor): Task
    {
        return DB::transaction(function () use ($task, $actor): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            if ($task->submission_type !== TaskSubmissionType::Assignment
                || $task->status !== TaskStatus::PendingCompletionApproval) {
                throw new HttpException(409, 'این تسک در انتظار تأیید پایان نیست.');
            }

            $this->ensureCompletionProgress($task);

            $from = $task->status;
            $task->update([
                'status' => TaskStatus::Completed,
                'completed_at' => now(),
                'rejection_reason' => null,
            ]);
            $this->recordHistory($task, $actor, 'completion_approved', $from, TaskStatus::Completed);

            return $this->loadTask($task);
        });
    }

    public function rejectCompletion(Task $task, User $actor, string $reason): Task
    {
        return DB::transaction(function () use ($task, $actor, $reason): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            if ($task->submission_type !== TaskSubmissionType::Assignment
                || $task->status !== TaskStatus::PendingCompletionApproval) {
                throw new HttpException(409, 'این تسک در انتظار تأیید پایان نیست.');
            }

            $from = $task->status;
            $context = $this->completionContext($task);
            $task->update([
                'status' => TaskStatus::InProgress,
                'completion_requested_at' => null,
                'rejection_reason' => $reason,
            ]);
            $this->recordHistory($task, $actor, 'completion_rejected', $from, TaskStatus::InProgress, reason: $reason, context: $context);

            return $this->loadTask($task);
        });
    }

    private function submit(Task $task, User $actor): void
    {
        $fromStatus = $task->status;
        $allowedStatuses = $task->submission_type === TaskSubmissionType::Assignment
            ? [TaskStatus::Draft, TaskStatus::RevisionRequested]
            : [TaskStatus::Draft];
        if (! in_array($task->status, $allowedStatuses, true)) {
            throw new HttpException(409, 'فقط پیش‌نویس قابل ارسال است.');
        }

        if ($task->submission_type === TaskSubmissionType::Assignment) {
            $this->ensureAssignmentOwner($task, $actor);
            $this->ensureAssignmentAssignee(
                $task->participantRecords()->where('role', TaskParticipantRole::Assignee->value)->pluck('user_id')->all(),
                $actor,
            );
        }

        $participantIds = $task->participantRecords()->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $this->ensureSelectedUsersRemainValid($task, $actor, $participantIds);

        $assigneeIds = $task->participantRecords()
            ->where('role', TaskParticipantRole::Assignee->value)
            ->pluck('user_id')
            ->all();

        if ($assigneeIds === []) {
            throw new HttpException(422, 'برای ارسال تسک حداقل یک مسئول انجام لازم است.');
        }

        if ($task->duration_minutes === null || $task->duration_minutes < 1) {
            throw new HttpException(422, 'مدت‌زمان هنگام ارسال اجباری و باید معتبر باشد.');
        }

        if ($task->due_date === null) {
            throw new HttpException(422, 'تاریخ اتمام هنگام ارسال اجباری است.');
        }

        if ($task->due_date?->isBefore(today())) {
            throw new HttpException(422, 'تاریخ اتمام در زمان ارسال نمی‌تواند گذشته باشد.');
        }

        $submissionType = $this->resolveSubmissionType($task, $actor, $assigneeIds);
        $this->validateCompleteSubmission($task, $submissionType);
        $newStatus = TaskStatus::PendingApproval;

        $task->update([
            'submission_type' => $submissionType,
            'status' => $newStatus,
        ]);
        $this->recordHistory($task, $actor, 'submitted', $fromStatus, $newStatus);
    }

    private function resolveSubmissionType(Task $task, User $actor, array $assigneeIds): TaskSubmissionType
    {
        if ($actor->isSuperAdmin()) {
            return $task->submission_type ?? TaskSubmissionType::Assignment;
        }

        $type = $task->submission_type ?? TaskSubmissionType::Assignment;
        if (! $actor->orgPositions()->exists()) {
            throw new HttpException(403, 'کاربر ایجادکننده جایگاه سازمانی ندارد.');
        }
        if ($type === TaskSubmissionType::Request) {
            $this->ensureRequestAssignees($actor, $assigneeIds);
        } else {
            $this->ensureAssignmentAssignee($assigneeIds, $actor);
        }

        return $type;
    }

    private function validateCompleteSubmission(Task $task, TaskSubmissionType $submissionType): void
    {
        $errors = [];
        if (blank($task->title)) {
            $errors['title'] = 'عنوان هنگام ارسال اجباری است.';
        }
        if (blank($task->short_description)) {
            $errors['short_description'] = 'توضیحات مختصر هنگام ارسال اجباری است.';
        }

        if ($submissionType === TaskSubmissionType::Request) {
            if (! $task->tags()->exists()) {
                $errors['tags'] = 'برای ارسال درخواست حداقل یک تگ لازم است.';
            }
            foreach ([
                'follower_ids' => TaskParticipantRole::Follower,
                'supervisor_ids' => TaskParticipantRole::Supervisor,
            ] as $field => $role) {
                if (! $task->participantRecords()->where('role', $role->value)->exists()) {
                    $errors[$field] = "برای ارسال درخواست حداقل یک {$role->value} لازم است.";
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function ensureSelectedUsersRemainValid(Task $task, User $actor, array $participantIds): void
    {
        $assigneeIds = $task->participantRecords()->where('role', TaskParticipantRole::Assignee->value)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $otherParticipants = $task->participantRecords()->where('role', '!=', TaskParticipantRole::Assignee->value)->get();
        $selectedIds = collect($participantIds)
            ->push($task->requester_id, $task->financial_provider_user_id, $task->equipment_provider_user_id)
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $activeIds = User::query()->whereKey($selectedIds)->where('is_active', true)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (array_diff($selectedIds, $activeIds) !== []) {
            throw ValidationException::withMessages(['users' => 'تمام کاربران انتخاب‌شده باید فعال باشند.']);
        }

        if ($task->submission_type === TaskSubmissionType::Request) {
            $this->ensureRequestAssignees($actor, $assigneeIds);
        } else {
            $this->ensureAssignmentAssignee($assigneeIds, $actor);
        }

        $otherIds = $otherParticipants
            ->reject(fn ($participant) => $task->submission_type === TaskSubmissionType::Request
                && in_array($participant->role, [TaskParticipantRole::Follower, TaskParticipantRole::Supervisor], true)
                && in_array((int) $participant->user_id, $assigneeIds, true))
            ->pluck('user_id')->push($task->requester_id, $task->financial_provider_user_id, $task->equipment_provider_user_id)
            ->filter()->map(fn ($id) => (int) $id)->unique()->all();
        if (! $actor->isSuperAdmin() && array_diff($otherIds, $this->allowedUserIds($actor)) !== []) {
            throw new HttpException(403, 'یکی از کاربران انتخاب‌شده خارج از محدوده سازمانی مجاز است.');
        }
    }

    private function isWithinLevelLimit(int $ancestorId, int $descendantId, array $parents, ?int $limit): bool
    {
        $distance = $this->positionDistance($ancestorId, $descendantId, $parents);

        return $distance !== null && ($limit === null || $distance <= $limit);
    }

    private function positionDistance(int $ancestorId, int $descendantId, array $parents): ?int
    {
        if ($ancestorId === $descendantId) {
            return 0;
        }

        $currentId = $parents[$descendantId] ?? null;
        $visited = [];
        $distance = 1;

        while ($currentId !== null && ! isset($visited[$currentId])) {
            if ((int) $currentId === $ancestorId) {
                return $distance;
            }

            $visited[$currentId] = true;
            $currentId = $parents[$currentId] ?? null;
            $distance++;
        }

        return null;
    }

    private function ensureRequesterCanBeSelected(User $actor, int $requesterId): void
    {
        if (! $actor->isSuperAdmin() && $requesterId !== $actor->id) {
            throw new HttpException(403, 'ثبت تسک به درخواست کاربر دیگر مجاز نیست.');
        }
    }

    private function prepareAssignmentData(array $data, User $actor, ?Task $task = null): array
    {
        if (($data['submission_type'] ?? $task?->submission_type?->value) !== TaskSubmissionType::Assignment->value) {
            return $data;
        }

        if ($task !== null) {
            $this->ensureAssignmentOwner($task, $actor);
        }

        if ((int) ($data['requester_id'] ?? $task?->requester_id ?? $actor->id) !== $actor->id) {
            throw ValidationException::withMessages([
                'requester_id' => 'درخواست‌کننده تسک عادی باید خود شما باشید.',
            ]);
        }

        $assigneeIds = array_key_exists('assignee_ids', $data)
            ? $data['assignee_ids']
            : ($task?->participantRecords()
                ->where('role', TaskParticipantRole::Assignee->value)
                ->pluck('user_id')->all() ?? []);

        if ($assigneeIds === []) {
            $assigneeIds = [$actor->id];
            $data['assignee_ids'] = $assigneeIds;
        }

        $this->ensureAssignmentAssignee($assigneeIds, $actor);
        $data['requester_id'] = $actor->id;
        $data['progress_percentage'] = 0;

        return $data;
    }

    private function ensureAssignmentOwner(Task $task, User $actor): void
    {
        if ($task->created_by !== $actor->id) {
            throw new HttpException(403, 'تسک عادی فقط توسط ایجادکننده آن قابل ویرایش و ارسال است.');
        }

        if ($task->requester_id !== $actor->id) {
            throw ValidationException::withMessages([
                'requester_id' => 'درخواست‌کننده تسک عادی باید خود شما باشید.',
            ]);
        }
    }

    private function ensureAssignmentAssignee(mixed $assigneeIds, User $actor): void
    {
        if (! is_array($assigneeIds) || count($assigneeIds) !== 1 || (int) reset($assigneeIds) !== $actor->id) {
            throw ValidationException::withMessages([
                'assignee_ids' => 'مسئول انجام تسک عادی فقط خود شما می‌توانید باشید.',
            ]);
        }
    }

    private function ensureOrganizationParticipants(User $actor, array $data): void
    {
        $requestAssigneeIds = [];
        if (($data['submission_type'] ?? null) === TaskSubmissionType::Request->value) {
            $requestAssigneeIds = array_map('intval', $data['assignee_ids'] ?? []);
            $this->ensureRequestAssignees($actor, $requestAssigneeIds);
        }

        if ($actor->isSuperAdmin()) {
            return;
        }

        $allowed = $this->allowedUserIds($actor);
        $fields = [
            'follower_ids', 'supervisor_ids',
            'financial_provider_user_id', 'equipment_provider_user_id',
        ];

        foreach ($fields as $field) {
            $values = is_array($data[$field] ?? null) ? $data[$field] : [$data[$field] ?? null];
            foreach (array_filter($values, fn ($value) => $value !== null) as $userId) {
                $isRequestAssignee = in_array($field, ['follower_ids', 'supervisor_ids'], true)
                    && in_array((int) $userId, $requestAssigneeIds, true);
                if (! $isRequestAssignee && ! in_array((int) $userId, $allowed, true)) {
                    throw new HttpException(403, 'انتخاب کاربر خارج از شاخه سازمانی مجاز نیست.');
                }
            }
        }
    }

    private function requestPositionIds(User $actor): array
    {
        $positions = $actor->orgPositions()->get(['org_positions.id', 'parent_id']);
        $parents = $this->positionParents();
        $ids = $this->descendantPositionIds($actor);
        foreach ($positions as $position) {
            foreach ($parents as $id => $parentId) {
                if ($id === $position->id || ($position->parent_id !== null && $parentId === $position->parent_id)) {
                    $ids[] = (int) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function ensureRequestAssignees(User $actor, array $ids): void
    {
        if (in_array($actor->id, array_map('intval', $ids), true)) {
            throw ValidationException::withMessages([
                'assignee_ids' => 'در درخواست نمی‌توانید خودتان را مسئول انجام انتخاب کنید؛ از تب تسک استفاده کنید.',
            ]);
        }

        if ($actor->isSuperAdmin()) {
            return;
        }
        $allowed = User::query()->where('is_active', true)
            ->whereHas('orgPositions', fn ($query) => $query->whereIn('org_positions.id', $this->requestPositionIds($actor)))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (array_diff(array_map('intval', $ids), $allowed) !== []) {
            throw new HttpException(403, 'مخاطب درخواست باید هم‌رده یا زیرمجموعه مجاز باشد.');
        }
    }

    private function allowedUserIds(User $actor): array
    {
        $positionIds = $this->relatedPositionIds($actor);

        return User::query()->where(function ($query) use ($actor, $positionIds): void {
            $query->whereKey($actor->id)
                ->orWhereHas('orgPositions', fn ($query) => $query->whereIn('org_positions.id', $positionIds));
        })
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function relatedPositionIds(User $actor): array
    {
        return array_values(array_unique([...$this->ancestorPositionIds($actor), ...$this->descendantPositionIds($actor)]));
    }

    private function ancestorPositionIds(User $actor): array
    {
        $positions = $actor->orgPositions()->get(['org_positions.id', 'request_up_levels']);
        $parents = $this->positionParents();
        $ids = [];
        foreach ($positions as $position) {
            $current = $parents[$position->id] ?? null;
            $distance = 1;
            while ($current !== null && ($position->request_up_levels === null || $distance <= $position->request_up_levels)) {
                $ids[] = (int) $current;
                $current = $parents[$current] ?? null;
                $distance++;
            }
        }

        return array_values(array_unique($ids));
    }

    private function descendantPositionIds(User $actor): array
    {
        $positions = $actor->orgPositions()->get(['org_positions.id', 'assignment_down_levels']);
        $parents = $this->positionParents();
        $ids = [];
        foreach ($positions as $position) {
            $ids[] = (int) $position->id;
            foreach (array_keys($parents) as $positionId) {
                $distance = $this->positionDistance((int) $position->id, (int) $positionId, $parents);
                if ($distance !== null && ($position->assignment_down_levels === null || $distance <= $position->assignment_down_levels)) {
                    $ids[] = (int) $positionId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array<int, int|null> */
    private function positionParents(): array
    {
        return OrgPosition::query()->pluck('parent_id', 'id')->map(fn ($id) => $id === null ? null : (int) $id)->all();
    }

    private function syncParticipants(Task $task, array $data, bool $creating = false): void
    {
        $participantFields = [
            'assignee_ids' => TaskParticipantRole::Assignee,
            'follower_ids' => TaskParticipantRole::Follower,
            'supervisor_ids' => TaskParticipantRole::Supervisor,
        ];

        foreach ($participantFields as $field => $role) {
            if (! $creating && ! array_key_exists($field, $data)) {
                continue;
            }

            $task->participantRecords()->where('role', $role->value)->delete();
            foreach (array_unique($data[$field] ?? []) as $userId) {
                $task->participantRecords()->create(['user_id' => $userId, 'role' => $role]);
            }
        }
    }

    private function syncTags(Task $task, array $data, bool $creating = false): void
    {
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
            })
            ->all();

        $task->tags()->sync($tagIds);
    }

    private function syncAttachments(Task $task, array $data, User $actor, bool $creating = false): void
    {
        if (! $creating && ! array_key_exists('attachment_file_ids', $data)) {
            return;
        }

        $ids = array_values(array_unique(array_map('intval', $data['attachment_file_ids'] ?? [])));
        $files = MediaFile::query()->whereKey($ids)->where('category', 'attachment')->get();
        if ($files->count() !== count($ids)) {
            throw ValidationException::withMessages(['attachment_file_ids' => 'یکی از فایل‌های پیوست معتبر نیست.']);
        }

        $existingIds = $task->attachments()->pluck('media_files.id')->map(fn ($id) => (int) $id)->all();
        $unauthorized = $files->contains(fn (MediaFile $file): bool => ! $actor->isSuperAdmin()
            && $file->uploaded_by !== $actor->id
            && ! in_array($file->id, $existingIds, true));
        if ($unauthorized) {
            throw new HttpException(403, 'اتصال فایل متعلق به کاربر دیگر مجاز نیست.');
        }

        $task->attachments()->sync($ids);
    }

    private function syncPlanningItems(Task $task, array $data, bool $creating = false): void
    {
        if (! $creating && ! array_key_exists('planning_items', $data)) {
            return;
        }

        $task->planningItems()->delete();
        foreach (array_values($data['planning_items'] ?? []) as $index => $item) {
            $task->planningItems()->create([
                'title' => $item['title'],
                'assignee_user_id' => $item['assignee_user_id'] ?? null,
                'weight' => $item['weight'],
                'progress_percentage' => $task->submission_type === TaskSubmissionType::Assignment
                    ? 0
                    : ($item['progress_percentage'] ?? 0),
                'sort_order' => $item['sort_order'] ?? $index,
            ]);
        }
    }

    private function ensureMeetingAssignees(Task $task, array $data): void
    {
        if (! array_key_exists('assignee_ids', $data)) {
            return;
        }

        $meeting = $task->meetingResolution()->with('meeting')->first()?->meeting;
        if (! $meeting) {
            return;
        }

        $memberIds = $meeting->attendees()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        $invalidIds = array_diff(array_map('intval', $data['assignee_ids']), $memberIds);
        if ($invalidIds !== []) {
            throw ValidationException::withMessages([
                'assignee_ids' => 'همه مسئولان تسک مصوبه باید از اعضای همان جلسه باشند.',
            ]);
        }
    }

    private function calculatePlanningProgress(Task $task): int
    {
        $items = $task->planningItems()->get(['weight', 'progress_percentage']);
        if ($items->isEmpty()) {
            return $task->progress_percentage;
        }

        $totalWeight = (float) $items->sum(fn (TaskPlanningItem $item): float => (float) $item->weight);
        if ($totalWeight <= 0) {
            return (int) round((float) $items->avg('progress_percentage'));
        }

        $weighted = $items->sum(
            fn (TaskPlanningItem $item): float => (float) $item->weight * $item->progress_percentage,
        );

        return max(0, min(100, (int) round($weighted / $totalWeight)));
    }

    private function taskAttributes(array $data): array
    {
        return Arr::except($data, [
            'assignee_ids', 'follower_ids', 'supervisor_ids', 'tags', 'team_member_ids',
            'attachment_file_ids', 'planning_items', 'submit',
        ]);
    }

    private function ensureCompletionProgress(Task $task): void
    {
        if ($task->progress_percentage < 100 || $this->calculatePlanningProgress($task) < 100) {
            throw ValidationException::withMessages([
                'progress_percentage' => 'برای درخواست یا تأیید پایان، پیشرفت تسک باید ۱۰۰ درصد باشد.',
            ]);
        }
    }

    private function completionContext(Task $task): array
    {
        return [
            'completion_requested_at' => $task->completion_requested_at?->toISOString(),
            'completed_at' => $task->completed_at?->toISOString(),
            'due_date' => $task->due_date?->toDateString(),
        ];
    }

    private function recordHistory(
        Task $task,
        User $actor,
        string $action,
        ?TaskStatus $fromStatus = null,
        ?TaskStatus $toStatus = null,
        ?int $oldProgress = null,
        ?int $newProgress = null,
        ?string $reason = null,
        ?array $context = null,
    ): void {
        $task->workflowHistory()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'old_progress' => $oldProgress,
            'new_progress' => $newProgress,
            'reason' => $reason,
            'context' => $context ?? (in_array($action, ['completion_requested', 'completion_approved'], true) ? $this->completionContext($task) : null),
        ]);
    }

    private function loadTask(Task $task, bool $withHistory = false): Task
    {
        $relations = $this->summaryRelations();
        if ($withHistory) {
            $relations[] = 'workflowHistory.actor';
        }

        return $task->fresh($relations);
    }

    /** @return array<int, string> */
    private function summaryRelations(): array
    {
        return [
            'requester', 'creator', 'assignees', 'followers', 'supervisors',
            'participantRecords', 'teamMembers', 'tags', 'attachments', 'planningItems.assignee',
            'financialProvider', 'equipmentProvider', 'meetingResolution.meeting',
            'sourceReport.ccUsers', 'sourceReport.resolution.meeting.attendees',
        ];
    }
}
