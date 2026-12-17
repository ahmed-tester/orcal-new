<div data-answer>
    @if($focus)
        @forelse($records as $record)
            <div class="record">@include('performance-preview.metrics', ['metrics' => $record])</div>
        @empty
            <small>{{ __('preview.empty') }}</small>
        @endforelse
    @else
        @forelse($companies as $id => $company)
            <article>
                @include('performance-preview.company')
                @include('performance-preview.metrics', ['metrics' => $rows[$id] ?? ['count' => 0]])
                @if(($rows[$id]['count'] ?? 0) > 0)
                    <details class="records" data-section="{{ $section }}" data-focus="{{ $id }}">
                        <summary>{{ __('preview.records') }} ({{ $rows[$id]['count'] }})</summary>
                        <div data-output aria-live="polite"></div>
                    </details>
                @endif
            </article>
        @empty
            <small>{{ __('preview.empty') }}</small>
        @endforelse
    @endif
    @if($more)
        <button type="button" data-next="{{ $page + 1 }}">{{ __('preview.more') }}</button>
    @endif
</div>
