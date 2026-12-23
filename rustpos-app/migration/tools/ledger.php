<?php

/**
 * Lists every item of point-filament the Rust port must account for (G1).
 *
 * Usage: php ledger.php <path-to-point-filament> [out.tsv]
 *   default out: ../ledger.tsv
 *
 * One row per: PHP file under app/, Blade view, asset, route, schedule entry,
 * test case, config file, migration, seeder/factory, doc and root script.
 * Columns: id, kind, wave, model, flags, lines, path, item, status, rust_target, note
 *
 * Re-running keeps status, rust_target and note for ids already in the file,
 * so the ledger can be regenerated as the port progresses. Rows that vanish
 * from the source are kept with status "gone-from-source" so nothing is lost
 * silently.
 */

require __DIR__.'/tag-risk.php';

$root = rtrim(str_replace('\\', '/', $argv[1] ?? ''), '/');
$out = $argv[2] ?? __DIR__.'/../ledger.tsv';
if ($root === '' || ! is_file($root.'/artisan')) {
    fwrite(STDERR, "Usage: php ledger.php <path-to-point-filament> [out.tsv]\n");
    exit(64);
}

const COLUMNS = ['id', 'kind', 'wave', 'model', 'flags', 'lines', 'path', 'item', 'status', 'rust_target', 'note'];
const PROGRESS_STATUSES = ['in-progress', 'done'];

/** Ordered: first match wins. F = foundation (Step 4). */
const WAVE_RULES = [
    'F' => '#/(Scopes|Auth|Middleware|Providers|Policies)/|CurrentContext|AppSettings|AuditLog|DocumentNumber|Perm\b|Permission(Catalog|Matrix)|Menu(Renderer|Sync|Seeder)?\b|/Storage/TenantStorage|helpers\.php|/Concerns/BelongsToTenant|/Concerns/BranchScoped|/Concerns/Auditable|LoginThrottle|LoginOtp|DeviceToken|DeviceSession|CheckActiveUser|Impersonat|livewire-\{hash\}/#i',
    'W9' => '#/Central/|Tenant(Resource|Provision|Database|DataBackup|Summary|Usage|People|Financials|Signals|Metric|Activity|StateReconcil)|DataPurge|DatabaseTransfer|TableTopology|/Platform/|StorageConfig|StorageSetting|CentralAdmin|InvoiceTemplate|BusinessPulse|MasterControl|MigrateTenantData|PruneTenantData|CleanupStorage|ResyncDocument|CheckStorage|RecalculateStorage#i',
    'W6' => '#/Pos|Pos[A-Z]|pos[/.-]|\bpos\b|Till|QueuedSale|TAInvoice|TAAuto|TaQuarantine|AutoMarkTa|HeldSale|TerminalChange|CancelledCart|BranchContext|ThermalReceipt|customer-display|ReadsSaleCatalogue|ResolutionOverrides#i',
    'W7' => '#Report|Analysis|Analytics|/Widgets/|widget|Dashboard|/Ai/|AiOrder|AiRecommend|Recommendation|Forecast|MissingCost|GrossProfit|NetProfit|StockReorder|ExpiringStock|LowStock|NonMoving|ZeroStock|ReturnBox|EmployeeKpi#i',
    'W3' => '#Grn|PurchaseOrder|Cheque|SupplierPayment|SupplierInvoice|ReturnGrn|PrefillsSupplier#i',
    'W5' => '#Invoice|SalesOrder|Quotation|Payment|ReturnDoc|ReturnService|/Returns/|ReturnResource|ReturnPrint|ReturnableSale|PosExchange|InteractsWithReturnFlow|Repair|CustomOrder|Expense|OtherIncome|Profit|CardMachine|CashMovement|Transaction|ReportsStockShortfall|ResolvesOrderProductLots#i',
    'W4' => '#Customer|Loyalty|Voucher|CreditNote|Deal|Discount|ApprovalPassword|CashierMaxDiscount#i',
    'W2' => '#Stock|Batch|BinCard|Serial|Damage|Withdrawal|Transfer|Adjustment|Inventory|NegativeStockLots|NewLotAdjustment|CostTracking|CostBreakdown|FlagExpired|ReconcileBatches#i',
    'W1' => '#Product|Categor|Department|UnitOfMeasure|UnitConversion|Branch|Supplier|Barcode|Bundle|Packaging|UnlistedItem|OpeningStock|LotPricing|PriceSettings|ProductTracking|/Lookups/|/Reference/|/Geo/#i',
    'W8' => '#User|Role|Employee|Permission|Preset|Settings|Profile|Pwa|Theme|Audit|Commission|UserLanding|GeneratePwaIcons#i',
    'W10' => '#Visvams|MigrateLegacy|StockSeeder|Maintenance|BuildRelease#i',
];

