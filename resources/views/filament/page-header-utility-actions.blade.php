@php
    $backHtml = trim(view('filament.back-button')->render());
    $favoriteHtml = trim(view('filament.favorite-button')->render());
@endphp

@if ($backHtml !== '' || $favoriteHtml !== '')
    <div class="fi-header-utility-actions no-print">
        {!! $backHtml !!}
        {!! $favoriteHtml !!}
    </div>
@endif
