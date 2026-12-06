<?php

namespace KoderiaCreativeLab\MoodleBridge\Models;

use Illuminate\Database\Eloquent\Model;

class MoodleDepartmentLevelMapping extends Model
{
    protected $fillable = [
        'department_id',
        'programme_id',
        'level_id',
        'session_slug',
        'moodle_category_id',
        'moodle_path',
    ];
}
