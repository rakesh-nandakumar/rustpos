{{-- Bill discounts are edited in the Alpine items table; retain their schema validation. --}}
@error($getStatePath())
    <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
@enderror
