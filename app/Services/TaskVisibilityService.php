<?php

namespace App\Services;

use App\Enums\TaskParticipantRole;
use App\Enums\TaskStatus;
use App\Enums\TaskSubmissionType;
use App\Models\Task;
use App\Models\User;
use App\Support\AccessRoles;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

class TaskVisibilityService
{
    public const CREATED_BY_ME = 'created_by_me';

    public const ASSIGNED_TO_ME = 'assigned_to_me';

    public const INVOLVED = 'involved';

    public const ACTION_REQUIRED = 'action_required';

    public const ALL = 'all';

    public function resolveScope(?string $scope, ?string $submissionType): string
    {
        if ($scope) {
            return $scope;
        }

        return match ($submissionType) {
            TaskSubmissionType::Request->value => self::CREATED_BY_ME,
            TaskSubmissionType::Assignment->value => self::ASSIGNED_TO_ME,
            default => self::INVOLVED,
        };
    }

    public function apply(Builder $query, User $actor, string $scope): Builder
    {
        $actor->loadMissing('accessRoles.permissions');

        if (in_array($scope, [self::ASSIGNED_TO_ME, self::INVOLVED, self::ACTION_REQUIRED], true)) {
            $query->where(function (Builder $query) use ($actor): void {
                $query->where('created_by', $actor->id)
                    ->orWhere('requester_id', $actor->id)
                    ->orWhereNotIn('status', [
                        TaskStatus::Draft->value,
                        TaskStatus::RevisionRequested->value,
                        TaskStatus::Rejected->value,
                        TaskStatus::Closed->value,
                    ])
                    ->orWhereDoesntHave('participantRecords', fn (Builder $participants) => $participants
                        ->where('user_id', $actor->id)
                        ->where('role', TaskParticipantRole::Assignee->value));
            });
        }

        return match ($scope) {
            self::CREATED_BY_ME => $query->where(fn (Builder $query) => $query
                ->where('created_by', $actor->id)
                ->orWhere('requester_id', $actor->id)),
            self::ASSIGNED_TO_ME => $query->where(fn (Builder $assigned) => $assigned
                ->whereHas('participantRecords', fn (Builder $p) => $p->where('user_id', $actor->id)->where('role', TaskParticipantRole::Assignee->value))
                ->orWhere(fn (Builder $team) => $this->whereTeamMember($team, $actor))),
            self::INVOLVED => $this->applyInvolved($query, $actor),
            self::ACTION_REQUIRED => $this->applyActionRequired($query, $actor),
            self::ALL => $this->applyAll($query, $actor),
            default => throw new HttpException(422, 'محدوده نمایش تسک معتبر نیست.'),
        };
    }

