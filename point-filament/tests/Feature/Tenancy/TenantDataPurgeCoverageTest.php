<?php

use App\Services\DocumentNumberService;
use App\Services\Tenancy\DataPurge\PurgeGraph;
use Illuminate\Support\Facades\Schema;

/*
| These tests guard config/tenancy-purge.php against the schema drifting away
| from it: a new tenant table, FK or column that the catalog does not know
| about fails here instead of silently escaping (or breaking) a purge.
*/

it('never lets a purge reach a table it must not touch', function (): void {
    expect(app(PurgeGraph::class)->violations())->toBe([]);
});

it('gives every purgeable tenant table a way to be purged', function (): void {
    $graph = app(PurgeGraph::class);

    $reachable = [];
    $queue = [];

    foreach (config('tenancy-purge.categories') as $category) {
        foreach ($category['roots'] as $table) {
            $reachable[$table] = true;
            $queue[] = $table;
        }
    }

    while ($queue !== []) {
        $table = array_shift($queue);
        $next = [];

        foreach ($graph->childrenOf($table) as $edge) {
            if ($edge['policy'] === PurgeGraph::CASCADE) {
                $next[] = $edge['child'];
            }
        }

        foreach ($graph->looseEdgesFrom($table) as $loose) {
            if ($loose['policy'] === PurgeGraph::CASCADE) {
                $next[] = $loose['child'];
            }
        }

        foreach ($graph->ownersOf($table) as $owner) {
            $next[] = $owner['parent'];
        }

        foreach ($next as $candidate) {
            if (! isset($reachable[$candidate])) {
                $reachable[$candidate] = true;
                $queue[] = $candidate;
            }
        }
    }

    // A tenant table that is neither reachable from a category nor protected
    // can never be purged — classify it in config/tenancy-purge.php.
    expect(array_values(array_diff($graph->scopeTables(), array_keys($reachable))))->toBe([]);
});

it('only ever protects tables that exist', function (): void {
    $existing = array_column(Schema::getTables(), 'name');

    foreach (config('tenancy-purge.protected') as $table) {
        expect($existing)->toContain($table);
    }
});

it('gives every purgeable table a primary id the engine can address', function (): void {
    $graph = app(PurgeGraph::class);

    foreach ($graph->scopeTables() as $table) {
        expect(array_keys($graph->columns($table)))->toContain('id');
    }
});

it('anchors every table without a tenant_id to a tenant table', function (): void {
    $graph = app(PurgeGraph::class);

    foreach (config('tenancy-purge.anchored') as $table => $column) {
        expect($graph->isScope($table))->toBeTrue("{$table} is not a purgeable table");

        $fk = collect($graph->foreignKeys($table))->firstWhere('column', $column);

        expect($fk)->not->toBeNull("{$table}.{$column} is not an FK")
            ->and($graph->hasTenantColumn($fk['parent']))->toBeTrue()
            ->and($fk['nullable'])->toBeFalse("{$table}.{$column} must be required to decide a row's tenant");
    }
});

it('only uses existing tenant tables as category roots, and never protected ones', function (): void {
    $graph = app(PurgeGraph::class);

    foreach (config('tenancy-purge.categories') as $key => $category) {
        expect(array_keys(config('tenancy-purge.modules')))->toContain($category['module']);
        expect($category['roots'] !== [] || ($category['reconcile'] ?? []) !== [])->toBeTrue("{$key} neither deletes nor repairs anything");

        foreach ($category['roots'] as $table) {
            expect($graph->isScope($table))->toBeTrue("{$key} root {$table} must be a purgeable tenant table")
                ->and($graph->hasTenantColumn($table))->toBeTrue("{$key} root {$table} must carry a tenant_id");
        }
    }
});

it('points every category filter at a column that exists on each of its roots', function (): void {
    $graph = app(PurgeGraph::class);

    foreach (config('tenancy-purge.categories') as $key => $category) {
        // A repair-only category filters the tables it repairs.
        $tables = $category['roots'] !== [] ? $category['roots'] : ['stock_batches', 'branch_stock'];

        foreach ($category['filters'] as $spec) {
            expect($spec['type'])->toBeIn(['date', 'branch', 'status']);

            if ($spec['type'] === 'status') {
                expect($spec['context'] ?? null)->not->toBeNull("{$key}.{$spec['key']} needs a status context");
            }

            $mapped = is_array($spec['column']) && ! array_is_list($spec['column']);

            foreach ($tables as $table) {
                $column = $mapped ? ($spec['column'][$table] ?? null) : $spec['column'];

                expect($column)->not->toBeNull("{$key}.{$spec['key']} has no column for {$table}");

                foreach ($column === false ? [] : (array) $column as $name) {
                    expect(array_keys($graph->columns($table)))->toContain($name);
                }
            }
        }
    }
});

it('refers only to real links in its edge overrides, owner rules and implicit keys', function (): void {
    $graph = app(PurgeGraph::class);

    foreach (array_keys(config('tenancy-purge.edge_overrides')) as $key) {
        [$child, $column] = explode('.', $key);

        expect($graph->policyFor($child, $column))->not->toBeNull("edge override {$key} is not an FK between purgeable tables");
    }

    foreach (config('tenancy-purge.owners') as $owner) {
        expect($graph->ownersOf($owner['child']))->not->toBe([], "owner rule {$owner['child']}.{$owner['column']} matches no FK");
    }

    foreach (config('tenancy-purge.implicit_foreign_keys') as $key => $parent) {
        [$child, $column] = explode('.', $key);

        expect(array_keys($graph->columns($child)))->toContain($column)
            ->and($graph->isScope($parent))->toBeTrue("implicit key {$key} points at {$parent}, which is not purgeable");
    }
});

it('refers only to real columns in its polymorphic and document-number rules', function (): void {
    $graph = app(PurgeGraph::class);

    foreach (config('tenancy-purge.loose_edges') as $loose) {
        $columns = array_keys($graph->columns($loose['child']));

        expect($columns)->toContain($loose['type_column'])->toContain($loose['id_column']);

        foreach ($loose['targets'] as $table) {
            expect($graph->isScope($table))->toBeTrue();
        }
    }

    foreach (config('tenancy-purge.document_numbers') as $series) {
        expect(array_keys($graph->columns($series['table'])))->toContain($series['column'])
            ->and(array_keys(DocumentNumberService::PRESETS))->toContain($series['kind']);
    }
});

it('can always delete children before the parents that own them', function (): void {
    $graph = app(PurgeGraph::class);
    $position = array_flip($graph->deletionOrder());

    foreach ($graph->edges() as $edge) {
        if ($edge['policy'] === PurgeGraph::CASCADE && $edge['child'] !== $edge['parent']) {
            expect($position[$edge['child']])->toBeLessThan($position[$edge['parent']], "{$edge['child']} must be deleted before {$edge['parent']}");
        }
    }
});

it('can always insert the parents an ownership or required link needs first', function (): void {
    $graph = app(PurgeGraph::class);
    $position = array_flip($graph->insertOrder());

    foreach ($graph->edges() as $edge) {
        if (($edge['policy'] === PurgeGraph::CASCADE || ! $edge['nullable']) && $edge['child'] !== $edge['parent']) {
            expect($position[$edge['parent']])->toBeLessThan($position[$edge['child']], "{$edge['parent']} must be restored before {$edge['child']}");
        }
    }
});
