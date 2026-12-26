@php
    $visibleCols = array_values(array_filter($cols, fn ($c) => isset($defs[$c])));

    $groupMap = [
        'member_name' => 'member',
        'phone' => 'member',
        'joined_date' => 'member',
        'monthly_installment' => 'subscriptions',
        'sub_paid_installments' => 'subscriptions',
        'sub_partial_installments' => 'subscriptions',
        'sub_remaining_installments' => 'subscriptions',
        'subscriptions_paid' => 'subscriptions',
        'subscriptions_remaining' => 'subscriptions',
        'loans_count' => 'loans',
        'loans_total' => 'loans',
        'loans_paid' => 'loans',
        'loans_remaining' => 'loans',
        'loan_paid_installments' => 'loans',
        'loan_partial_installments' => 'loans',
        'loan_remaining_installments' => 'loans',
        'overdue_count' => 'overdue',
        'overdue_amount' => 'overdue',
    ];

    $moneyCols = [
        'monthly_installment',
        'subscriptions_paid',
        'subscriptions_remaining',
        'loans_total',
        'loans_paid',
        'loans_remaining',
        'overdue_amount',
    ];

    $intCols = [
        'sub_paid_installments',
        'sub_partial_installments',
        'sub_remaining_installments',
        'loans_count',
        'loan_paid_installments',
        'loan_partial_installments',
        'loan_remaining_installments',
        'overdue_count',
    ];

    $paidHighlightCols = ['subscriptions_paid', 'loans_paid'];
    $overdueHighlightCols = ['overdue_count', 'overdue_amount'];

    $groupRuns = [['group' => 'member', 'span' => 1]];
    $colGroups = [];
    $groupStartIndices = [];

    foreach ($visibleCols as $idx => $col) {
        $grp = $groupMap[$col] ?? 'member';
        $colGroups[$idx] = $grp;
        $lastKey = count($groupRuns) - 1;
        if ($groupRuns[$lastKey]['group'] === $grp) {
            $groupRuns[$lastKey]['span']++;
        } else {
            $groupRuns[] = ['group' => $grp, 'span' => 1];
            $groupStartIndices[$idx] = true;
        }
    }

    $totals = [];
    foreach ($visibleCols as $col) {
        if (in_array($col, $moneyCols, true)) {
            $totals[$col] = $rows->sum(fn ($r) => (float) ($r[$col] ?? 0));
        } elseif (in_array($col, $intCols, true)) {
            $totals[$col] = $rows->sum(fn ($r) => (int) ($r[$col] ?? 0));
        }
    }

    $hasMemberNameCol = in_array('member_name', $visibleCols, true);
@endphp

<table class="data-table members-table">
    <thead>
        <tr class="group-header-row">
            @foreach ($groupRuns as $runIdx => $run)
                <th colspan="{{ $run['span'] }}" class="grp-{{ $run['group'] }}{{ $runIdx > 0 ? ' group-sep-head' : '' }}">
                    {{ __('funds.loan_statement.pdf_groups.'.$run['group']) }}
                </th>
            @endforeach
        </tr>
        <tr class="sub-header-row">
            <th class="sub-member col-idx">{{ __('funds.loan_statement.cols.index') }}</th>
            @foreach ($visibleCols as $idx => $col)
                @php
                    $grp = $colGroups[$idx];
                    $shortKey = 'funds.loan_statement.pdf_short_cols.'.$col;
                    $label = \Illuminate\Support\Facades\Lang::has($shortKey) ? __($shortKey) : $defs[$col]['label'];
                @endphp
                <th class="sub-{{ $grp }}{{ isset($groupStartIndices[$idx]) ? ' group-sep' : '' }}{{ $col === 'member_name' ? ' th-name' : '' }}">
                    {{ $label }}
                </th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse ($rows as $i => $row)
            <tr class="{{ $i % 2 === 1 ? 'alt-row' : '' }}">
                <td class="col-idx">{{ $i + 1 }}</td>
                @foreach ($visibleCols as $idx => $col)
                    @php
                        $raw = $row[$col] ?? null;
                        $isMoney = in_array($col, $moneyCols, true);
                        $isInt = in_array($col, $intCols, true);
                        $isNumeric = $isMoney || $isInt;
                        $numVal = $isNumeric ? (float) $raw : null;

                        $classes = [];
                        if (isset($groupStartIndices[$idx])) {
                            $classes[] = 'group-sep';
                        }

                        if ($col === 'member_name') {
                            $classes[] = 'col-name';
                        } elseif (in_array($col, ['phone', 'joined_date'], true)) {
                            $classes[] = 'col-nowrap';
                            if ($raw === null || $raw === '' || $raw === '—') {
                                $classes[] = 'val-zero';
                            }
                        } elseif ($isNumeric) {
                            $classes[] = 'col-num';
                            if ($numVal == 0.0) {
                                $classes[] = 'val-zero';
                            } elseif (in_array($col, $overdueHighlightCols, true) && $numVal > 0) {
                                $classes[] = 'val-overdue';
                            } elseif (in_array($col, $paidHighlightCols, true) && $numVal > 0) {
                                $classes[] = 'val-paid';
                            } elseif (in_array($col, ['subscriptions_remaining', 'loans_remaining', 'loans_total'], true) && $numVal > 0) {
                                $classes[] = 'val-strong';
                            }
                        }

                        $display = $isMoney
                            ? number_format((float) $raw, 2)
                            : ($isInt ? number_format((int) $raw) : ($raw ?: '—'));
                    @endphp
                    <td @if ($classes !== []) class="{{ implode(' ', $classes) }}" @endif>{{ $display }}</td>
                @endforeach
            </tr>
        @empty
            <tr>
                <td colspan="{{ count($visibleCols) + 1 }}" class="empty-cell">{{ __('funds.print.no_records') }}</td>
            </tr>
        @endforelse
    </tbody>
    @if ($rows->count() > 0)
        <tfoot>
            <tr class="total-row">
                <td class="col-idx">{{ $hasMemberNameCol ? '' : __('funds.print.totals') }}</td>
                @foreach ($visibleCols as $idx => $col)
                    @php
                        $sepClass = isset($groupStartIndices[$idx]) ? ' group-sep' : '';
                    @endphp
                    @if ($col === 'member_name')
                        <td class="col-name{{ $sepClass }}">{{ __('funds.print.totals') }} ({{ $rows->count() }})</td>
                    @elseif (in_array($col, $moneyCols, true))
                        @php
                            $tVal = (float) ($totals[$col] ?? 0);
                            $tCls = 'col-num'.$sepClass;
                            if ($tVal == 0.0) {
                                $tCls .= ' val-zero';
                            } elseif (in_array($col, $overdueHighlightCols, true)) {
                                $tCls .= ' val-overdue';
                            } elseif (in_array($col, $paidHighlightCols, true)) {
                                $tCls .= ' val-paid';
                            }
                        @endphp
                        <td class="{{ $tCls }}">{{ number_format($tVal, 2) }}</td>
                    @elseif (in_array($col, $intCols, true))
                        @php
                            $tVal = (int) ($totals[$col] ?? 0);
                            $tCls = 'col-num'.$sepClass;
                            if ($tVal === 0) {
                                $tCls .= ' val-zero';
                            } elseif (in_array($col, $overdueHighlightCols, true)) {
                                $tCls .= ' val-overdue';
                            }
                        @endphp
                        <td class="{{ $tCls }}">{{ number_format($tVal) }}</td>
                    @else
                        <td class="val-zero{{ $sepClass }}">—</td>
                    @endif
                @endforeach
            </tr>
        </tfoot>
    @endif
</table>
