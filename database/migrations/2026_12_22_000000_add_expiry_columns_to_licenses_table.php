<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('licenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('licenses', 'expires_at')) {
                $table->dateTime('expires_at')->nullable()->after('support_until');
            }

            if (! Schema::hasColumn('licenses', 'grace_until')) {
                $table->dateTime('grace_until')->nullable()->after('expires_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('licenses', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['expires_at', 'grace_until'],
                static fn (string $column): bool => Schema::hasColumn('licenses', $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