    /** Query equivalent of canView; deliberately independent of list/filter scopes. */
    public function visibleQuery(User $actor): Builder
    {
        $query = Task::query();
        if ($this->canManageAll($actor)) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($actor): void {
            $query->where('created_by', $actor->id)
                ->orWhere('requester_id', $actor->id)
                ->orWhere('financial_provider_user_id', $actor->id)
                ->orWhere('equipment_provider_user_id', $actor->id)
                ->orWhereHas('participantRecords', fn (Builder $query) => $query->where('user_id', $actor->id))
                ->orWhere(fn (Builder $team) => $this->whereTeamMember($team, $actor));
        });
    }

    public function canView(User $actor, Task $task): bool
    {
        return $this->canViewDirectly($actor, $task) || ($actor->is_active
            && ! in_array($task->status, [TaskStatus::Draft, TaskStatus::RevisionRequested, TaskStatus::Rejected, TaskStatus::Closed], true)
            && app(TaskTeamService::class)->isMember($actor, $task));
    }

    public function canViewDirectly(User $actor, Task $task): bool
    {
        if ($this->canManageAll($actor)) {
            return true;
        }

        if (in_array($actor->id, [
            $task->created_by,
            $task->requester_id,
            $task->financial_provider_user_id,
            $task->equipment_provider_user_id,
        ], true)) {
            return true;
        }

        return $task->relationLoaded('participantRecords')
            ? $task->participantRecords->contains('user_id', $actor->id)
            : $task->participantRecords()->where('user_id', $actor->id)->exists();
    }

    public function canManageAll(User $actor): bool
    {
        return $actor->isSuperAdmin() || $actor->hasPermission(Permissions::TASKS_VIEW_ALL);
    }

    public function canReviewRequest(User $actor, Task $task, string $permission): bool
    {
        return $actor->hasPermission($permission)
            && $task->submission_type === TaskSubmissionType::Request
            && $this->hasParticipantRole($task, $actor, TaskParticipantRole::Assignee);
    }

    public function isAssignmentAssignee(User $actor, Task $task): bool
    {
        return $task->submission_type === TaskSubmissionType::Assignment
            && $this->hasParticipantRole($task, $actor, TaskParticipantRole::Assignee);
    }

    public function canChangeStatus(User $actor, Task $task): bool
    {
        return $actor->hasPermission(Permissions::TASKS_UPDATE_STATUS)
            && ($this->canManageAll($actor)
                || in_array($actor->id, [$task->created_by, $task->requester_id], true)
                || $this->hasParticipantRole($task, $actor, TaskParticipantRole::Assignee)
                || $this->hasParticipantRole($task, $actor, TaskParticipantRole::Supervisor));
    }

    public function canUpdateProgress(User $actor, Task $task): bool
    {
        return $actor->hasPermission(Permissions::TASKS_UPDATE_PROGRESS)
            && $this->hasParticipantRole($task, $actor, TaskParticipantRole::Assignee);
    }

    private function applyInvolved(Builder $query, User $actor): Builder
    {
        return $query->where(function (Builder $query) use ($actor): void {
            $query->where('financial_provider_user_id', $actor->id)
                ->orWhere(fn (Builder $team) => $this->whereTeamMember($team, $actor))
                ->orWhereHas('participantRecords', fn (Builder $query) => $query
                    ->where('user_id', $actor->id)
                    ->whereIn('role', [
                        TaskParticipantRole::Assignee->value,
                        TaskParticipantRole::Follower->value,
                        TaskParticipantRole::Supervisor->value,
                    ]));
        });
    }

    private function applyActionRequired(Builder $query, User $actor): Builder
    {
        $manageAll = $this->canManageAll($actor);

        return $query->where(function (Builder $actions) use ($actor, $manageAll): void {
            $hasAction = false;

            $assignmentStatuses = [];
            if ($actor->hasPermission(Permissions::TASKS_APPROVE) || $actor->hasPermission(Permissions::TASKS_REJECT)) {
                $assignmentStatuses[] = TaskStatus::PendingApproval->value;
            }
            if ($actor->hasPermission(Permissions::TASKS_UPDATE_STATUS)) {
                $assignmentStatuses[] = TaskStatus::ReadyToStart->value;
                $assignmentStatuses[] = TaskStatus::InProgress->value;
            }
            if ($actor->hasPermission(Permissions::TASKS_UPDATE_PROGRESS)) {
                $assignmentStatuses[] = TaskStatus::ReadyToStart->value;
                $assignmentStatuses[] = TaskStatus::InProgress->value;
            }
            if ($assignmentStatuses) {
                $actions->where(fn (Builder $assignment) => $assignment
                    ->where('submission_type', TaskSubmissionType::Assignment->value)
                    ->whereIn('status', array_unique($assignmentStatuses))
                    ->when(! $actor->hasPermission(Permissions::TASKS_UPDATE_STATUS), fn (Builder $progress) => $progress->where(fn (Builder $states) => $states->where('status', '!=', TaskStatus::ReadyToStart->value)->orWhereHas('planningItems')))
                    ->whereHas('participantRecords', fn (Builder $participants) => $participants
                        ->where('user_id', $actor->id)->where('role', TaskParticipantRole::Assignee->value)));
                $hasAction = true;
            }
            if ($actor->hasPermission(Permissions::TASKS_APPROVE) || $actor->hasPermission(Permissions::TASKS_REJECT)) {
                $method = $hasAction ? 'orWhere' : 'where';
                $actions->{$method}(fn (Builder $assignment) => $assignment
                    ->where('submission_type', TaskSubmissionType::Assignment->value)
                    ->where('status', TaskStatus::PendingCompletionApproval->value)->where('created_by', $actor->id));
                $hasAction = true;
            }
            if ($actor->hasPermission(Permissions::TASKS_UPDATE)) {
                $method = $hasAction ? 'orWhere' : 'where';
                $actions->{$method}(fn (Builder $revision) => $revision
                    ->where('status', TaskStatus::RevisionRequested->value)
                    ->where(function (Builder $owner) use ($actor): void {
                        $owner->where(function (Builder $assignment) use ($actor): void {
                            $assignment->where('submission_type', TaskSubmissionType::Assignment->value)->where('created_by', $actor->id)->where('requester_id', $actor->id);
                        })->orWhere(function (Builder $request) use ($actor): void {
                            $request->where('submission_type', TaskSubmissionType::Request->value)->where(fn (Builder $owners) => $owners->where('created_by', $actor->id)->orWhere('requester_id', $actor->id));
                        });
                    }));
                $hasAction = true;
            }

            if ($actor->hasPermission(Permissions::TASKS_APPROVE) || $actor->hasPermission(Permissions::TASKS_REJECT)) {
                $method = $hasAction ? 'orWhere' : 'where';
                $actions->{$method}(function (Builder $query) use ($actor): void {
                    $query->where('submission_type', TaskSubmissionType::Request->value)
                        ->where('status', TaskStatus::PendingApproval->value)
                        ->where(fn (Builder $query) => $this->whereParticipant(
                            $query,
                            $actor,
                            [TaskParticipantRole::Assignee],
                        ));
                });
                $hasAction = true;
            }

            if ($actor->hasPermission(Permissions::TASKS_UPDATE_STATUS)) {
                $method = $hasAction ? 'orWhere' : 'where';
                $actions->{$method}(function (Builder $query) use ($actor, $manageAll): void {
                    $query->where(function (Builder $query): void {
                        $query->whereNull('submission_type')
                            ->orWhere('submission_type', '!=', TaskSubmissionType::Assignment->value);
                    })->whereIn('status', [
                        TaskStatus::ReadyToStart->value,
                        TaskStatus::InProgress->value,
                        TaskStatus::NotCompleted->value,
                    ]);
                    $query->where(fn (Builder $transfer) => $transfer->whereNull('transferred_at')
                        ->orWhereHas('participantRecords', fn (Builder $p) => $p->where('user_id', $actor->id)->where('role', TaskParticipantRole::Assignee->value)));
                    $query->where(fn (Builder $start) => $start->where('status', '!=', TaskStatus::ReadyToStart->value)
                        ->orWhere(fn (Builder $assignee) => $this->whereParticipant($assignee, $actor, [TaskParticipantRole::Assignee])));
                    if (! $manageAll) {
                        $query->where(function (Builder $query) use ($actor): void {
                            $query->where('created_by', $actor->id)
                                ->orWhere('requester_id', $actor->id)
                                ->orWhereHas('participantRecords', fn (Builder $query) => $query
                                    ->where('user_id', $actor->id)
                                    ->whereIn('role', [
                                        TaskParticipantRole::Assignee->value,
                                        TaskParticipantRole::Supervisor->value,
                                    ]));
                        });
                    }
                });
                $hasAction = true;
            }

            if ($actor->hasPermission(Permissions::TASKS_UPDATE_PROGRESS)) {
                $method = $hasAction ? 'orWhere' : 'where';
                $actions->{$method}(function (Builder $query) use ($actor): void {
                    $query->where(function (Builder $query): void {
                        $query->whereNull('submission_type')
                            ->orWhere('submission_type', '!=', TaskSubmissionType::Assignment->value);
                    })->where(fn (Builder $states) => $states->where('status', TaskStatus::InProgress->value)->orWhere(fn (Builder $planning) => $planning->where('status', TaskStatus::ReadyToStart->value)->whereHas('planningItems')))
                        ->where(fn (Builder $query) => $this->whereParticipant(
                            $query,
                            $actor,
                            [TaskParticipantRole::Assignee],
                        ));
                });
                $hasAction = true;
            }

            if ($actor->hasPermission(Permissions::TASKS_UPDATE_STATUS)
                && ($actor->isSuperAdmin() || $actor->hasAccessRole(AccessRoles::ADMIN))) {
                $method = $hasAction ? 'orWhere' : 'where';
                $actions->{$method}(fn (Builder $query) => $query
                    ->where('submission_type', TaskSubmissionType::Request->value)
                    ->where('status', TaskStatus::Rejected->value));
                $hasAction = true;
            }

            if ($actor->hasPermission(Permissions::TASKS_VIEW)) {
                $method = $hasAction ? 'orWhere' : 'where';
                $actions->{$method}(function (Builder $team) use ($actor): void {
                    $team->whereIn('status', [TaskStatus::PendingApproval->value, TaskStatus::ReadyToStart->value, TaskStatus::InProgress->value, TaskStatus::PendingCompletionApproval->value])
                        ->whereHas('teamMembers', fn (Builder $users) => $users->whereKey($actor->id)->whereNull('task_team_members.viewed_at'));
                });
                $hasAction = true;
            }
            if ($actor->hasPermission(Permissions::TASKS_UPDATE_PROGRESS)) {
                $method = $hasAction ? 'orWhere' : 'where';
                $actions->{$method}(fn (Builder $team) => $team->where('status', TaskStatus::InProgress->value)
                    ->whereHas('teamMembers', fn (Builder $users) => $users->whereKey($actor->id)->whereNotNull('task_team_members.viewed_at'))
                    ->whereHas('planningItems', fn (Builder $items) => $items->where('assignee_user_id', $actor->id)));
                $hasAction = true;
            }
            if (! $hasAction) {
                $actions->whereRaw('1 = 0');
            }
        });
    }

    private function whereTeamMember(Builder $query, User $actor): Builder
    {
        return $query->whereNotIn('status', [TaskStatus::Draft->value, TaskStatus::RevisionRequested->value, TaskStatus::Rejected->value, TaskStatus::Closed->value])
            ->whereHas('teamMembers', fn (Builder $users) => $users->whereKey($actor->id));
    }

    private function applyAll(Builder $query, User $actor): Builder
    {
        if (! $this->canManageAll($actor)) {
            throw new HttpException(403, 'دسترسی به همه تسک‌ها مجاز نیست.');
        }

        return $query;
    }

    private function hasParticipantRole(Task $task, User $actor, TaskParticipantRole $role): bool
    {
        if ($task->relationLoaded('participantRecords')) {
            return $task->participantRecords->contains(
                fn ($participant): bool => $participant->user_id === $actor->id && $participant->role === $role,
            );
        }

        return $task->participantRecords()
            ->where('user_id', $actor->id)
            ->where('role', $role->value)
            ->exists();
    }

    /** @param list<TaskParticipantRole> $roles */
    private function whereParticipant(Builder $query, User $actor, array $roles): Builder
    {
        return $query->whereHas('participantRecords', fn (Builder $query) => $query
            ->where('user_id', $actor->id)
            ->whereIn('role', array_map(fn (TaskParticipantRole $role) => $role->value, $roles)));
    }
}