function wave_for(string $path): string
{
    foreach (WAVE_RULES as $wave => $re) {
        if (preg_match($re, $path)) {
            return $wave;
        }
    }

    return '?';
}

function kind_for_app_file(string $rel): string
{
    return match (true) {
        str_starts_with($rel, 'app/Models/Scopes/') => 'scope',
        str_starts_with($rel, 'app/Models/') => 'model',
        str_starts_with($rel, 'app/Services/') => 'service',
        str_starts_with($rel, 'app/Support/') => 'support',
        (bool) preg_match('#^app/Filament/.*/Pages/#', $rel) => 'resource-page',
        (bool) preg_match('#^app/Filament/.*/RelationManagers/#', $rel) => 'relation-manager',
        (bool) preg_match('#^app/Filament/.*Resource\.php$#', $rel) => 'resource',
        str_starts_with($rel, 'app/Filament/Pages/') => 'page',
        str_starts_with($rel, 'app/Filament/Exports/') => 'exporter',
        (bool) preg_match('#^app/Filament/.*/Widgets/|^app/Filament/Widgets/#', $rel) => 'widget',
        str_starts_with($rel, 'app/Filament/Forms/') => 'form-component',
        str_starts_with($rel, 'app/Filament/Actions/') => 'action',
        str_starts_with($rel, 'app/Filament/Auth/') => 'auth-page',
        str_starts_with($rel, 'app/Filament/') => 'filament-other',
        str_starts_with($rel, 'app/Http/Controllers/') => 'controller',
        str_starts_with($rel, 'app/Http/Middleware/') => 'middleware',
        str_starts_with($rel, 'app/Http/') => 'http-other',
        str_starts_with($rel, 'app/Console/Commands/') => 'command',
        substr_count($rel, '/') === 1 => 'helper',
        default => strtolower(preg_replace(['/ies$/', '/s$/'], ['y', ''], explode('/', $rel)[1])),
    };
}

function view_kind(string $rel): string
{
    return match (true) {
        (bool) preg_match('#/pos/|/pos\.blade|pos-#', $rel) => 'view-pos',
        (bool) preg_match('#print|pdf|receipt|label#i', $rel) => 'view-print',
        (bool) preg_match('#/mail/|/emails?/|/notifications?/#', $rel) => 'view-email',
        (bool) preg_match('#/livewire/#', $rel) => 'view-livewire',
        default => 'view-page',
    };
}

/** @return list<string> paths relative to $root */
function files_under(string $root, string $dir, string $pattern = '/./'): array
{
    $base = $root.'/'.$dir;
    if (! is_dir($base)) {
        return is_file($base) ? [$dir] : [];
    }
    $found = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $rel = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
        if (preg_match($pattern, $rel)) {
            $found[] = $rel;
        }
    }
    sort($found);

    return $found;
}

$rows = [];
$add = function (string $kind, string $path, string $item, string $model, string $flags, int $lines, string $status = 'todo', string $note = '') use (&$rows): void {
    $item = trim(preg_replace('/\s+/', ' ', $item));
    $id = substr(sha1("{$kind}|{$path}|{$item}"), 0, 12);
    $rows[$id] = [
        'id' => $id, 'kind' => $kind, 'wave' => wave_for($path.' '.$item), 'model' => $model,
        'flags' => $flags, 'lines' => (string) $lines, 'path' => $path, 'item' => $item,
        'status' => $status, 'rust_target' => '', 'note' => $note,
    ];
};
$read = fn (string $rel): string => (string) file_get_contents($root.'/'.$rel);
$lineCount = fn (string $code): int => $code === '' ? 0 : substr_count($code, "\n") + 1;

// 1. PHP code under app/
foreach (files_under($root, 'app', '/\.php$/') as $rel) {
    $code = $read($rel);
    $kind = kind_for_app_file($rel);
    $risk = tag_risk($code, $lineCount($code), $kind);
    $add($kind, $rel, '', $risk['model'], $risk['flags'], $lineCount($code));
}

// 2. Blade views
foreach (files_under($root, 'resources/views', '/\.blade\.php$/') as $rel) {
    $code = $read($rel);
    $lines = $lineCount($code);
    $kind = view_kind($rel);
    $model = match (true) {
        $kind === 'view-pos' => 'OPUS',
        $lines <= 30 => 'HAIKU',
        default => 'SONNET',
    };
    $flags = tag_risk($code, $lines, $kind)['flags'];
    $add($kind, $rel, '', $model, $flags, $lines, 'todo', 'converted by blade-to-jinja; model handles leftovers');
}

