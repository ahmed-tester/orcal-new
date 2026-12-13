@foreach ($keys as $key)
    @php
        $ascending = ($sort ?? 'date:asc') === $key.':asc';
        $descending = $sort === $key.':desc';
        $action = $key === 'date'
            ? ($descending ? 'ascending' : 'descending')
            : ($ascending ? 'descending' : ($descending ? 'reset' : 'ascending'));
    @endphp
    <th scope="col" wire:key="af-{{ $table }}-{{ $key }}"
        @if ($ascending || $descending) aria-sort="{{ $ascending ? 'ascending' : 'descending' }}" @endif
        @if (! empty($columns[$key]['width'])) style="width:{{ $columns[$key]['width'] }}" @endif>
        @if (! \App\Services\Financial\Funds\AssetFundStatementService::canSort($table, $key))
            {{ $columns[$key]['label'] }}
        @else
            <button type="button" class="af-sort" wire:click="sortTable('{{ $table }}', '{{ $key }}')"
                title="{{ __('asset_funds.statement.sort.'.$action) }}">
                <span>{{ $columns[$key]['label'] }}</span>
                <x-filament::icon :icon="$ascending ? 'heroicon-m-chevron-up' : 'heroicon-m-chevron-down'" aria-hidden="true" />
            </button>
        @endif
    </th>
@endforeach
