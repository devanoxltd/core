<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = Schema::getColumnListing('licenses');
        $driver = Schema::getConnection()->getDriverName();

        Schema::table('licenses', static function (Blueprint $table) use ($columns, $driver): void {
            foreach (['expires_at', 'grace_until'] as $column) {
                if (! in_array($column, $columns, true)) {
                    $table->dateTime($column)->nullable();
                }
            }

            if (! in_array('license_uuid', $columns, true)) {
                $table->uuid('license_uuid')->nullable();
            }

            if (! in_array('activation_id', $columns, true)) {
                $table->unsignedBigInteger('activation_id')->nullable();
            }

            if (! in_array('revision', $columns, true)) {
                $table->unsignedBigInteger('revision')->default(0);
            }

            if (! in_array('refresh_failures', $columns, true)) {
                $table->unsignedTinyInteger('refresh_failures')->default(0);
            }

            if (! in_array('refresh_after', $columns, true)) {
                $table->timestamp('refresh_after')->nullable();
            }

            if (! in_array('license_scope', $columns, true)) {
                $condition = $driver === 'pgsql' ? 'is_module' : 'is_module = 1';
                $scope = "CASE WHEN {$condition} THEN lower(coalesce(module_name, '')) ELSE '' END";
                $column = $table->string('license_scope');

                if ($driver === 'sqlite') {
                    $column->virtualAs($scope);
                } else {
                    $column->storedAs($scope);
                }
            }
        });

        if (! Schema::hasIndex('licenses', ['license_scope'], 'unique')) {
            Schema::table('licenses', static function (Blueprint $table): void {
                $table->unique('license_scope');
            });
        }
    }

    public function down(): void
    {
        // Fresh installations already own these columns. Retain certificate state on rollback.
    }
};
