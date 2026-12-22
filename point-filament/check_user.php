<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$user = User::find(156);
if (!$user) {
    echo "User not found\n";
    exit(1);
}

echo "User ID: {$user->id}\n";
echo "Email: {$user->email}\n";
echo "is_full_admin: " . ($user->is_full_admin ? 'YES' : 'NO') . "\n";
echo "is_active: " . ($user->isActive() ? 'YES' : 'NO') . "\n";
echo "Tenant ID: {$user->tenant_id}\n";

// Check role permissions
$rolePermissions = DB::table('role_permissions as rp')
    ->join('user_roles as ur', 'ur.role_id', '=', 'rp.role_id')
    ->join('roles as r', 'r.id', '=', 'rp.role_id')
    ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
    ->where('ur.user_id', 156)
    ->where('r.is_active', true)
    ->whereNull('r.deleted_at')
    ->pluck('p.name')
    ->unique()
    ->values()
    ->all();

echo "\nPermissions from roles (" . count($rolePermissions) . "):\n";
foreach ($rolePermissions as $perm) {
    echo "  - $perm\n";
}

// Check isms_invoices.access
$hasAccess = in_array('isms_invoices.access', $rolePermissions);
echo "\nHas isms_invoices.access: " . ($hasAccess ? 'YES' : 'NO') . "\n";
