<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\CurrentContext;
use App\Services\MenuSync;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Console\Command;

/**
 * Bring the live sidebar menu up to date with MenuDefinition after a deploy:
 * new modules appear, renamed/moved ones are updated in place, removed ones
 * are pruned, and the permission catalogue + system roles are re-derived so
 * the new `module.action` permissions exist for the roles UI. Custom roles,
 * user role assignments and per-user overrides are left untouched.
 *
 * Idempotent — safe to run on every deploy. Also exposed to full admins as
 * GET /migrate/menu for hosts without shell access.
 */
class SyncMenu extends Command
{
    protected $signature = 'menu:sync';

    protected $description = 'Sync the sidebar menu from MenuDefinition (add new, update existing, prune stale) and re-derive permissions.';

    public function handle(): int
    {
        $stats = MenuSync::run();

        $this->info(sprintf(
            'Menu synced: %d created, %d updated, %d restored, %d removed.',
            $stats['created'],
            $stats['updated'],
            $stats['restored'],
            $stats['removed'],
        ));

        $this->call('db:seed', ['--class' => PermissionsAndRolesSeeder::class, '--force' => true]);

        // Every user, not only those with a primary role_id — role membership
        // also lives on the user_roles pivot.
        app(CurrentContext::class)->runWithoutTenant(
            fn () => User::query()->lazy()->each(fn (User $user) => $user->flushPermissionCache())
        );

        $this->info('Permissions re-derived from the menu and user permission caches flushed.');

        return self::SUCCESS;
    }
}
