@php
    $record = $getRecord();
    $action = $getAction();

    if ($action instanceof \Filament\Actions\Action) {
        $action = $action->getClone()->record($record);
    }
@endphp

@if ($action instanceof \Filament\Actions\Action && $action->isVisible())
    <div class="fi-ta-actions fi-align-center">
        {{ $action }}
    </div>
@endif
