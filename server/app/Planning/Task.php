<?php

namespace App\Planning;

use App\Access\Actor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class Task extends Model
{
    use HasUuids;

    public $timestamps = false;
    protected $fillable = ['title', 'description', 'assignee_id', 'estimate_minutes', 'due_date', 'priority_code', 'status_code'];
    protected $attributes = ['status_code' => 'planned', 'priority_code' => 'medium'];

    public function days()
    {
        return $this->hasMany(TaskDay::class)->orderBy('date');
    }

    public function scopeVisible(Builder $query, Actor $actor): Builder
    {
        return $query->where('team_id', $actor->team)->when(!$actor->manager(), fn ($q) => $q->where('assignee_id', $actor->id));
    }

    public function scopeWithFact(Builder $query): Builder
    {
        return $query->select('tasks.*')->selectSub(function ($sum) {
            $sum->from('time_entries')->selectRaw('coalesce(sum(duration_seconds), 0)')->whereColumn('task_id', 'tasks.id');
        }, 'actual_seconds');
    }

    public function payload(): array
    {
        $values = $this->attributesToArray();
        $actual = (int) ($values['actual_seconds'] ?? 0);
        $deltaSeconds = $actual - $this->estimate_minutes * 60;

        return [
            ...$values,
            'days' => $this->days->map(fn (TaskDay $day) => $day->only(['date', 'planned_minutes'])),
            'actual_seconds' => $actual,
            'actual_hours' => round($actual / 3600, 2),
            'deviation_hours' => round($deltaSeconds / 3600, 2),
            'deviation_percent' => round($deltaSeconds / ($this->estimate_minutes * 60) * 100, 2),
        ];
    }
}
