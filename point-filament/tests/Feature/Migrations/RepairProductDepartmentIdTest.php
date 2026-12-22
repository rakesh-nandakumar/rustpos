<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('restores and backfills a missing products department id idempotently', function (): void {
    $defaultConnection = config('database.default');
    config([
        'database.default' => 'department_repair',
        'database.connections.department_repair' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
    ]);
    DB::purge('department_repair');

    try {
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('main_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->nullable();
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('main_category_id')->nullable();
        });
        DB::table('departments')->insert(['id' => 1]);
        DB::table('main_categories')->insert(['id' => 10, 'department_id' => 1]);
        DB::table('products')->insert(['id' => 100, 'main_category_id' => 10]);

        $migration = require database_path('migrations/2026_11_28_130000_repair_missing_product_department_id.php');
        $migration->up();
        $migration->up();

        expect(Schema::hasColumn('products', 'department_id'))->toBeTrue()
            ->and(DB::table('products')->where('id', 100)->value('department_id'))->toBe(1);
    } finally {
        DB::disconnect('department_repair');
        DB::purge('department_repair');
        config([
            'database.default' => $defaultConnection,
            'database.connections.department_repair' => null,
        ]);
    }
});
