@php
    $t = fn ($key) => __('installment_diagnostics.'.$key);
    $rtl = app()->getLocale() === 'ar';
    $review = $summary['unexplained'] !== 0 || $summary['mismatches'] > 0;
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $t('title') }}</title>
<style>
    *{box-sizing:border-box}body{background:#f3f6fa;color:#162d46;font:15px/1.7 Tahoma,Arial,sans-serif;margin:0}
    main{max-width:1180px;margin:auto;padding:20px}h1,h2,p{margin:0 0 12px}h1{font-size:24px}h2{font-size:18px}
    section,form,.tiles div{background:white;border:1px solid #d9e3ec;border-radius:12px;padding:16px;margin-bottom:16px}
    form,.tiles,.pair{display:flex;gap:12px;flex-wrap:wrap}form{align-items:end}label,.tiles div,.pair section{flex:1 1 180px;min-width:0}
    input,select,button{width:100%;font:inherit;padding:6px;border:1px solid #cbd6e2;border-radius:6px;background:white}
    button{background:#125c69;color:white;cursor:pointer;width:auto;padding-inline:20px}bdi{font-variant-numeric:tabular-nums}
    .tiles bdi{display:block;font-size:23px;font-weight:bold}.tiles div:last-child{background:#173958;color:white}
    table{border-collapse:collapse;width:100%}td,th{text-align:start;padding:8px;border-bottom:1px solid #e7eef3}
    th{background:#eef4f8}td:last-child{text-align:end}.detail{overflow:auto;white-space:nowrap}
    .flag{background:#fff1df;color:#922f11}.ok{background:#e5f7ef;color:#075845}strong{display:block;padding:10px;border-radius:6px}
    nav{display:flex;gap:20px;margin-block:12px}a{color:#125c69}.pair section{flex-basis:370px}p{color:#506277}
</style>
<main>
    <h1>{{ $t('title') }}</h1>
    <p>{{ $t('hint') }}</p>
    @foreach($errors->all() as $error)<strong class="flag">{{ $error }}</strong>@endforeach
    <form method="get">
        @foreach(['from','to'] as $key)
            <label>{{ $t($key) }}<input required type="date" name="date_{{ $key }}" value="{{ $filters['date_'.$key] }}"></label>
        @endforeach
        <label>{{ $t('companies') }}
            <select multiple name="company_id[]" size="4">
                @foreach($companies as $id => $name)
                    <option value="{{ $id }}" @selected(in_array($id, $filters['company_id']))>{{ $name }} (#{{ $id }})</option>
                @endforeach
            </select>
        </label>
        <label>{{ $t('branch') }}
            <select name="branch_id">
                <option value="">{{ $t('all') }}</option>
                @foreach($branches as $branch)
                    <option value="{{ $branch->id }}" @selected(($filters['branch_id'] ?? null) == $branch->id)>{{ $branch->name }} · {{ $companies[$branch->company_id] }}</option>
                @endforeach
            </select>
        </label>
        <label>{{ $t('group') }}
            <select name="group">
                <option value="">{{ $t('all') }}</option>
                @foreach(\App\Services\Performance\InstallmentCollectionDiagnostics::GROUPS as $key)
                    <option value="{{ $key }}" @selected(($filters['group'] ?? null) === $key)>{{ $t($key) }}</option>
                @endforeach
            </select>
        </label>
        <button>{{ $t('show') }}</button>
    </form>
    <div class="tiles">
        @foreach(['total','collected','remaining','gap'] as $key)
            <div>{{ $t($key) }}<bdi dir="ltr">{{ number_format($summary[$key] / 100, 2) }}</bdi></div>
        @endforeach
    </div>
    <p>{{ $t('formula') }}</p>
    <div class="pair">
        <section>
            <h2>{{ $t('impact') }}</h2>
            <table>
                @foreach(['older'=>1,'later'=>1,'undated'=>1,'before'=>-1,'after'=>-1,'excluded'=>-1,'deposit'=>-1,'excess'=>1] as $key => $sign)
                    <tr><td>{{ $t($key) }}</td><td><bdi dir="ltr">{{ number_format($sign * $summary[$key] / 100, 2) }}</bdi></td></tr>
                @endforeach
            </table>
        </section>
        <section>
            <h2>{{ $t('check') }}</h2>
            <strong class="{{ $review ? 'flag' : 'ok' }}">{{ $t($review ? 'warning' : 'clean') }}</strong>
            <table>
                @foreach(['current','linked','drift','mismatches','unexplained'] as $key)
                    <tr><td>{{ $t($key) }}</td><td><bdi dir="ltr">{{ $key === 'mismatches' ? $summary[$key] : number_format($summary[$key] / 100, 2) }}</bdi></td></tr>
                @endforeach
            </table>
            <p>{{ $t('note') }}</p>
        </section>
    </div>
    @foreach(['vouchers' => $vouchers, 'contracts' => $contracts] as $kind => $page)
        <section id="{{ $kind }}">
            <h2>{{ $t($kind) }}</h2>
            <div class="detail">
                <table>
                    <thead><tr>
                        @foreach($kind === 'vouchers' ? ['voucher','payment_date','number','date','category','amount'] : ['number','date','sum','deposit','paid','actual','balance','expected','difference','status'] as $field)
                            <th>{{ $t($field) }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @forelse($page as $row)
                            <tr class="{{ ($row->mismatch ?? false) ? 'flag' : '' }}">
                                @if($kind === 'vouchers')
                                    <td><bdi>{{ $row->voucher_number ?: '#'.$row->id }}</bdi></td>
                                    <td><bdi>{{ $row->payment_date }}</bdi></td>
                                @endif
                                <td><bdi>{{ $row->installment_number ?: '#'.($row->installment_id ?? $row->id) }}</bdi></td>
                                <td><bdi>{{ $row->installment_date }}</bdi></td>
                                @if($kind === 'vouchers')
                                    <td>{{ $t($row->bucket) }}</td>
                                    <td><bdi>{{ number_format($row->amount, 2) }}</bdi></td>
                                @else
                                    @foreach(['total_amount','down_payment','paid_amount','linked','remaining_amount','expected','drift'] as $field)
                                        <td><bdi dir="ltr">{{ number_format($row->$field, 2) }}</bdi></td>
                                    @endforeach
                                    <td>{{ $t($row->mismatch ? 'review' : 'ok') }}</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $kind === 'vouchers' ? 6 : 10 }}">{{ $t('empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <nav>
                @if($page->previousPageUrl())<a href="{{ $page->previousPageUrl() }}#{{ $kind }}">{{ $t('prev') }}</a>@endif
                @if($page->nextPageUrl())<a href="{{ $page->nextPageUrl() }}#{{ $kind }}">{{ $t('next') }}</a>@endif
            </nav>
        </section>
    @endforeach
</main>
</html>
