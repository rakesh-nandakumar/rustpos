<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['environment', 'parent_tenant_id', 'last_synced_at', 'last_synced_by'],
                fn (string $column): bool => Schema::hasColumn('tenants', $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        if (Schema::hasColumn('tenant_database_backups', 'environment')) {
            Schema::table('tenant_database_backups', function (Blueprint $table): void {
                $table->dropColumn('environment');
            });
        }
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('environment', 10)->default('live')->after('status');
            $table->unsignedBigInteger('parent_tenant_id')->nullable()->after('environment')->index();
            $table->timestamp('last_synced_at')->nullable()->after('parent_tenant_id');
            $table->unsignedBigInteger('last_synced_by')->nullable()->after('last_synced_at');
        });

        if (! Schema::hasColumn('tenant_database_backups', 'environment')) {
            Schema::table('tenant_database_backups', function (Blueprint $table): void {
                $table->string('environment')->after('tenant_slug');
            });
        }
    }
};
