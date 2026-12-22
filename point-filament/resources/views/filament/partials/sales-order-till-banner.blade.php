{{--
    The till this device is connected to, shown at the top of every sales
    order page. Payments on an order — any tender — need the till connected
    on this device to have its shift open, and cash goes into that drawer
    (SalesOrderService::createPayment()); the desk should see which drawer
    that is, or that there is none, before it keys a payment rather than in
    a refusal afterwards. $status is PosSessionService::deviceTillStatus().
--}}
@php
    $ready = (bool) $status['ready'];
@endphp

<div
    @class([
        'fi-so-till-banner mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl px-4 py-2.5 text-sm ring-1',
        'bg-success-50 text-success-800 ring-success-600/20 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-400/30' => $ready,
        'bg-warning-50 text-warning-800 ring-warning-600/20 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-400/30' => ! $ready,
    ])
>
    <x-filament::icon
        :icon="$ready ? 'heroicon-m-banknotes' : 'heroicon-m-exclamation-triangle'"
        class="h-5 w-5 shrink-0"
    />

    <span class="min-w-0 flex-1 font-medium">
        {{ $status['message'] }}
        @if ($ready && $status['opened_by'])
            <span class="font-normal opacity-80">Shift opened by {{ $status['opened_by'] }}.</span>
        @endif
    </span>

    <a
        href="{{ $posUrl }}"
        class="inline-flex shrink-0 items-center gap-1 rounded-lg px-2.5 py-1 text-xs font-semibold ring-1 ring-current/30 hover:bg-white/60 dark:hover:bg-white/10"
    >
        <x-filament::icon icon="heroicon-m-computer-desktop" class="h-3.5 w-3.5" />
        {{ $ready ? 'Open POS terminal' : 'Connect a till' }}
    </a>
</div>
