<dl class="metrics">
    @foreach($metrics as $metric => $value)
        <div>
            <dt>
                @foreach(explode('.', $metric) as $field)
                    {{ $loop->first ? '' : ' · ' }}
                    @php($label = 'preview.'.($field === 'title' ? 'subject' : $field))
                    {{ Lang::has($label) ? __($label) : __('performance.financial.metrics.'.$field) }}
                @endforeach
            </dt>
            <dd><bdi>{{ is_numeric($value) && ! in_array($metric, ['number', 'name', 'title'], true) ? number_format($value, (float) $value == (int) $value ? 0 : 2) : $value }}</bdi></dd>
        </div>
    @endforeach
</dl>
