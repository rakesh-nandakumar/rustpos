{{--
    The countdown in the Data page's confirm modals (purge and restore). It
    publishes the seconds left to the `confirmCountdown` Alpine store, which
    the modal's submit button binds its disabled state to (see
    ManageTenantData::countdownAttributes() — the button carries Filament's
    own x-data, so it cannot hold this state itself). Re-rendered, and so
    restarted, every time a modal opens. The server independently refuses a
    confirmation issued less than tenancy-purge.min_confirm_seconds ago.
--}}
<div
    x-data="{ seconds: {{ (int) $seconds }} }"
    x-init="
        $store.confirmCountdown = seconds
        let t = setInterval(() => {
            if (seconds > 0) seconds--
            $store.confirmCountdown = seconds
            if (seconds <= 0) clearInterval(t)
        }, 1000)
    "
    class="flex items-center gap-2 rounded-lg bg-danger-50 px-3 py-2 text-sm font-medium text-danger-700 dark:bg-danger-500/10 dark:text-danger-400"
>
    <x-filament::icon icon="heroicon-m-clock" class="h-4 w-4 shrink-0" />
    <span x-show="seconds > 0" x-text="`Confirm unlocks in ${seconds}…`"></span>
    <span x-show="seconds <= 0" x-cloak>You can confirm now.</span>
</div>
