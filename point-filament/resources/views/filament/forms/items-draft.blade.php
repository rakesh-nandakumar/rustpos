{{--
    Keeps the GRN create form's state as a draft in this browser and, when it
    has put one back, says so — with the way out.

    A delivery can run to hundreds of lines, and the form lived only in the
    Livewire component: one refresh emptied it. The behaviour (save as it
    changes, restore on load, expire, clear once the GRN is saved) is
    window.vellixFormDraft in partials/draft-storage-script.blade.php; this is
    just its mount point. Hidden until something has actually been restored, so
    an ordinary visit sees no trace of it.

    "Discard draft" is not optional furniture: a restored draft comes back on
    every visit, so without a way to drop it the only escape from an abandoned
    one would be waiting out its expiry.
--}}
@php
    // Reused by every create form whose rows live in an `items` repeater:
    // pass `surface` (the draft's name) and, if a link can pre-fill the form,
    // `skipRestore`.
    $surface ??= 'grn.create';
    $skipRestore ??= false;
@endphp
<div
    x-data="vellixFormDraft({
        key: @js(\App\Support\DraftKey::for($surface)),
        ttl: {{ 48 * 60 * 60 * 1000 }},
        skipRestore: @js($skipRestore),
        itemsPath: 'items',
        itemField: 'product_id',
        @if ($surface === 'grn.create')
        // 2: Qty no longer includes the free units.
        revision: 2,
        upgrade: (data) => window.VellixGrnDraftUpgrade(data),
        @endif
    })"
    x-show="restored"
    x-cloak
    class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-warning-50 px-4 py-3 text-sm text-warning-700 ring-1 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-300 dark:ring-warning-400/30"
>
    <span x-text="label"></span>

    <x-filament::button type="button" color="gray" size="sm" x-on:click="discard()">
        Discard draft
    </x-filament::button>
</div>
