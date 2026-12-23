<?php

/**
 * Keyword rules that pick the model for one source file (see ../routing.md).
 * Used by ledger.php; run alone to tag a single file:
 *   php tag-risk.php <file> [kind]
 *
 * The rules are a proxy, measured and re-tuned in the Step 6 routing pilot.
 */

const RISK_MONEY = '/\b(price|prices|amount|total|subtotal|net_total|discount|vat|tax|cost|balance|payment|paid|payable|receivable|credit|debit|refund|cash|tender|margin|profit|commission|loyalty|points|voucher|outstanding)\b/i';
const RISK_STOCK = '/\b(qty|quantity|stock|batch|batches|lot|lots|serial|serials|grn|reorder|on_hand|withdrawal|damage|transfer|adjustment)\b/i';
const RISK_LOCK = '/lockForUpdate|sharedLock|DB::transaction|Cache::lock|->transaction\(/';
const RISK_RAW_SQL = '/DB::raw|selectRaw|whereRaw|orWhereRaw|havingRaw|orderByRaw|groupByRaw|fromRaw|DB::select\(|DB::statement|DB::unprepared|DB::insert\(|DB::update\(|DB::delete\(|DB::affectingStatement/';
const RISK_SECURITY = '/Crypt::|encrypt\(|decrypt\(|Hash::|Auth::(login|attempt|logout|guard|loginUsingId)|google2fa|Google2FA|[Pp]asskey|\botp\b|[Ii]mpersonat|runForTenant|runWithoutTenant|setTenant\(|PermissionCatalog|Gate::|->authorize\(|signedRoute|hash_hmac|random_bytes/';
// Scope bypasses map onto the Step 4 scoped-query layer by recipe; flagged for
// OPUS review rather than routing the whole file to OPUS.
const RISK_SCOPE = '/withoutGlobalScopes?\(|withoutTenancy|allBranches|TenantScope::|BranchScope::/';
const RISK_WRITE = '/->(update|create|save|increment|decrement|insert|upsert|delete|forceDelete|forceFill|updateOrCreate|firstOrCreate)\(|::create\(|::insert\(|DB::table\(/';
const RISK_MATH = '/\bround\(|\bbc(add|sub|mul|div|comp)\(|[-+*\/]=|\bfloor\(|\bceil\(|\babs\(/';

/** Kinds that only ever hold display or wiring code. */
const DISPLAY_KINDS = ['exporter', 'widget', 'config', 'resource-page', 'relation-manager', 'form-component'];

/**
 * @return array{model:string, flags:string}
 */
function tag_risk(string $code, int $lines, string $kind): array
{
    $count = fn (string $re): int => preg_match_all($re, $code);
    $money = $count(RISK_MONEY);
    $stock = $count(RISK_STOCK);
    $lock = $count(RISK_LOCK);
    $raw = $count(RISK_RAW_SQL);
    $security = $count(RISK_SECURITY);
    $scope = $count(RISK_SCOPE);
    $write = $count(RISK_WRITE) > 0;
    $math = $count(RISK_MATH) > 0;

    $flags = array_filter([
        $money ? "money={$money}" : null,
        $stock ? "stock={$stock}" : null,
        $lock ? "lock={$lock}" : null,
        $raw ? "raw={$raw}" : null,
        $security ? "sec={$security}" : null,
        $scope ? "scope={$scope}" : null,
        $write ? 'write' : null,
        $math ? 'math' : null,
    ]);

    $model = match (true) {
        $lines > 500 => 'OPUS',
        $lock > 0 => 'OPUS',
        $security > 0 && ! in_array($kind, DISPLAY_KINDS, true) => 'OPUS',
        $money + $stock >= 3 && ($write || $math) && ! in_array($kind, DISPLAY_KINDS, true) => 'OPUS',
        $raw > 0 => 'SONNET',
        $lines <= 30 && $money + $stock === 0 => 'HAIKU',
        default => 'SONNET',
    };

    return ['model' => $model, 'flags' => implode(',', $flags)];
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $file = $argv[1] ?? '';
    if (! is_file($file)) {
        fwrite(STDERR, "Usage: php tag-risk.php <file> [kind]\n");
        exit(64);
    }
    $code = (string) file_get_contents($file);
    $result = tag_risk($code, substr_count($code, "\n") + 1, $argv[2] ?? 'unknown');
    echo $result['model']."\t".$result['flags']."\n";
}
