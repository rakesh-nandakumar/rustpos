{{--
    "⚠ N pending sync" — the always-visible sign that sales rung up at this till
    are still only on this device. Hidden while nothing is waiting. The eye opens
    the list (pos-outbox-script) with every sale in full.

    Rendered in the top bar of every page for sellers, and inside the POS
    terminal's own header, which hides the top bar in expanded mode.

    Amber while the sales are simply waiting for the connection; red when they
    cannot send without the cashier doing something (signed out), and pulsing
    once any has been waiting long enough that a backup is advisable.
--}}
@php $block = $block ?? false; @endphp
<div
    class="vxo-badge"
    @if ($block) style="margin: .375rem .5rem; justify-content: center" @endif
    x-data="{
        n: 0,
        health: 'ok',
        stuck: false,
        pulse: false,
        refresh() {
            const o = window.VellixOutbox;
            if (! o) { this.n = 0; return; }
            const all = o.entries();
            this.n = all.length;
            this.health = o.health();
            this.stuck = all.some((e) => e.state === 'stuck' || e.state === 'auth') || this.health === 'auth';
            this.pulse = this.n > 0 && o.oldestAgeMs() > o.BACKUP_NUDGE_MS;
        },
    }"
    x-init="refresh(); setInterval(() => refresh(), 30000)"
    x-on:vellix-outbox:changed.window="refresh()"
    x-show="n > 0"
    x-cloak
    :class="{ 'bad': stuck, 'pulse': pulse }"
>
    <button
        type="button"
        x-on:click="window.VellixOutbox.openModal('info')"
        :title="stuck ? 'Some sales cannot be sent until you sign in again. Click to see them.' : 'These sales have not reached the server yet. Click to see them.'"
    >
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd"/></svg>
        <span x-text="n + ' pending sync'"></span>
        {{-- the eye: the same click, but it says what it does --}}
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 12.5a2.5 2.5 0 100-5 2.5 2.5 0 000 5z"/><path fill-rule="evenodd" d="M.664 10.59a1.651 1.651 0 010-1.186A10.004 10.004 0 0110 3c4.257 0 7.893 2.66 9.336 6.41.147.381.146.804 0 1.186A10.004 10.004 0 0110 17c-4.257 0-7.893-2.66-9.336-6.41zM14 10a4 4 0 11-8 0 4 4 0 018 0z" clip-rule="evenodd"/></svg>
    </button>
</div>
