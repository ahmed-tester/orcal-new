<div class="company">
    <strong>{{ $company['name'] }}</strong>
    <div class="reasons">
        <span>{{ __('preview.reason') }}</span>
        @foreach($company['reasons'] as $reason)
            <b>{{ $reason }}</b>
        @endforeach
    </div>
    @foreach($company['windows'] as $window)
        <small>{{ __('preview.window') }} <bdi>{{ $window['start'] }} — {{ $window['end'] }}</bdi></small>
    @endforeach
</div>