// 3. Assets: our own are copied by script; Filament/Livewire's published ones are replaced by the admin kit.
foreach (array_merge(files_under($root, 'resources/js'), files_under($root, 'resources/css')) as $rel) {
    $add('asset', $rel, '', 'COPY', '', $lineCount($read($rel)));
}
foreach (files_under($root, 'public', '#^public/(?!build/|index\.php$|\.htaccess$)#') as $rel) {
    $vendor = (bool) preg_match('#^public/(css|js|fonts)/(filament|livewire)#', $rel);
    $add($vendor ? 'asset-vendor' : 'asset', $rel, '', $vendor ? 'RETIRE?' : 'COPY', '', 0, 'todo',
        $vendor ? 'published by Filament/Livewire; the admin kit replaces it' : '');
}

// 4. Routes (booted through artisan.php so it works on any DB engine), listed
// as production serves them: debug mode and dev packages (Laravel Boost) add
// or rename routes, and real environment variables override .env.
putenv('APP_ENV=production');
putenv('APP_DEBUG=false');
$json = shell_exec(sprintf('php %s %s route:list --json 2>&1', escapeshellarg(__DIR__.'/artisan.php'), escapeshellarg($root)));
$routes = json_decode((string) $json, true);
if (! is_array($routes)) {
    fwrite(STDERR, "route:list failed:\n".substr((string) $json, 0, 2000)."\n");
    exit(1);
}
foreach ($routes as $r) {
    // Livewire's route prefix carries an install-specific hash; keep ids stable.
    $sig = sprintf('%s %s', $r['method'], preg_replace('#^livewire-[0-9a-f]+/#', 'livewire-{hash}/', $r['uri']));
    $action = (string) ($r['action'] ?? '');
    $vendor = (bool) preg_match('/^(Filament|Livewire|Laravel|Illuminate|Spatie)\\\\/', $action);
    $add('route', 'routes', $sig.' | '.($r['name'] ?? '').' | '.$action, '-', $vendor ? 'vendor' : '', 0, 'todo',
        str_contains($sig, 'livewire-{hash}/')
            ? 'Livewire framework route; replaced by the admin-kit runtime and the POS $wire shim (Step 4.2, 4.5)'
            : 'ported with its handler; checked by the route-parity test');
}

// 5. Schedule entries
$console = $read('routes/console.php');
preg_match_all('/Schedule::(command|job|call)\((.*?)\);/s', $console, $m, PREG_SET_ORDER);
foreach ($m as $entry) {
    $add('schedule', 'routes/console.php', 'Schedule::'.$entry[1].'('.$entry[2].')', 'HAIKU', '', 0, 'todo',
        'only PHP runs the scheduler while both apps are live (data-safety rule 6)');
}

// 6. Test cases (one row per case; the model follows its file)
foreach (files_under($root, 'tests', '/\.php$/') as $rel) {
    $code = $read($rel);
    $lines = $lineCount($code);
    preg_match_all('/^\s*(?:test|it)\(\s*([\'"])(.*?)\1/m', $code, $pest);
    preg_match_all('/function\s+(test\w+)\s*\(/', $code, $unit);
    $cases = array_merge($pest[2], $unit[1]);
    if ($cases === []) {
        $add('test-support', $rel, '', 'SONNET', '', $lines);
        continue;
    }
    // Translating a test copies its expected values; it doesn't compute them,
    // and parity + cargo-mutants catch hollow tests. OPUS only for tests of
    // locking/concurrency, whose harness is subtle.
    $risk = tag_risk($code, $lines, 'test');
    $livewire = (bool) preg_match('/Livewire::|livewire\(/', $code);
    $moneyOrStock = preg_match_all(RISK_MONEY, $code) + preg_match_all(RISK_STOCK, $code) > 0;
    $model = match (true) {
        (bool) preg_match('/lockForUpdate|Cache::lock|concurren|race|parallel|deadlock/i', $code) => 'OPUS',
        ! $livewire && $lines <= 60 && ! $moneyOrStock => 'HAIKU',
        default => 'SONNET',
    };
    $flags = trim($risk['flags'].($livewire ? ',livewire' : ''), ',');
    // tests/Feature/Migrations/* run PHP migration files (mostly the applied
    // tenant_data imports); migrations stay PHP-owned (data-safety rule 1).
    $migrationTest = str_starts_with($rel, 'tests/Feature/Migrations/');
    foreach ($cases as $case) {
        $migrationTest
            ? $add('test-case', $rel, $case, '-', $flags, $lines, 'reference', 'tests a PHP migration, which stays PHP-owned; any app behaviour it asserts belongs in its wave\'s flow list')
            : $add('test-case', $rel, $case, $model, $flags, $lines);
    }
}

