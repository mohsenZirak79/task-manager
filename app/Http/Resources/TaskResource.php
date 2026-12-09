<?php

namespace App\Http\Resources;

use App\Enums\TaskStatus;
use App\Enums\TaskSubmissionType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

class TaskResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $request->user()?->loadMissing('accessRoles.permissions');

        $actions = $this->allowedActions($request);
        $attentionActions = $actions;
        if ($this->submission_type !== TaskSubmissionType::Assignment
            && $this->status === TaskStatus::ReadyToStart
            && ! $this->assignees->contains('id', $request->user()->id)) {
            unset($attentionActions['start'], $attentionActions['change_status']);
        }

        return [
            'id' => $this->id,
            'task_number' => $this->task_number,
            'title' => $this->title,
            'short_description' => $this->short_description,
            'request_description' => $this->request_description,
            'duration_minutes' => $this->duration_minutes,
            'due_date' => $this->due_date?->toDateString(),
            'progress_percentage' => $this->progress_percentage,
            'status' => $this->status->value,
            'submission_type' => $this->submission_type?->value,
            'transferred_at' => $this->transferred_at?->toISOString(),
            'transferred_by_user_id' => $this->transferred_by_user_id,
            'assignee_viewed_at' => $this->assignee_viewed_at?->toISOString(),
            'team_members' => $this->teamMembers->map(fn ($member) => [
                ...(new UserSummaryResource($member))->toArray($request),
                'viewed_at' => $member->pivot->viewed_at ? Carbon::parse($member->pivot->viewed_at)->toISOString() : null,
            ])->values(),
            'requester' => new UserSummaryResource($this->requester),
            'creator' => new UserSummaryResource($this->creator),
            'assignees' => UserSummaryResource::collection($this->assignees),
            'followers' => UserSummaryResource::collection($this->followers),
            'supervisors' => UserSummaryResource::collection($this->supervisors),
            'tags' => $this->tags->map(fn ($tag) => [
                'id' => $tag->id,
                'title' => $tag->title,
            ])->values(),
            'attachments' => MediaFileResource::collection($this->attachments),
            'planning_items' => $this->planningItems->map(fn ($item) => [
                'id' => $item->id,
                'assignee_user_id' => $item->assignee_user_id,
                'assignee' => $item->assignee ? new UserSummaryResource($item->assignee) : null,
                'allowed_actions' => ['update_progress' => in_array($this->status, [TaskStatus::ReadyToStart, TaskStatus::InProgress], true) && Gate::forUser($request->user())->allows('updatePlanningProgress', [$this->resource, $item])],
                'title' => $item->title,
                'weight' => $item->weight,
                'progress_percentage' => $item->progress_percentage,
                'sort_order' => $item->sort_order,
            ])->values(),
            'financial_resources' => $this->financial_resources,
            'financial_estimated_cost' => $this->financial_estimated_cost,
            'financial_provider' => $this->financialProvider
                ? new UserSummaryResource($this->financialProvider)
                : null,
            'equipment_resources' => $this->equipment_resources,
            'equipment_estimated_cost' => $this->equipment_estimated_cost,
            'equipment_provider' => $this->equipmentProvider
                ? new UserSummaryResource($this->equipmentProvider)
                : null,
            'rejection_reason' => $this->rejection_reason,
            'report_source' => $this->sourceReport && Gate::forUser($request->user())->allows('view', $this->sourceReport)
                ? ['id' => $this->sourceReport->id, 'title' => $this->sourceReport->title]
                : null,
            'meeting_source' => $this->meetingResolution ? [
                'meeting_id' => $this->meetingResolution->meeting_id,
                'meeting_title' => $this->meetingResolution->meeting?->title,
                'resolution_id' => $this->meetingResolution->id,
                'resolution_title' => $this->meetingResolution->title,
            ] : null,
            'workflow_history' => $this->whenLoaded(
                'workflowHistory',
                fn () => TaskWorkflowHistoryResource::collection($this->workflowHistory),
            ),
            'allowed_actions' => $actions,
            'requires_action' => $actions['acknowledge'] || ($this->status === TaskStatus::RevisionRequested && $actions['submit']) || in_array(true, array_intersect_key($attentionActions, array_flip(['approve', 'reject', 'request_revision', 'approve_assignment', 'request_assignment_revision', 'start', 'update_progress', 'update_planning_progress', 'request_completion', 'approve_completion', 'reject_completion', 'change_status', 'close'])), true),
            'registered_at' => $this->registered_at?->toISOString(),
            'started_at' => $this->started_at?->toISOString(),
            'completion_requested_at' => $this->completion_requested_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'closed_at' => $this->closed_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    private function allowedActions(Request $request): array
    {
        $gate = Gate::forUser($request->user());
        $pendingRequest = $this->status === TaskStatus::PendingApproval
            && $this->submission_type === TaskSubmissionType::Request;
        $assignment = $this->submission_type === TaskSubmissionType::Assignment;
        $pendingAssignment = $assignment && $this->status === TaskStatus::PendingApproval;
        $hasPlanningItems = $this->relationLoaded('planningItems')
            ? $this->planningItems->isNotEmpty()
            : $this->planningItems()->exists();

        return [
            'view' => $gate->allows('view', $this->resource),
            'acknowledge' => $gate->allows('acknowledge', $this->resource),
            'transfer' => $gate->allows('transfer', $this->resource),
            'manage_team' => $gate->allows('manageTeam', $this->resource),
            'edit' => $gate->allows('update', $this->resource),
            'update_planning' => $gate->allows('updatePlanning', $this->resource),
            'delete' => $gate->allows('delete', $this->resource),
            'submit' => $gate->allows('submit', $this->resource),
            'approve' => $pendingRequest && $gate->allows('approve', $this->resource),
            'reject' => $pendingRequest && $gate->allows('reject', $this->resource),
            'request_revision' => $pendingRequest && $gate->allows('requestRevision', $this->resource),
            'close' => ! $assignment
                && $this->status === TaskStatus::Rejected
                && $gate->allows('close', $this->resource),
            'change_status' => ($assignment
                ? $this->status === TaskStatus::ReadyToStart
                : in_array($this->status, [TaskStatus::ReadyToStart, TaskStatus::InProgress, TaskStatus::NotCompleted], true))
                && $gate->allows('changeStatus', $this->resource),
            'update_progress' => $this->status === TaskStatus::InProgress
                && (! $assignment || ! $hasPlanningItems)
                && $gate->allows('updateProgress', $this->resource),
            'comment' => $gate->allows('comment', $this->resource),
            'approve_assignment' => $pendingAssignment && $gate->allows('approve', $this->resource),
            'request_assignment_revision' => $pendingAssignment
                && $gate->allows('requestRevision', $this->resource),
            'start' => $this->status === TaskStatus::ReadyToStart
                && $gate->allows('changeStatus', $this->resource),
            'update_planning_progress' => $hasPlanningItems
                && in_array($this->status, [TaskStatus::ReadyToStart, TaskStatus::InProgress], true)
                && $gate->allows('updatePlanningProgress', $this->resource),
            'request_completion' => $assignment && $this->status === TaskStatus::InProgress
                && $gate->allows('requestCompletion', $this->resource),
            'approve_completion' => $assignment && $this->status === TaskStatus::PendingCompletionApproval
                && $gate->allows('approveCompletion', $this->resource),
            'reject_completion' => $assignment && $this->status === TaskStatus::PendingCompletionApproval
                && $gate->allows('rejectCompletion', $this->resource),
        ];
    }
}
