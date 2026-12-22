<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('repairs')) {
            $this->assertExistingTableIsCompatible();

            return;
        }

        Schema::create('repairs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('repair_number', 30);
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->cascadeOnUpdate()->nullOnDelete();
            $table->foreignId('invoice_item_id')->nullable()->constrained('invoice_items')->cascadeOnUpdate()->nullOnDelete();
            $table->string('invoice_number', 50);
            $table->string('product_name', 255);
            $table->string('product_sku', 100)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnUpdate()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('warehouses')->cascadeOnUpdate()->nullOnDelete();
            $table->foreignId('status_id')->constrained('statuses')->cascadeOnUpdate()->restrictOnDelete();
            $table->text('repair_note')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'repair_number']);
            $table->index(['tenant_id', 'status_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('repairs') && DB::table('repairs')->exists()) {
            throw new RuntimeException('Cannot roll back repairs: the table contains repair records. Back up and resolve them before removing the table.');
        }

        Schema::dropIfExists('repairs');
    }

    private function assertExistingTableIsCompatible(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException("Cannot verify the existing repairs table on database driver {$driver}.");
        }

        $integer = $driver === 'sqlite' ? 'integer' : 'bigint';
        $timestamp = $driver === 'sqlite' ? 'datetime' : 'timestamp';
        // Type, nullability and minimum string length from the original schema.
        $expected = [
            'id' => [$integer, false, null],
            'tenant_id' => [$integer, false, null],
            'repair_number' => ['varchar', false, 30],
            'invoice_id' => [$integer, true, null],
            'invoice_item_id' => [$integer, true, null],
            'invoice_number' => ['varchar', false, 50],
            'product_name' => ['varchar', false, 255],
            'product_sku' => ['varchar', true, 100],
            'customer_id' => [$integer, true, null],
            'branch_id' => [$integer, true, null],
            'status_id' => [$integer, false, null],
            'repair_note' => ['text', true, null],
            'received_at' => [$timestamp, false, null],
            'completed_at' => [$timestamp, true, null],
            'created_by' => [$integer, true, null],
            'updated_by' => [$integer, true, null],
            'created_at' => [$timestamp, true, null],
            'updated_at' => [$timestamp, true, null],
        ];
        $columns = collect(Schema::getColumns('repairs'))->keyBy('name');
        $problems = [];
        foreach ($expected as $name => [$type, $nullable, $length]) {
            $column = $columns->get($name);
            if ($column === null) {
                $problems[] = "missing column {$name}";

                continue;
            }
            if ($column['type_name'] !== $type || (bool) $column['nullable'] !== $nullable
                || ($driver !== 'sqlite' && $type === 'bigint' && ! str_contains(strtolower($column['type']), 'unsigned'))
                || ($driver !== 'sqlite' && $length !== null
                    && (! preg_match('/^varchar\((\d+)\)$/i', $column['type'], $matches) || (int) $matches[1] < $length))
                || ($name === 'id' && ! $column['auto_increment'])) {
                $problems[] = "incompatible column {$name}";
            }
        }
        foreach ($columns as $name => $column) {
            if (! isset($expected[$name]) && ! $column['nullable'] && $column['default'] === null
                && ! $column['auto_increment'] && empty($column['generation'])) {
                $problems[] = "extra required column {$name}";
            }
        }

        $indexes = collect(Schema::getIndexes('repairs'));
        foreach ([
            [['id'], true, true],
            [['tenant_id'], false, false],
            [['tenant_id', 'repair_number'], true, false],
            [['tenant_id', 'status_id', 'created_at'], false, false],
        ] as [$indexColumns, $unique, $primary]) {
            if (! $indexes->contains(fn (array $index): bool => $index['columns'] === $indexColumns
                && (bool) $index['unique'] === $unique && (bool) $index['primary'] === $primary)) {
                $problems[] = 'missing index '.implode(', ', $indexColumns);
            }
        }

        $foreignKeys = collect(Schema::getForeignKeys('repairs'));
        foreach ([
            'invoice_id' => ['invoices', 'cascade', 'set null'],
            'invoice_item_id' => ['invoice_items', 'cascade', 'set null'],
            'customer_id' => ['customers', 'cascade', 'set null'],
            'branch_id' => ['warehouses', 'cascade', 'set null'],
            'status_id' => ['statuses', 'cascade', 'restrict'],
            'created_by' => ['users', null, 'set null'],
            'updated_by' => ['users', null, 'set null'],
        ] as $name => [$table, $onUpdate, $onDelete]) {
            if (! $foreignKeys->contains(fn (array $fk): bool => $fk['columns'] === [$name]
                && $fk['foreign_table'] === $table && $fk['foreign_columns'] === ['id']
                && ($onUpdate === null ? in_array(strtolower($fk['on_update']), ['restrict', 'no action'], true) : strtolower($fk['on_update']) === $onUpdate)
                && ($onDelete === 'restrict' ? in_array(strtolower($fk['on_delete']), ['restrict', 'no action'], true) : strtolower($fk['on_delete']) === $onDelete))) {
                $problems[] = "missing or incompatible foreign key {$name}";
            }
        }

        if ($problems !== []) {
            throw new RuntimeException('Existing repairs table is incomplete or incompatible: '.implode('; ', $problems).'. No repair data was changed.');
        }
    }
};
