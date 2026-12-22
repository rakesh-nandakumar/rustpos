{{--
    Letterhead for the A4 till reports: business on the left, report title on
    the right. The logo is skipped in the PDF ($forPdf) — DomPDF runs with
    remote fetching off, and the logo is a URL.
--}}
@php
    $contacts = array_map(fn (array $line): string => $line['label'].' '.$line['value'], $business->contactLines());
@endphp
<table class="letterhead">
    <tr>
        <td>
            @if (! ($forPdf ?? false) && $business->logo !== null)
                <img class="logo" src="{{ $business->logo }}" alt="" /><br />
            @endif
            <p class="brand-name">{{ $business->displayName() }}</p>
            @if ($business->address !== null)
                <p class="brand-sub">{{ $business->address }}</p>
            @endif
            @if ($contacts !== [])
                <p class="brand-sub">{{ implode(' · ', $contacts) }}</p>
            @endif
        </td>
        <td class="r">
            <p class="doc-title">{{ $title }}</p>
            @foreach (array_filter((array) ($subtitle ?? [])) as $line)
                <p class="doc-sub">{{ $line }}</p>
            @endforeach
        </td>
    </tr>
</table>
<div class="rule"></div>
