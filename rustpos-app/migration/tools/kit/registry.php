<?php

/**
 * Creates, updates, deletes and restores rows through Eloquent, and records what the database held
 * after each step, for `crates/registry/tests/writes.rs`. Everything is rolled back.
 *
 *   php registry.php <point-filament> <fixture.json>
 */

use Illuminate\Support\Facades\DB;

[$self, $root, $target] = array_pad($argv, 3, '');
require __DIR__.'/boot.php';
boot_kit($root);

$cases = [
    ['App\Models\Department', ['name' => ' Bakery ', 'sort_code' => 12, 'is_active' => '1', 'nonsense' => 1], ['name' => 'Bakery', 'is_active' => 0]],
    ['App\Models\Department', ['name' => 'Cold', 'is_active' => false], ['description' => null]],
    ['App\Models\Catalog\MainCategory', ['department_id' => '1', 'name' => 'Tea', 'is_active' => true], ['department_id' => null, 'sort_code' => 'A1']],
    ['App\Models\Customers\Customer', ['uuid' => '01JZZZZZZZZZZZZZZZZZZZZZZ1', 'business_name' => 'Ā & "B"', 'phone' => '0770000001', 'email' => 'Shop@Example.com', 'credit_limit' => 1234.565, 'allow_credit' => true], ['credit_limit' => '99.995', 'is_active' => '0']],
    ['App\Models\Customers\Customer', ['uuid' => '01JZZZZZZZZZZZZZZZZZZZZZZ2', 'business_name' => 'C', 'phone' => '0770000002', 'credit_limit' => '1e3'], ['credit_limit' => 0.005]],
    ['App\Models\Purchasing\Supplier', ['uuid' => '01JZZZZZZZZZZZZZZZZZZZZZZ3', 'code' => 'LEAF1', 'name' => 'Leaf Ltd', 'status_id' => '1', 'lead_time_days' => '3.5', 'credit_limit' => 10.005, 'blacklisted_at' => '2026-06-01 08:30:59', 'notes' => "a\nb"], ['lead_time_days' => null, 'is_blacklisted' => 1, 'blacklisted_at' => null, 'opening_balance' => '-7']],
    ['App\Models\Lookups\UnitOfMeasure', ['code' => 'crt', 'name' => 'Crate'], ['name' => 'Crates']],
    ['App\Models\Department', ['name' => null], []],
    ['App\Models\Finance\Expense', ['branch_id' => 1, 'category_id' => 1, 'amount' => 'ten', 'expense_date' => '2026-06-01'], []],
];

$out = [];
as_admin(function () use ($cases, &$out): void {
    foreach ($cases as [$class, $create, $update]) {
        DB::beginTransaction();
        $steps = [];
        try {
            $record = $class::create($create);
            $row = fn () => ($row = DB::table($record->getTable())->where('id', $record->getKey())->first()) === null ? null : array_diff_key((array) $row, ['id' => 1, 'uuid' => 1]);
            $steps['created'] = $row();
            $record = $record->fresh();
            $record->update($update);
            $steps['updated'] = $row();
            $record->delete();
            $steps['deleted'] = $row();
            if (method_exists($record, 'restore')) {
                $record->restore();
                $steps['restored'] = $row();
            }
            $record->forceDelete();
            $steps['removed'] = $row();
        } catch (Throwable $error) {
            $steps['error'] = $error->getMessage();
        }
        DB::rollBack();
        $out[] = ['class' => $class, 'create' => $create, 'update' => $update, 'steps' => $steps];
    }
});

write_fixture($target, $out);
foreach ($out as $case) {
    echo $case['class'], ' ', implode(',', array_keys($case['steps'])), ' ', $case['steps']['error'] ?? '', "\n";
}
