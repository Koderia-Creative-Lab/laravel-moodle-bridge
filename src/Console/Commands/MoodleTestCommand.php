<?php

namespace KoderiaCreativeLab\MoodleBridge\Console\Commands;

use Illuminate\Console\Command;
use KoderiaCreativeLab\MoodleBridge\Services\MoodleService;

class MoodleTestCommand extends Command
{
    protected $signature = 'moodle:test';

    protected $description = 'Verify Moodle REST API connectivity using configured LMS_URL and LMS_TOKEN.';

    public function handle(MoodleService $moodle): int
    {
        $info = $moodle->getSiteInfo();

        if (!$info || empty($info['sitename'])) {
            $this->error('Failed to connect to Moodle. Check LMS_URL and LMS_TOKEN.');
            return self::FAILURE;
        }

        $this->info("Connected to Moodle: {$info['sitename']} ({$info['release']})");
        $this->line('Username: ' . ($info['username'] ?? 'N/A'));
        $this->line('Functions enabled: ' . count($info['functions'] ?? []));

        return self::SUCCESS;
    }
}
