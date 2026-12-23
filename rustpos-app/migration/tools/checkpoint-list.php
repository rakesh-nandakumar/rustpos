<?php

/**
 * Writes checkpoints/1-retire-and-decide.md from ledger.tsv: every row with
 * status retire? or decide, grouped by its reason, for the owner to approve.
 *
 *   php tools/checkpoint-list.php
 */
$dir = dirname(__DIR__);
$lines = file("$dir/ledger.tsv", FILE_IGNORE_NEW_LINES);
$header = explode("\t", array_shift($lines));
$approvedPort = 'Port: owner decision at Checkpoint 1';
$groups = ['retire' => [], 'retire?' => [], 'decide' => [], 'port (decided)' => []];
foreach ($lines as $line) {
    $r = array_combine($header, array_pad(explode("\t", $line), count($header), ''));
    $group = str_starts_with($r['note'], $approvedPort) ? 'port (decided)' : $r['status'];
    if (isset($groups[$group])) {
        $reason = preg_replace(['/\s*Evidence:.*$/s', '/^(Retired at|Port: owner decision at) Checkpoint 1[^.]*\.\s*/'], '', $r['note']) ?: '(no reason given)';
        $groups[$group][$r['kind'] === 'test-case' ? 'Tests' : 'Code and files'][$reason][] = $r;
    }
}
$groups = array_filter($groups);
$out = "# Checkpoint 1: retire list and port-or-retire decisions\n\n"
    ."Generated from `ledger.tsv` by `tools/checkpoint-list.php`. Do not edit by hand; change `ledger-overrides.tsv` and regenerate.\n\n"
    ."Owner decisions, 2026-12-23: the whole retire list approved; every one-off import tool ported (VISVAM import, review and refresh, `legacy:migrate`, the Ribundu seeder); the Master Control \"Seed Stock Units\" button ported.\n\n"
    ."- **retire**: approved; not ported to v2. The reason and the grep evidence are in each row's ledger note.\n"
    ."- **retire?** / **decide**: still waiting for the owner.\n"
    ."- **port (decided)**: one-off tools the owner chose to port (W10).\n";
foreach ($groups as $status => $byKind) {
    $total = array_sum(array_map(fn ($g) => array_sum(array_map('count', $g)), $byKind));
    $out .= "\n## `$status` ($total rows)\n";
    ksort($byKind);
    foreach ($byKind as $kind => $byReason) {
        $out .= "\n### $kind\n\n| Rows | Reason | Items |\n|---|---|---|\n";
        foreach ($byReason as $reason => $rows) {
            $items = array_unique(array_map(fn ($r) => '`'.($r['kind'] === 'route' ? explode(' | ', $r['item'])[0] : $r['path']).'`', $rows));
            $shown = array_slice($items, 0, 8);
            $more = count($items) > 8 ? ' and '.(count($items) - 8).' more' : '';
            $out .= sprintf("| %d | %s | %s%s |\n", count($rows), str_replace('|', '\|', $reason), str_replace('|', '\|', implode(', ', $shown)), $more);
        }
    }
}
file_put_contents("$dir/checkpoints/1-retire-and-decide.md", $out);
echo "written checkpoints/1-retire-and-decide.md\n";
