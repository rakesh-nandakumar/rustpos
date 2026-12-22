<?php

namespace App\Services;

use App\Models\MenuItem;
use Database\Seeders\Menu\MenuDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Brings the `menu_items` table in line with MenuDefinition without wiping it.
 *
 * MenuSeeder deletes and re-creates every row, which is right for a fresh
 * install but would change ids on a live system. This reconciles in place:
 *
 *   - a node that is new is created;
 *   - a node that exists but differs (renamed, moved, new actions, new order)
 *     is updated;
 *   - a node that was removed earlier and is back in the definition is restored;
 *   - a row that is no longer in the definition is soft-deleted.
 *
 * Nodes are matched by module and route, or by name under the same parent for
 * a group, which has no key. Running it twice changes nothing.
 */
class MenuSync
{
    /**
     * @return array{created: int, updated: int, restored: int, removed: int}
     */
    public static function run(): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'restored' => 0, 'removed' => 0];

        DB::transaction(function () use (&$stats): void {
            $seen = [];

            self::syncNodes(MenuDefinition::tree(), null, $seen, $stats);

            MenuItem::query()
                ->whereNotIn('id', $seen)
                ->get()
                ->each(function (MenuItem $item) use (&$stats): void {
                    $item->delete();
                    $stats['removed']++;
                });
        });

        return $stats;
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, int>  $seen
     * @param  array{created: int, updated: int, restored: int, removed: int}  $stats
     */
    private static function syncNodes(array $nodes, ?int $parentId, array &$seen, array &$stats): void
    {
        foreach (array_values($nodes) as $order => $node) {
            $attributes = [
                'parent_id' => $parentId,
                'name' => $node['name'],
                'icon' => $node['icon'] ?? null,
                'route_name' => $node['route_name'] ?? null,
                'module_key' => $node['module_key'] ?? null,
                'actions' => $node['actions'] ?? [],
                'order' => $order,
                'is_active' => true,
            ];

            $item = self::find($node, $parentId, $seen);

            if ($item === null) {
                $item = MenuItem::create($attributes);
                $stats['created']++;
            } elseif ($item->trashed()) {
                $item->restore();
                $item->update($attributes);
                $stats['restored']++;
            } else {
                $item->fill($attributes);

                if ($item->isDirty()) {
                    $item->save();
                    $stats['updated']++;
                }
            }

            $seen[] = $item->id;

            if (! empty($node['children'])) {
                self::syncNodes($node['children'], $item->id, $seen, $stats);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<int, int>  $seen
     */
    private static function find(array $node, ?int $parentId, array $seen): ?MenuItem
    {
        $query = MenuItem::withTrashed()->whereNotIn('id', $seen);

        if (! empty($node['module_key'])) {
            $query->where('module_key', $node['module_key']);
            // Several links can share one permission module (Customer Report
            // and Customer Payments). Keep each route's own menu row.
            $query->orderByRaw('case when route_name = ? then 0 else 1 end', [$node['route_name'] ?? null]);
        } else {
            $query->whereNull('module_key')->where('name', $node['name'])->where('parent_id', $parentId);
        }

        // A live row wins over a removed one with the same identity.
        return $query->orderByRaw('deleted_at is null desc')->first();
    }
}
