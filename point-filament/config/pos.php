<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Automatic fixing of till sales the server could not post
    |--------------------------------------------------------------------------
    |
    | A till sale the server refuses only because its books were out of step
    | with what happened at the till (no stock or lot at the branch, a price
    | that moved since the till loaded) is posted by the server itself, with no
    | manager asked: when it is refused, when the Close Till dialog opens, and
    | when the till closes. See App\Services\Pos\QueuedSaleAutoResolver.
    |
    | Anything that is a decision (a discount beyond the cashier's limit, a
    | voucher or credit that no longer holds, a customer over their credit
    | limit, a shift already closed) still waits in Sale Sync Issues.
    |
    | Set POS_AUTO_RESOLVE_SYNC_ISSUES=false to send every refused sale to the
    | managers again, as before. Sales already posted automatically stay posted.
    |
    */

    'auto_resolve_sync_issues' => (bool) env('POS_AUTO_RESOLVE_SYNC_ISSUES', true),

];
