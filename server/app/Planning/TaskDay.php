<?php

namespace App\Planning;

use Illuminate\Database\Eloquent\Model;

final class TaskDay extends Model
{
    public $timestamps = false;
    public $incrementing = false;
    protected $fillable = ['task_id', 'date', 'planned_minutes'];
}
