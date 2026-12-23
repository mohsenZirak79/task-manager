<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\ChatPushController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ListFilterOptionsController;
use App\Http\Controllers\Api\V1\MeetingController;
use App\Http\Controllers\Api\V1\MeetingResolutionController;
use App\Http\Controllers\Api\V1\OrgPositionController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ReportCommentController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReportTagController;
use App\Http\Controllers\Api\V1\ReportTaskController;
use App\Http\Controllers\Api\V1\TaskCommentController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TaskExecutionController;
use App\Http\Controllers\Api\V1\TaskTagController;
use App\Http\Controllers\Api\V1\UploadController;
use App\Http\Controllers\Api\V1\UserController;
use App\Support\Permissions;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:registration');
    Route::post('auth/identify', [AuthController::class, 'identify'])->middleware('throttle:login');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('auth/otp/send', [AuthController::class, 'sendOtp'])->middleware('throttle:otp');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
    Route::post('auth/password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:otp');
    Route::post('auth/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:otp-verify');
    Route::post('auth/password/set', [AuthController::class, 'setPassword'])->middleware('throttle:otp-verify');

    Route::middleware(['auth:sanctum', 'last.activity'])->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::middleware('active')->group(function (): void {
            Route::post('auth/password/change', [AuthController::class, 'changePassword'])->middleware('throttle:password-change');
            Route::get('dashboard', DashboardController::class);
            Route::prefix('projects')->middleware('permission:'.Permissions::TASKS_VIEW)->controller(ProjectController::class)->group(function (): void {
                Route::get('tags', 'tags');
                Route::get('summary', 'summary');
                Route::get('timeline', 'timeline');
                Route::get('reports', 'reports');
            });
            Route::get('dashboard/projects', [DashboardController::class, 'projects'])->middleware('permission:'.Permissions::TASKS_VIEW);
            Route::get('me', [ProfileController::class, 'show']);
            Route::get('chat/push/config', [ChatPushController::class, 'config']);
            Route::post('chat/push/subscriptions', [ChatPushController::class, 'store'])->middleware('throttle:10,1,chat-push:');
            Route::delete('chat/push/subscriptions', [ChatPushController::class, 'destroy'])->middleware('throttle:10,1,chat-push:');
            Route::prefix('chat')->controller(ChatController::class)->group(function (): void {
                Route::get('users', 'users')->middleware('throttle:60,1,chat-users:');
                Route::get('unread', 'unread');
                Route::get('stream', 'stream')->middleware('throttle:20,1,chat-stream:');
                Route::get('conversations', 'index');
                Route::post('conversations', 'store')->middleware('throttle:20,1,chat-create:');
                Route::get('conversations/{conversation}', 'show')->whereNumber('conversation');
                Route::get('conversations/{conversation}/messages', 'messages')->whereNumber('conversation');
                Route::post('conversations/{conversation}/messages', 'send')->whereNumber('conversation')->middleware('throttle:60,1,chat-send:');
                Route::post('conversations/{conversation}/read', 'read')->whereNumber('conversation');
            });
            Route::post('uploads/images', [UploadController::class, 'image']);
            Route::post('uploads/files', [UploadController::class, 'file']);
            Route::delete('uploads/files/{file}', [UploadController::class, 'destroyFile'])->whereNumber('file');

            Route::get('meetings/eligible-users', [MeetingController::class, 'eligibleUsers']);
            Route::get('meetings', [MeetingController::class, 'index'])->middleware('permission:'.Permissions::MEETINGS_VIEW);
            Route::post('meetings', [MeetingController::class, 'store'])->middleware('permission:'.Permissions::MEETINGS_CREATE);
            Route::get('meetings/{meeting}', [MeetingController::class, 'show'])->middleware('permission:'.Permissions::MEETINGS_VIEW)->whereNumber('meeting');
            Route::patch('meetings/{meeting}', [MeetingController::class, 'update'])->middleware('permission:'.Permissions::MEETINGS_UPDATE)->whereNumber('meeting');
            Route::delete('meetings/{meeting}', [MeetingController::class, 'destroy'])->middleware('permission:'.Permissions::MEETINGS_DELETE)->whereNumber('meeting');
            Route::post('meetings/{meeting}/submit', [MeetingController::class, 'submit'])->middleware('permission:'.Permissions::MEETINGS_UPDATE)->whereNumber('meeting');
            Route::post('meetings/{meeting}/complete', [MeetingController::class, 'complete'])->middleware('can:complete,meeting')->whereNumber('meeting');
            Route::post('meetings/{meeting}/start', [MeetingController::class, 'start'])->whereNumber('meeting');
            Route::post('meetings/{meeting}/sign', [MeetingController::class, 'sign'])->middleware('permission:'.Permissions::MEETINGS_VIEW)->whereNumber('meeting');
            Route::post('meetings/{meeting}/view', [MeetingController::class, 'acknowledge'])->whereNumber('meeting');
            Route::post('meetings/{meeting}/resolutions', [MeetingResolutionController::class, 'store'])->middleware('can:manageResolutions,meeting')->whereNumber('meeting');
            Route::put('meetings/{meeting}/resolutions/order', [MeetingResolutionController::class, 'reorder'])->middleware('can:manageResolutions,meeting')->whereNumber('meeting');
            Route::patch('meetings/{meeting}/resolutions/{resolution}', [MeetingResolutionController::class, 'update'])->middleware('can:manageResolutions,meeting')->whereNumber(['meeting', 'resolution']);
            Route::delete('meetings/{meeting}/resolutions/{resolution}', [MeetingResolutionController::class, 'destroy'])->middleware('can:manageResolutions,meeting')->whereNumber(['meeting', 'resolution']);
            Route::post('meetings/{meeting}/resolutions/{resolution}/create-task', [MeetingResolutionController::class, 'createTask'])->middleware(['can:manageResolutions,meeting', 'permission:'.Permissions::TASKS_CREATE])->whereNumber(['meeting', 'resolution']);
            Route::post('meetings/{meeting}/resolutions/{resolution}/link-task', [MeetingResolutionController::class, 'linkTask'])->middleware(['can:manageResolutions,meeting', 'permission:'.Permissions::TASKS_VIEW])->whereNumber(['meeting', 'resolution']);
            Route::get('meetings/{meeting}/resolutions/{resolution}/report', [ReportController::class, 'showForResolution'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber(['meeting', 'resolution']);
            Route::post('meetings/{meeting}/resolutions/{resolution}/report', [ReportController::class, 'store'])->middleware(['can:manageResolutions,meeting', 'permission:'.Permissions::REPORTS_MANAGE])->whereNumber(['meeting', 'resolution']);

            Route::post('reports/{report}/create-task', [ReportTaskController::class, 'store'])->middleware(['permission:'.Permissions::REPORTS_VIEW, 'permission:'.Permissions::TASKS_CREATE])->whereNumber('report');
            Route::get('reports/{report}/tasks', [ReportTaskController::class, 'index'])->middleware(['permission:'.Permissions::REPORTS_VIEW, 'permission:'.Permissions::TASKS_VIEW])->whereNumber('report');
            Route::get('reports', [ReportController::class, 'index'])->middleware('permission:'.Permissions::REPORTS_VIEW);
            Route::post('reports', [ReportController::class, 'storeStandalone'])->middleware('permission:'.Permissions::REPORTS_MANAGE);
            Route::get('reports/filter-options/users', [ListFilterOptionsController::class, 'reportUsers'])->middleware('permission:'.Permissions::REPORTS_VIEW);
            Route::get('reports/eligible-users', [ReportController::class, 'eligibleUsers'])->middleware('permission:'.Permissions::REPORTS_MANAGE);
            Route::get('report-tags', [ReportTagController::class, 'index'])->middleware('permission:'.Permissions::REPORTS_VIEW);
            Route::post('reports/{report}/send', [ReportController::class, 'send'])->middleware('permission:'.Permissions::REPORTS_MANAGE)->whereNumber('report');
            Route::post('reports/{report}/view', [ReportController::class, 'markViewed'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber('report');
            Route::post('reports/{report}/deactivate', [ReportController::class, 'deactivate'])->middleware('permission:'.Permissions::REPORTS_MANAGE)->whereNumber('report');
            Route::post('reports/{report}/activate', [ReportController::class, 'activate'])->middleware('permission:'.Permissions::REPORTS_MANAGE)->whereNumber('report');
            Route::get('reports/{report}/comments/mention-users', [ReportCommentController::class, 'mentionUsers'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber('report');
            Route::put('reports/{report}/comments/{comment}/reaction', [ReportCommentController::class, 'reaction'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber(['report', 'comment']);
            Route::get('reports/{report}/comments', [ReportCommentController::class, 'index'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber(['report', 'comment']);
            Route::post('reports/{report}/comments', [ReportCommentController::class, 'store'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber(['report', 'comment']);
            Route::patch('reports/{report}/comments/{comment}', [ReportCommentController::class, 'update'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber(['report', 'comment']);
            Route::delete('reports/{report}/comments/{comment}', [ReportCommentController::class, 'destroy'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber(['report', 'comment']);
            Route::get('reports/{report}', [ReportController::class, 'show'])->middleware('permission:'.Permissions::REPORTS_VIEW)->whereNumber('report');
            Route::patch('reports/{report}', [ReportController::class, 'update'])->middleware('permission:'.Permissions::REPORTS_MANAGE)->whereNumber('report');
            Route::delete('reports/{report}', [ReportController::class, 'destroy'])->middleware('permission:'.Permissions::REPORTS_MANAGE)->whereNumber('report');

            Route::get('tasks', [TaskController::class, 'index'])->middleware('permission:'.Permissions::TASKS_VIEW);
            Route::post('tasks', [TaskController::class, 'store'])->middleware('permission:'.Permissions::TASKS_CREATE);
            Route::get('tasks/filter-options/users', [ListFilterOptionsController::class, 'taskUsers'])->middleware('permission:'.Permissions::TASKS_VIEW);
            Route::get('tasks/team-users', [TaskExecutionController::class, 'users']);
            Route::post('tasks/{task}/acknowledge', [TaskExecutionController::class, 'acknowledge'])->whereNumber('task');
            Route::post('tasks/{task}/transfer', [TaskExecutionController::class, 'transfer'])->whereNumber('task');
            Route::patch('tasks/{task}/team', [TaskExecutionController::class, 'update'])->whereNumber('task');
            Route::get('tasks/eligible-users', [TaskController::class, 'eligibleUsers']);
            Route::get('task-tags', [TaskTagController::class, 'index'])->middleware('permission:'.Permissions::TASKS_VIEW);
            Route::get('tasks/{task}', [TaskController::class, 'show'])->middleware('permission:'.Permissions::TASKS_VIEW);
            Route::patch('tasks/{task}', [TaskController::class, 'update'])->middleware('permission:'.Permissions::TASKS_UPDATE);
            Route::delete('tasks/{task}', [TaskController::class, 'destroy'])->middleware('permission:'.Permissions::TASKS_DELETE);
            Route::post('tasks/{task}/approve', [TaskController::class, 'approve'])->middleware('permission:'.Permissions::TASKS_APPROVE);
            Route::post('tasks/{task}/reject', [TaskController::class, 'reject'])->middleware('permission:'.Permissions::TASKS_REJECT);
            Route::post('tasks/{task}/request-revision', [TaskController::class, 'requestRevision'])->middleware('permission:'.Permissions::TASKS_REJECT);
            Route::post('tasks/{task}/status', [TaskController::class, 'changeStatus'])->middleware('permission:'.Permissions::TASKS_UPDATE_STATUS);
            Route::post('tasks/{task}/progress', [TaskController::class, 'updateProgress'])->middleware('permission:'.Permissions::TASKS_UPDATE_PROGRESS);
            Route::patch('tasks/{task}/planning', [TaskController::class, 'updatePlanning'])->middleware('permission:'.Permissions::TASKS_UPDATE)->whereNumber('task');
            Route::patch('tasks/{task}/planning-items/{planningItem}', [TaskController::class, 'updatePlanningProgress'])->middleware('permission:'.Permissions::TASKS_UPDATE_PROGRESS)->whereNumber(['task', 'planningItem']);
            Route::post('tasks/{task}/completion/request', [TaskController::class, 'requestCompletion'])->middleware('permission:'.Permissions::TASKS_UPDATE_STATUS)->whereNumber('task');
            Route::post('tasks/{task}/completion/approve', [TaskController::class, 'approveCompletion'])->middleware('permission:'.Permissions::TASKS_APPROVE)->whereNumber('task');
            Route::post('tasks/{task}/completion/reject', [TaskController::class, 'rejectCompletion'])->middleware('permission:'.Permissions::TASKS_REJECT)->whereNumber('task');
            Route::get('tasks/{task}/comments/mention-users', [TaskCommentController::class, 'mentionUsers'])->whereNumber('task');
            Route::get('tasks/{task}/comments', [TaskCommentController::class, 'index']);
            Route::post('tasks/{task}/comments', [TaskCommentController::class, 'store']);
            Route::patch('tasks/{task}/comments/{comment}', [TaskCommentController::class, 'update'])->whereNumber(['task', 'comment']);
            Route::delete('tasks/{task}/comments/{comment}', [TaskCommentController::class, 'destroy'])->whereNumber(['task', 'comment']);
            Route::put('tasks/{task}/comments/{comment}/reaction', [TaskCommentController::class, 'reaction'])->whereNumber(['task', 'comment']);

            Route::get('org-positions/available-users', [OrgPositionController::class, 'availableUsers'])->middleware('permission:'.Permissions::ORG_POSITIONS_VIEW);
            Route::get('org-positions', [OrgPositionController::class, 'index'])->middleware('permission:'.Permissions::ORG_POSITIONS_VIEW);
            Route::post('org-positions', [OrgPositionController::class, 'store'])->middleware('permission:'.Permissions::ORG_POSITIONS_CREATE);
            Route::get('org-positions/{org_position}', [OrgPositionController::class, 'show'])->middleware('permission:'.Permissions::ORG_POSITIONS_VIEW)->whereNumber('org_position');
            Route::match(['put', 'patch'], 'org-positions/{org_position}', [OrgPositionController::class, 'update'])->middleware('permission:'.Permissions::ORG_POSITIONS_UPDATE)->whereNumber('org_position');
            Route::delete('org-positions/{org_position}', [OrgPositionController::class, 'destroy'])->middleware('permission:'.Permissions::ORG_POSITIONS_DELETE)->whereNumber('org_position');

            Route::get('users/filter-options/org-positions', [ListFilterOptionsController::class, 'userPositions'])->middleware('permission:'.Permissions::USERS_VIEW);
            Route::get('users', [UserController::class, 'index'])->middleware('permission:'.Permissions::USERS_VIEW);
            Route::post('users', [UserController::class, 'store'])->middleware('permission:'.Permissions::USERS_CREATE);
            Route::get('users/{user}', [UserController::class, 'show'])->middleware('permission:'.Permissions::USERS_VIEW);
            Route::match(['put', 'patch'], 'users/{user}', [UserController::class, 'update'])->middleware('permission:'.Permissions::USERS_UPDATE);
            Route::delete('users/{user}', [UserController::class, 'destroy'])->middleware('permission:'.Permissions::USERS_DELETE);
            Route::post('users/{user}/activate', [UserController::class, 'activate'])->middleware('permission:'.Permissions::USERS_ACTIVATE);
            Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->middleware('permission:'.Permissions::USERS_ACTIVATE);
            Route::post('users/{user}/send-invite', [UserController::class, 'sendInvite'])->middleware('permission:'.Permissions::USERS_RESET_PASSWORD);
            Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])->middleware('permission:'.Permissions::USERS_RESET_PASSWORD);
        });
    });
});
