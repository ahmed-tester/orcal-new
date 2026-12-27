@php
    $visibleCols = array_values(array_filter($cols, fn ($c) => isset($defs[$c])));

    $groupMap = [
        'turn_order' => 'member',
        'member_name' => 'member',
        'phone' => 'member',
        'payout_month' => 'member',
        'installments_count' => 'installments',
        'monthly_installment' => 'installments',
        'total_final_amount' => 'installments',
        'paid_amount' => 'installments',
        'remaining_amount' => 'installments',
        'has_received_payout' => 'payout',
        'payout_amount' => 'payout',
        'payout_date' => 'payout',
        'status' => 'payout',
    ];

    $moneyCols = [
        'monthly_installment',
        'total_final_amount',
        'paid_amount',
        'remaining_amount',
        'payout_amount',
    ];

    $intCols = ['installments_count'];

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
                    {{ __('funds.rosca_statement.pdf_groups.'.$run['group']) }}
                </th>
            @endforeach
        </tr>
        <tr class="sub-header-row">
            <th class="sub-member col-idx">{{ __('funds.rosca_statement.cols.index') }}</th>
            @foreach ($visibleCols as $idx => $col)
                @php
                    $grp = $colGroups[$idx];
                    $shortKey = 'funds.rosca_statement.pdf_short_cols.'.$col;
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
                            $display = $raw ?: '—';
                        } elseif ($col === 'turn_order') {
                            $classes[] = 'col-turn';
                            $display = $raw !== null && $raw !== '' ? $raw : '—';
                        } elseif ($col === 'has_received_payout') {
                            $received = ! empty($row['has_received_payout']);
                            $classes[] = $received ? 'val-paid' : 'val-pending';
                            $display = $row['has_received_payout_label'] ?? '—';
                        } elseif ($col === 'payout_amount') {
                            $classes[] = 'col-num';
                            if ($raw === null) {
                                $classes[] = ! empty($row['payout_is_unsettled']) ? 'val-remaining' : 'val-zero';
                                $display = $row['payout_amount_display'] ?? '—';
                            } else {
                                $classes[] = 'val-strong';
                                $display = number_format((float) $raw, 2);
                            }
                        } elseif ($col === 'status') {
                            $display = $row['status_label'] ?? '—';
                        } elseif (in_array($col, ['phone', 'payout_month', 'payout_date'], true)) {
                            $classes[] = 'col-nowrap';
                            if ($raw === null || $raw === '' || $raw === '—') {
                                $classes[] = 'val-zero';
                            }
                            $display = $raw ?: '—';
                        } elseif ($isNumeric) {
                            $classes[] = 'col-num';
                            if ($numVal == 0.0) {
                                $classes[] = 'val-zero';
                            } elseif ($col === 'paid_amount' && $numVal > 0) {
                                $classes[] = 'val-paid';
                            } elseif ($col === 'remaining_amount' && $numVal > 0) {
                                $classes[] = 'val-remaining';
                            } elseif ($col === 'total_final_amount' && $numVal > 0) {
                                $classes[] = 'val-strong';
                            }
                            $display = $isMoney ? number_format((float) $raw, 2) : number_format((int) $raw);
                        } else {
                            $display = $raw ?: '—';
                        }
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
                    @php $sepClass = isset($groupStartIndices[$idx]) ? ' group-sep' : ''; @endphp
                    @if ($col === 'member_name')
                        <td class="col-name{{ $sepClass }}">{{ __('funds.print.totals') }} ({{ $rows->count() }})</td>
                    @elseif (in_array($col, $moneyCols, true))
                        @php
                            $tVal = (float) ($totals[$col] ?? 0);
                            $tCls = 'col-num'.$sepClass;
                            if ($tVal == 0.0) {
                                $tCls .= ' val-zero';
                            } elseif ($col === 'paid_amount') {
                                $tCls .= ' val-paid';
                            } elseif ($col === 'remaining_amount') {
                                $tCls .= ' val-remaining';
                            }
                        @endphp
                        <td class="{{ $tCls }}">{{ number_format($tVal, 2) }}</td>
                    @elseif (in_array($col, $intCols, true))
                        <td class="col-num{{ $sepClass }}">{{ number_format((int) ($totals[$col] ?? 0)) }}</td>
                    @else
                        <td class="val-zero{{ $sepClass }}">—</td>
                    @endif
                @endforeach
            </tr>
        </tfoot>
    @endif
</table>
