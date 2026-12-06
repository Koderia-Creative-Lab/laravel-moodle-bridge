<?php

namespace KoderiaCreativeLab\MoodleBridge\Traits;

use Illuminate\Support\Facades\Log;
use KoderiaCreativeLab\MoodleBridge\Services\MoodleService;

trait SyncsMoodleEnrollment
{
    public static function bootSyncsMoodleEnrollment(): void
    {
        static::created(function ($model) {
            $model->syncMoodleEnrollment(true);
        });

        static::deleted(function ($model) {
            $model->syncMoodleEnrollment(false);
        });
    }

    public function syncMoodleEnrollment(bool $enroll = true): void
    {
        if (!config('moodle.auto_sync_enrollment', true)) {
            return;
        }

        if (empty(config('moodle.url')) || empty(config('moodle.token'))) {
            return;
        }

        try {
            $moodleUserId   = $this->getMoodleUserId();
            $moodleCourseId = $this->getMoodleCourseId();

            if (!$moodleUserId || !$moodleCourseId) {
                return;
            }

            $roleId = (int) config('moodle.default_role_id', 5);
            $moodle = app(MoodleService::class);

            if ($enroll) {
                $moodle->enrollUser((int) $moodleUserId, (int) $moodleCourseId, $roleId);
            } else {
                $moodle->unenrollUser((int) $moodleUserId, (int) $moodleCourseId, $roleId);
            }
        } catch (\Throwable $e) {
            Log::warning('Moodle enrollment sync failed: ' . $e->getMessage(), [
                'model'  => static::class,
                'id'     => $this->getKey(),
                'enroll' => $enroll,
            ]);
        }
    }

    protected function getMoodleUserId(): ?int
    {
        $student = method_exists($this, 'student') ? $this->student()->first() : ($this->student ?? null);

        return $student?->moodle_user_id ? (int) $student->moodle_user_id : null;
    }

    protected function getMoodleCourseId(): ?int
    {
        if (method_exists($this, 'programmeCourse')) {
            $offering = $this->programmeCourse()->first();
            if ($offering?->moodle_course_id) {
                return (int) $offering->moodle_course_id;
            }
        }

        if (method_exists($this, 'course')) {
            $course = $this->course()->first();
            if ($course?->moodle_course_id) {
                return (int) $course->moodle_course_id;
            }
        }

        return null;
    }
}
