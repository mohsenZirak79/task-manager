<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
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

    public function test_union_progress_excludes_requests_and_does_not_double_count(): void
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
        $this->getJson($url)->assertOk()->assertJsonPath('data.tasks_count', 3)->assertJsonPath('data.progress_percentage', 60)
            ->assertJsonCount(count(TaskStatus::cases()), 'data.task_statuses.items');
        $this->getJson('/api/v1/projects/timeline?tag_ids[]='.$a->id.'&per_page=1')->assertOk()->assertJsonPath('data.meta.total', 2)->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.estimated_start_date', '2026-12-30');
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
}