// 7. Config, bootstrap, seeders, factories, root scripts
foreach (files_under($root, 'config', '/\.php$/') as $rel) {
    $add('config', $rel, '', 'HAIKU', '', $lineCount($read($rel)));
}
foreach (['bootstrap/app.php', 'bootstrap/providers.php'] as $rel) {
    if (is_file($root.'/'.$rel)) {
        $add('bootstrap', $rel, '', 'OPUS', '', $lineCount($read($rel)), 'todo', 'middleware, routing and panel wiring: foundation');
    }
}
foreach (array_merge(files_under($root, 'database/seeders', '/\.php$/'), files_under($root, 'database/factories', '/\.php$/')) as $rel) {
    $code = $read($rel);
    $add(str_contains($rel, 'factories') ? 'factory' : 'seeder', $rel, '', 'SONNET', tag_risk($code, $lineCount($code), 'seeder')['flags'], $lineCount($code));
}
foreach (glob($root.'/*.php') ?: [] as $abs) {
    $rel = basename($abs);
    if ($rel !== 'artisan') {
        $add('root-script', $rel, '', '?', '', $lineCount($read($rel)), 'todo', 'classify: port or retire');
    }
}

// 8. Reference only: schema history and feature docs
foreach (files_under($root, 'database/migrations', '/\.php$/') as $rel) {
    $add('migration', $rel, '', '-', '', $lineCount($read($rel)), 'reference', 'schema stays PHP-owned until Step 9 (PostgreSQL schema)');
}
foreach (files_under($root, 'docs', '/\.md$/') as $rel) {
    $add('doc', $rel, '', '-', '', $lineCount($read($rel)), 'reference', 'feature spec: input to the Step 3 flow lists');
}

// Reviewed decisions (wave, model, status, note per id) live in
// ledger-overrides.tsv so regenerating never loses them.
$overridesFile = dirname($out).'/ledger-overrides.tsv';
if (is_file($overridesFile)) {
    $lines = file($overridesFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $header = str_getcsv(array_shift($lines), "\t", '"', '');
    foreach ($lines as $line) {
        $o = array_combine($header, array_pad(str_getcsv($line, "\t", '"', ''), count($header), ''));
        if (! isset($rows[$o['id']])) {
            fwrite(STDERR, "override for unknown id {$o['id']} ignored\n");
            continue;
        }
        foreach (['wave', 'model', 'status', 'note'] as $col) {
            if (($o[$col] ?? '') !== '') {
                $rows[$o['id']][$col] = $o[$col];
            }
        }
    }
}

// Carry progress forward from the previous ledger; keep vanished rows visibly.
// Classification (wave, model, retire?/decide, notes) comes only from the
// generator and ledger-overrides.tsv, so a changed override always wins.
if (is_file($out)) {
    $lines = file($out, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $header = str_getcsv(array_shift($lines), "\t", '"', '');
    foreach ($lines as $line) {
        $old = array_combine($header, array_pad(str_getcsv($line, "\t", '"', ''), count($header), ''));
        if (isset($rows[$old['id']])) {
            if (in_array($old['status'], PROGRESS_STATUSES, true)) {
                $rows[$old['id']]['status'] = $old['status'];
            }
            if ($old['rust_target'] !== '') {
                $rows[$old['id']]['rust_target'] = $old['rust_target'];
            }
        } else {
            $old['status'] = 'gone-from-source';
            $rows[$old['id']] = $old;
        }
    }
}

uasort($rows, fn ($a, $b) => [$a['kind'], $a['path'], $a['item']] <=> [$b['kind'], $b['path'], $b['item']]);
$fh = fopen($out, 'w');
fwrite($fh, implode("\t", COLUMNS)."\n");
foreach ($rows as $row) {
    fwrite($fh, implode("\t", array_map(fn ($c) => str_replace(["\t", "\n", "\r"], ' ', (string) $row[$c]), COLUMNS))."\n");
}
fclose($fh);

// Summary
$tally = function (string $col) use ($rows): string {
    $counts = array_count_values(array_column($rows, $col));
    arsort($counts);

    return implode('  ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($counts), $counts));
};
echo 'rows: '.count($rows)."\n";
echo 'by kind:   '.$tally('kind')."\n";
echo 'by wave:   '.$tally('wave')."\n";
echo 'by model:  '.$tally('model')."\n";
echo 'by status: '.$tally('status')."\n";
$unclassified = array_filter($rows, fn ($r) => $r['status'] === 'todo' && ($r['wave'] === '?' || $r['model'] === '?'));
echo 'unclassified (wave or model "?", status todo): '.count($unclassified)."\n";
echo "written: {$out}\n";
