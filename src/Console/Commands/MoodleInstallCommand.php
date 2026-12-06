<?php

namespace KoderiaCreativeLab\MoodleBridge\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class MoodleInstallCommand extends Command
{
    protected $signature = 'moodle:install
                            {--user-models= : Comma-separated user model names (e.g. Student,Staff)}
                            {--course-model= : Course/offering model name for moodle_course_id (e.g. CoursePerProgrammePerAcademicSession)}
                            {--registration-model= : Course registration model name to attach SyncsMoodleEnrollment (e.g. CourseRegistration)}
                            {--migrate : Automatically run php artisan migrate after generating}';

    protected $description = 'Publish Moodle Bridge config, generate additive migrations for your chosen models, and run migrations.';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'moodle-config',
        ]);

        $userModelsInput = $this->option('user-models')
            ?: $this->ask('Which model(s) represent Moodle users (comma-separated)?', 'Student,Staff');

        $courseModelInput = $this->option('course-model')
            ?: $this->ask('Which model represents courses/offerings to store moodle_course_id (leave blank to skip)?', 'CoursePerProgrammePerAcademicSession');

        $registrationModelInput = $this->option('registration-model')
            ?: $this->ask('Which model represents student course registrations for Moodle enroll/unenroll (leave blank to skip)?', 'CourseRegistration');

        $userTables         = $this->resolveModelTables($userModelsInput);
        $courseTables       = $this->resolveModelTables($courseModelInput);
        $registrationTables = $this->resolveModelTables($registrationModelInput);

        if (empty($userTables) && empty($courseTables) && empty($registrationTables)) {
            $this->warn('No valid models/tables resolved. Only generating moodle_department_level_mappings migration.');
        }

        $migrationContent = $this->buildMigrationStub($userTables, $courseTables, $registrationTables);
        $fileName         = date('Y_m_d_His') . '_add_moodle_bridge_columns_and_mappings.php';
        $migrationPath    = database_path('migrations/' . $fileName);

        File::ensureDirectoryExists(dirname($migrationPath));
        File::put($migrationPath, $migrationContent);

        $this->info("Generated migration: database/migrations/{$fileName}");

        if (!empty($registrationModelInput)) {
            $this->attachSyncTraitToModel($registrationModelInput);
        }

        if ($this->option('migrate') || $this->confirm('Run the generated Moodle migration now?', true)) {
            $this->call('migrate', [
                '--path' => 'database/migrations/' . $fileName,
            ]);
        }

        return self::SUCCESS;
    }

    /**
     * Resolve comma-separated model names or FQCNs into their database table names.
     *
     * @return array<int, string>
     */
    public function resolveModelTables(?string $input): array
    {
        if (empty(trim((string) $input))) {
            return [];
        }

        $tables = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $input))) as $modelInput) {
            $fqcn = str_contains($modelInput, '\\')
                ? $modelInput
                : 'App\\Models\\' . ltrim($modelInput, '\\');

            if (class_exists($fqcn)) {
                $instance = new $fqcn();
                if (method_exists($instance, 'getTable')) {
                    $tables[] = $instance->getTable();
                    continue;
                }
            }

            $tables[] = Str::snake(Str::pluralStudly(class_basename($modelInput)));
        }

        return array_values(array_unique($tables));
    }

    /**
     * Generate an idempotent, additive Laravel migration for the resolved tables.
     *
     * @param  array<int, string>  $userTables
     * @param  array<int, string>  $courseTables
     * @param  array<int, string>  $registrationTables
     */
    public function buildMigrationStub(array $userTables, array $courseTables, array $registrationTables = []): string
    {
        $userTablesExport         = var_export(array_values($userTables), true);
        $courseTablesExport       = var_export(array_values($courseTables), true);
        $registrationTablesExport = var_export(array_values($registrationTables), true);

        return <<<PHP
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected array \$userTables = {$userTablesExport};

    protected array \$courseTables = {$courseTablesExport};

    protected array \$registrationTables = {$registrationTablesExport};

    public function up(): void
    {
        if (!Schema::hasTable('moodle_department_level_mappings')) {
            Schema::create('moodle_department_level_mappings', function (Blueprint \$table) {
                \$table->id();
                \$table->unsignedBigInteger('department_id')->default(0)->index();
                \$table->unsignedBigInteger('programme_id')->index();
                \$table->unsignedBigInteger('level_id')->index();
                \$table->string('session_slug')->index();
                \$table->unsignedBigInteger('moodle_category_id');
                \$table->string('moodle_path');
                \$table->timestamps();
            });
        }

        foreach (\$this->userTables as \$tableName) {
            if (!Schema::hasTable(\$tableName)) {
                continue;
            }

            Schema::table(\$tableName, function (Blueprint \$table) use (\$tableName) {
                if (!Schema::hasColumn(\$tableName, 'moodle_user_id')) {
                    \$table->unsignedBigInteger('moodle_user_id')->nullable()->index();
                }
                if (!Schema::hasColumn(\$tableName, 'moodle_user_key')) {
                    \$table->string('moodle_user_key')->nullable();
                }
                if (!Schema::hasColumn(\$tableName, 'moodle_key_expires_at')) {
                    \$table->timestamp('moodle_key_expires_at')->nullable();
                }
            });
        }

        foreach (\$this->courseTables as \$tableName) {
            if (!Schema::hasTable(\$tableName)) {
                continue;
            }

            Schema::table(\$tableName, function (Blueprint \$table) use (\$tableName) {
                if (!Schema::hasColumn(\$tableName, 'moodle_course_id')) {
                    \$table->unsignedBigInteger('moodle_course_id')->nullable()->index();
                }
            });
        }

        foreach (\$this->registrationTables as \$tableName) {
            if (!Schema::hasTable(\$tableName)) {
                continue;
            }

            Schema::table(\$tableName, function (Blueprint \$table) use (\$tableName) {
                if (!Schema::hasColumn(\$tableName, 'moodle_enrolled_at')) {
                    \$table->timestamp('moodle_enrolled_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (\$this->userTables as \$tableName) {
            if (!Schema::hasTable(\$tableName)) {
                continue;
            }

            Schema::table(\$tableName, function (Blueprint \$table) use (\$tableName) {
                foreach (['moodle_user_id', 'moodle_user_key', 'moodle_key_expires_at'] as \$col) {
                    if (Schema::hasColumn(\$tableName, \$col)) {
                        \$table->dropColumn(\$col);
                    }
                }
            });
        }

        foreach (\$this->courseTables as \$tableName) {
            if (!Schema::hasTable(\$tableName)) {
                continue;
            }

            Schema::table(\$tableName, function (Blueprint \$table) use (\$tableName) {
                if (Schema::hasColumn(\$tableName, 'moodle_course_id')) {
                    \$table->dropColumn('moodle_course_id');
                }
            });
        }

        foreach (\$this->registrationTables as \$tableName) {
            if (!Schema::hasTable(\$tableName)) {
                continue;
            }

            Schema::table(\$tableName, function (Blueprint \$table) use (\$tableName) {
                if (Schema::hasColumn(\$tableName, 'moodle_enrolled_at')) {
                    \$table->dropColumn('moodle_enrolled_at');
                }
            });
        }
    }
};
PHP;
    }

    /**
     * Attach SyncsMoodleEnrollment trait to the registration model file if found.
     */
    protected function attachSyncTraitToModel(string $modelInput): void
    {
        $modelName = class_basename(trim($modelInput));
        $modelPath = app_path("Models/{$modelName}.php");

        if (!File::exists($modelPath)) {
            return;
        }

        $content = File::get($modelPath);
        if (str_contains($content, 'SyncsMoodleEnrollment')) {
            return;
        }

        $traitImport = "use KoderiaCreativeLab\\MoodleBridge\\Traits\\SyncsMoodleEnrollment;";
        $content = preg_replace('/(namespace\s+[^;]+;)/', "$1\n\n{$traitImport}", $content, 1);
        $content = preg_replace('/(class\s+' . preg_quote($modelName, '/') . '[^{]*\{\s*)/', "$1\n    use SyncsMoodleEnrollment;\n", $content, 1);

        File::put($modelPath, $content);
        $this->info("Attached SyncsMoodleEnrollment trait to app/Models/{$modelName}.php");
    }
}
