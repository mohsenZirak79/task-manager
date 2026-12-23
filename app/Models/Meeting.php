<?php

namespace App\Models;

use App\Enums\MeetingStatus;
use App\Models\Concerns\HasRecordNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Meeting extends Model
{
    use HasRecordNumber;
    use SoftDeletes;

    protected $fillable = [
        'title', 'short_description', 'location', 'meeting_date', 'start_time', 'duration_minutes', 'status',
        'chairman_user_id', 'secretary_user_id', 'created_by',
        'submitted_at', 'completed_at', 'started_at',
    ];

    public function chairman(): BelongsTo
    {
        return $this->belongsTo(User::class, 'chairman_user_id');
    }

    public function secretary(): BelongsTo
    {
        return $this->belongsTo(User::class, 'secretary_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attendees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'meeting_attendees')->withTimestamps();
    }

    public function signatures(): HasMany
    {
        return $this->hasMany(MeetingSignature::class)->orderByDesc('signed_at')->orderByDesc('id');
    }

    public function agendaItems(): HasMany
    {
        return $this->hasMany(MeetingAgendaItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function resolutions(): HasMany
    {
        return $this->hasMany(MeetingResolution::class)->orderBy('sort_order')->orderBy('id');
    }

    public function isResolutionEditable(): bool
    {
        return $this->status === MeetingStatus::Scheduled && $this->started_at !== null;
    }

    public function isEditableBeforeStart(): bool
    {
        if ($this->started_at !== null) {
            return false;
        }
        // A draft has not been scheduled yet; its proposed time must not lock editing or submission.
        if ($this->status === MeetingStatus::Draft) {
            return true;
        }
        if (! in_array($this->status, [MeetingStatus::Draft, MeetingStatus::Scheduled], true)) {
            return false;
        }
        if ($this->meeting_date === null || $this->start_time === null) {
            return $this->status === MeetingStatus::Draft;
        }
        $start = Carbon::parse(
            $this->meeting_date->toDateString().' '.$this->start_time->format('H:i:s'),
            config('app.timezone'),
        );

        return now()->lt($start);
    }

    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'meeting_date' => 'date',
            'start_time' => 'datetime:H:i',
            'status' => MeetingStatus::class,
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'started_at' => 'datetime',
        ];
    }
}
