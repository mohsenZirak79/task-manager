<?php

namespace App\Services;

use App\Enums\TaskStatus;

class TaskWorkflowStatistics
{
    public function build(array $statusCounts): array
    {
        $groups = [
            'creating' => ['در حال ایجاد', [TaskStatus::Draft, TaskStatus::PendingApproval, TaskStatus::RevisionRequested]],
            'ready_to_start' => ['آماده انجام', [TaskStatus::ReadyToStart]],
            'in_progress' => ['در حال انجام', [TaskStatus::InProgress]],
        ];
        $items = [];
        foreach ($groups as $key => [$label, $statuses]) {
            $count = array_sum(array_map(fn (TaskStatus $status) => (int) ($statusCounts[$status->value] ?? 0), $statuses));
            $items[] = ['key' => $key, 'label' => $label, 'count' => $count];
        }
        $total = array_sum(array_column($items, 'count'));

        return [
            'available' => true,
            'total' => $total,
            'items' => array_map(fn (array $item) => [
                ...$item,
                'percentage' => $total > 0 ? round($item['count'] * 100 / $total, 2, PHP_ROUND_HALF_UP) : 0.0,
            ], $items),
        ];
    }
}
