<?php

namespace KoderiaCreativeLab\MoodleBridge\Facades;

use Illuminate\Support\Facades\Facade;
use KoderiaCreativeLab\MoodleBridge\Services\MoodleService;

/**
 * @see \KoderiaCreativeLab\MoodleBridge\Services\MoodleService
 */
class Moodle extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MoodleService::class;
    }
}
