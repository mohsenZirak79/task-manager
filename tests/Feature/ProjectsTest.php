<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Models\Meeting;
use App\Models\Report;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectsTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_visibility_union_and_schedule_are_scoped(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Sanctum::actingAs($user);
        $a = Tag::create(['title' => 'Project A']);
        $b = Tag::create(['title' => 'Project B']);
        $report = Report::create(['title' => 'Report', 'short_description' => 'Summary', 'description' => 'Text', 'created_by' => $user->id, 'recipient_user_id' => $user->id, 'status' => 'sent']);
        $report->tags()->attach([$a->id, $b->id]);
        Report::create(['title' => 'Private', 'short_description' => 'Summary', 'description' => 'Text', 'created_by' => $other->id, 'recipient_user_id' => $other->id, 'status' => 'sent'])->tags()->attach($a);
        $this->task($user, ['due_date' => now('Asia/Tehran')->toDateString()])->tags()->attach($a);
        $url = '?tag_ids[]='.$a->id.'&tag_ids[]='.$b->id;
        $this->getJson('/api/v1/projects/reports'.$url)->assertOk()->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.id', $report->id)->assertJsonPath('data.items.0.allowed_actions.view', true);
        $this->getJson('/api/v1/projects/summary'.$url)->assertOk()->assertJsonPath('data.task_schedule.items.1.count', 1);
        $this->getJson('/api/v1/projects/timeline'.$url)->assertOk()->assertJsonPath('data.items.0.schedule_status', 'critical');
    }

    private function task(User $user, array $attributes = []): Task
    {
        return Task::create([...['title' => 'Task', 'created_by' => $user->id, 'requester_id' => $user->id, 'status' => 'in_progress', 'submission_type' => 'assignment', 'progress_percentage' => 20, 'due_date' => '2027-01-01', 'duration_minutes' => 481], ...$attributes]);
    }

    public function test_union_progress_includes_requests_and_does_not_double_count(): void
    {
        $user = User::factory()->admin()->create();
        Sanctum::actingAs($user);
        $a = Tag::create(['title' => 'A']);
        $b = Tag::create(['title' => 'B']);
        $this->task($user)->tags()->attach([$a->id, $b->id]);
        $this->task($user, ['status' => 'completed', 'progress_percentage' => 0])->tags()->attach($a);
        $this->task($user, ['submission_type' => 'request', 'progress_percentage' => 100])->tags()->attach($a);
        $this->task($user, ['status' => 'draft', 'progress_percentage' => 100])->tags()->attach($b);
        $url = '/api/v1/projects/summary?tag_ids[]='.$a->id.'&tag_ids[]='.$b->id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.tasks_count', 4)->assertJsonPath('data.progress_percentage', 73.33)
            ->assertJsonPath('data.task_workflow.total', 3)
            ->assertJsonPath('data.task_workflow.items.0.key', 'creating')
            ->assertJsonPath('data.task_workflow.items.0.count', 1)
            ->assertJsonPath('data.task_workflow.items.1.label', 'آماده انجام')
            ->assertJsonPath('data.task_workflow.items.2.count', 2)
            ->assertJsonCount(count(TaskStatus::cases()), 'data.task_statuses.items');
        $this->getJson('/api/v1/projects/timeline?tag_ids[]='.$a->id.'&per_page=1')->assertOk()->assertJsonPath('data.meta.total', 3)->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.estimated_start_date', '2026-12-30');
    }

    public function test_project_shows_a_visible_in_progress_request_with_no_assignments(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $tag = Tag::create(['title' => 'Project overview']);
        $request = $this->task($owner, ['submission_type' => 'request', 'due_date' => now('Asia/Tehran')->toDateString()]);
        $request->teamMembers()->attach($member);
        $request->tags()->attach($tag);
        $this->task($owner, ['submission_type' => 'request'])->tags()->attach($tag);
        Sanctum::actingAs($member);
        $query = '?tag_ids[]='.$tag->id;

        $this->getJson('/api/v1/projects/summary'.$query)->assertOk()
            ->assertJsonPath('data.tasks_count', 1)
            ->assertJsonPath('data.progress_percentage', 20)
            ->assertJsonPath('data.task_workflow.total', 1)
            ->assertJsonPath('data.task_workflow.items.2.key', 'in_progress')
            ->assertJsonPath('data.task_workflow.items.2.percentage', 100)
            ->assertJsonPath('data.task_schedule.items.1.count', 1);
        $this->getJson('/api/v1/projects/timeline'.$query)->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.id', $request->id)
            ->assertJsonPath('data.items.0.schedule_status', 'critical');
    }

    public function test_authentication_permissions_and_private_records(): void
    {
        $this->getJson('/api/v1/projects/tags')->assertUnauthorized();
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $tag = Tag::create(['title' => 'Hidden']);
        $this->task($owner)->tags()->attach($tag);
        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/projects/tags')->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/projects/summary?tag_ids[]='.$tag->id)->assertOk()->assertJsonPath('data.tasks_count', 0)->assertJsonPath('data.progress_percentage', 0);
        $this->getJson('/api/v1/projects/timeline?tag_ids[]='.$tag->id)->assertOk()->assertJsonPath('data.meta.total', 0);
        $this->getJson('/api/v1/projects/summary?tag_ids[]=2147483647')->assertNotFound();
        $this->getJson('/api/v1/projects/timeline?per_page=101')->assertUnprocessable();
        $outsider->accessRoles()->detach();
        $this->getJson('/api/v1/projects/tags')->assertForbidden();
    }

    public function test_empty_project_tags_remain_selectable_searchable_and_paginated(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $a = Tag::create(['title' => 'Empty A']);
        Tag::create(['title' => 'Empty B']);
        Tag::create(['title' => 'Other']);
        $this->getJson('/api/v1/projects/tags?search=Empty&per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.meta.total', 2)->assertJsonPath('data.meta.current_page', 2)->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/projects/tags?tag_ids[]='.$a->id)->assertOk()->assertJsonPath('data.items.0.id', $a->id);
        $this->getJson('/api/v1/projects/summary?tag_ids[]='.$a->id)->assertOk()
            ->assertJsonPath('data.tasks_count', 0)->assertJsonPath('data.progress_percentage', 0)->assertJsonPath('data.task_schedule.total', 0);
        $this->getJson('/api/v1/projects/reports?tag_ids[]='.$a->id)->assertOk()->assertJsonPath('data.meta.total', 0);
    }

    public function test_project_crud_uses_the_tag_catalog_and_preserves_existing_links(): void
    {
        $url = '/api/v1/projects/tags';
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $existing = Tag::create(['title' => 'Existing']);
        $this->postJson($url, ['title' => 'New'])->assertForbidden();
        $this->patchJson("$url/$existing->id", ['title' => 'Changed'])->assertForbidden();
        $this->deleteJson("$url/$existing->id")->assertForbidden();

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['title' => ' '])->assertUnprocessable()->assertJsonValidationErrors('title');
        $tagId = $this->postJson($url, ['title' => '  New Project  '])
            ->assertCreated()->assertJsonPath('data.tag.title', 'New Project')->json('data.tag.id');
        $this->postJson($url, ['title' => 'new project'])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->patchJson("$url/$tagId", ['title' => 'existing'])->assertUnprocessable()->assertJsonValidationErrors('title');
        foreach (['task-tags', 'report-tags'] as $catalog) {
            $this->getJson("/api/v1/$catalog?search=New")->assertOk()->assertJsonPath('data.items.0.id', $tagId);
        }

        $task = $this->task($user, ['submission_type' => 'request']);
        $task->tags()->attach($tagId);
        $report = Report::create(['title' => 'Report', 'short_description' => 'Summary', 'description' => 'Text', 'created_by' => $user->id, 'recipient_user_id' => $admin->id, 'status' => 'sent']);
        $report->tags()->attach($tagId);
        $this->patchJson("$url/$tagId", ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.tag.id', $tagId);
        $this->assertSame('Renamed', $task->tags()->firstOrFail()->title);
        $this->assertSame('Renamed', $report->tags()->firstOrFail()->title);
        $this->deleteJson("$url/$tagId")->assertConflict();
        $task->tags()->detach($tagId);
        $this->deleteJson("$url/$tagId")->assertConflict();
        $report->tags()->detach($tagId);
        $this->deleteJson("$url/$tagId")->assertOk();
        $this->getJson("$url?tag_ids[]=$tagId")->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_inactive_project_stays_in_history_and_cannot_receive_new_links(): void
    {
        $admin = User::factory()->admin()->create();
        $recipient = User::factory()->create();
        Sanctum::actingAs($admin);
        $tag = Tag::create(['title' => 'Project Alpha']);
        $url = '/api/v1/projects/tags/'.$tag->id;
        $task = ['title' => 'Draft task', 'submission_type' => 'assignment', 'tags' => [$tag->title]];
        $report = ['title' => 'Report', 'short_description' => 'Summary', 'description' => 'Text', 'recipient_user_id' => $recipient->id, 'tags' => [$tag->title]];
        $taskId = $this->postJson('/api/v1/tasks', $task)->assertCreated()->json('data.task.id');
        $reportId = $this->postJson('/api/v1/reports', $report)->assertCreated()->json('data.report.id');
        $this->getJson('/api/v1/projects/tags?tag_ids[]='.$tag->id)->assertOk()->assertJsonPath('data.items.0.in_use', true);

        $this->patchJson($url, ['is_active' => false])->assertOk()->assertJsonPath('data.tag.is_active', false);
        $this->deleteJson($url)->assertConflict();
        foreach (['task-tags', 'report-tags'] as $catalog) {
            $this->getJson("/api/v1/$catalog?search=Project")->assertOk()->assertJsonCount(0, 'data.items');
        }
        $this->postJson('/api/v1/tasks', [...$task, 'tags' => [' project alpha ']])
            ->assertUnprocessable()->assertJsonValidationErrors('tags');
        $this->postJson('/api/v1/tasks', [...$task, 'submission_type' => 'request', 'assignee_ids' => [$recipient->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('tags');
        $this->postJson('/api/v1/reports', $report)->assertUnprocessable()->assertJsonValidationErrors('tags');
        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseCount('reports', 1);
        $this->patchJson("/api/v1/tasks/$taskId", ['title' => 'Edited', 'tags' => [$tag->title]])
            ->assertOk()->assertJsonPath('data.task.tags.0.id', $tag->id);
        $this->patchJson("/api/v1/reports/$reportId", ['title' => 'Edited', 'tags' => [$tag->title]])
            ->assertOk()->assertJsonPath('data.report.tags.0.id', $tag->id);
        $this->getJson('/api/v1/projects/reports?tag_ids[]='.$tag->id)->assertOk()->assertJsonPath('data.meta.total', 1);

        $this->patchJson($url, ['is_active' => true])->assertOk()->assertJsonPath('data.tag.is_active', true);
        $this->postJson('/api/v1/tasks', $task)->assertCreated()->assertJsonPath('data.task.tags.0.id', $tag->id);
    }

    public function test_tag_in_a_pending_resolution_is_used_before_a_task_exists(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $tag = Tag::create(['title' => 'Project Alpha']);
        $meeting = Meeting::create(['title' => 'Meeting', 'status' => 'scheduled', 'created_by' => $admin->id]);
        $meeting->resolutions()->create([
            'title' => 'Resolution', 'created_by' => $admin->id,
            'execution_plan' => ['kind' => 'task', 'payload' => ['tags' => ['project ALPHA']]],
        ]);
        $url = '/api/v1/projects/tags/'.$tag->id;
        $this->getJson('/api/v1/projects/tags?tag_ids[]='.$tag->id)->assertOk()
            ->assertJsonPath('data.items.0.in_use', true)
            ->assertJsonPath('data.items.0.has_pending_execution', true);
        $this->deleteJson($url)->assertConflict();
        $this->patchJson($url, ['title' => 'Other'])->assertConflict();
        $this->patchJson($url, ['is_active' => false])->assertOk()->assertJsonPath('data.tag.is_active', false);
    }
}
