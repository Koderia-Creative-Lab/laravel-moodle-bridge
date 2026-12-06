<?php

namespace KoderiaCreativeLab\MoodleBridge;

use Illuminate\Support\ServiceProvider;
use KoderiaCreativeLab\MoodleBridge\Console\Commands\MoodleInstallCommand;
use KoderiaCreativeLab\MoodleBridge\Console\Commands\MoodleSetupCommand;
use KoderiaCreativeLab\MoodleBridge\Console\Commands\MoodleTestCommand;
use KoderiaCreativeLab\MoodleBridge\Services\MoodleService;

class MoodleBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/moodle.php', 'moodle');

        $this->app->singleton(MoodleService::class, function () {
            return new MoodleService();
        });

        $this->app->alias(MoodleService::class, 'moodle');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/moodle.php');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/moodle.php' => config_path('moodle.php'),
            ], 'moodle-config');

            $this->publishes([
                __DIR__ . '/../database/migrations/create_moodle_department_level_mappings_table.php.stub' =>
                    database_path('migrations/' . date('Y_m_d_His') . '_create_moodle_department_level_mappings_table.php'),
            ], 'moodle-migrations');

            $this->commands([
                MoodleInstallCommand::class,
                MoodleSetupCommand::class,
                MoodleTestCommand::class,
            ]);
        }
    }
}
