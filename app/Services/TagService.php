<?php

namespace App\Services;

use App\Models\MeetingResolution;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Validation\ValidationException;

class TagService
{
    // Called within the transaction that writes the record and its tag links.
    public function sync(BelongsToMany $relation, array $titles): void
    {
        $currentIds = $relation->pluck('tags.id')->map(fn ($id) => (int) $id)->all();
        $ids = [];
        foreach ($this->titles($titles) as $title) {
            $tag = $this->findLocked($title);
            if (! $tag) {
                $created = Tag::query()->firstOrCreate(['title' => $title]);
                $tag = Tag::query()->lockForUpdate()->findOrFail($created->id);
            }
            if (! $tag->is_active && ! in_array($tag->id, $currentIds, true)) {
                $this->inactive($tag);
            }
            $ids[] = $tag->id;
        }
        $relation->sync($ids);
    }

    public function validateNewLinks(array $titles): void
    {
        foreach ($this->titles($titles) as $title) {
            $tag = $this->findLocked($title);
            if ($tag && ! $tag->is_active) {
                $this->inactive($tag);
            }
        }
    }

    /** Existing execution forms store tag titles in the signed payload. */
    public function pendingTitles(array $titles): array
    {
        $remaining = array_fill_keys(array_map('mb_strtolower', $titles), true);
        if ($remaining === []) {
            return [];
        }
        $matched = [];
        foreach (MeetingResolution::query()->whereNull('materialized_at')
            ->whereJsonLength('execution_plan->payload->tags', '>', 0)
            ->select('execution_plan')->cursor() as $resolution) {
            foreach ($this->titles($resolution->execution_plan['payload']['tags']) as $title) {
                $key = mb_strtolower($title);
                if (isset($remaining[$key])) {
                    $matched[$key] = true;
                    unset($remaining[$key]);
                }
            }
            if ($remaining === []) {
                break;
            }
        }

        return $matched;
    }

    private function titles(array $titles): array
    {
        $key = fn (string $title) => mb_strtolower($title);

        return collect($titles)->map(fn (string $title) => trim($title))->filter(fn (string $title) => $title !== '')
            ->unique($key)->sortBy($key)->values()->all();
    }

    private function findLocked(string $title): ?Tag
    {
        $candidate = Tag::query()->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])->first();
        if (! $candidate) {
            return null;
        }
        $tag = Tag::query()->lockForUpdate()->find($candidate->id);
        if (! $tag || $tag->title !== $candidate->title) {
            throw ValidationException::withMessages(['tags' => 'تگی که انتخاب کردید تغییر کرده است. فهرست تگ‌ها را دوباره باز کنید.']);
        }

        return $tag;
    }

    private function inactive(Tag $tag): never
    {
        throw ValidationException::withMessages(['tags' => 'تگ «'.$tag->title.'» غیرفعال است و به موارد جدید اضافه نمی‌شود.']);
    }
}
