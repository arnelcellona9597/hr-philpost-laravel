@php
    use App\Support\Money;
    use App\Support\PayrollBatch;
    use Illuminate\Support\Carbon;

    $monthName = Carbon::create($plan['year'], $plan['month'], 1)->format('F Y');
    $loadable = 0;

    foreach ($plan['halves'] as $data) {
        $loadable += $data['editable'] ? collect($data['rows'])->where('errors', [])->count() : 0;
    }

    $money = fn (?int $centavos): string => $centavos === null ? '—' : Money::format($centavos);
@endphp

<x-layouts.app :title="'Check payroll workbook — '.$monthName" :heading="'Check the payroll workbook for '.$monthName" :back="['href' => route('payroll.import', ['year' => $plan['year'], 'month' => $plan['month']]), 'label' => 'Import payroll workbook']" :description="$filename.' · sheet “'.$plan['sheet'].'”. Nothing has been saved yet.'">
    @if (! str_contains(mb_strtoupper($plan['sheet']), mb_strtoupper(Carbon::create($plan['year'], $plan['month'], 1)->format('F'))))
        <p class="mb-4 rounded-lg bg-warning-soft px-4 py-3 text-sm text-warning">The sheet is named “{{ $plan['sheet'] }}”, but you chose {{ $monthName }}. Check that this is the right file and month.</p>
    @endif

    @foreach ($plan['halves'] as $half => $data)
        @php
            $rows = collect($data['rows']);
            $close = $rows->where('match', 'close');
            $invalid = $rows->filter(fn (array $row): bool => $row['errors'] !== []);
            $rateDiffers = $rows->filter(fn (array $row): bool => $row['file_rate'] !== null && $row['file_rate'] !== $row['slip_rate']);
            $netDiffers = $rows->filter(fn (array $row): bool => $row['file_net'] !== null && $row['new_net'] !== null && abs($row['file_net'] - $row['new_net']) > 1);
            $label = $half === 1 ? '1st half (1–15)' : '2nd half (16–end)';
        @endphp
        <section class="card mb-6 overflow-hidden" aria-labelledby="half-{{ $half }}">
            <header class="flex flex-wrap items-start justify-between gap-3 border-b border-line p-4">
                <div>
                    <h2 id="half-{{ $half }}" class="font-semibold">{{ $label }}{{ $data['period_name'] ? ' · '.$data['period_name'] : '' }}</h2>
                    <p class="mt-1 text-sm text-muted">
                        {{ $rows->count() }} row(s) matched · {{ $close->count() }} by a close name · {{ count($data['unmatched']) }} not matched · {{ count($data['not_in_file']) }} payslip(s) not in the file
                    </p>
                </div>
                @if ($data['period_id'] === null)
                    <a class="btn-secondary btn-sm" href="{{ route('payroll.create', ['year' => $plan['year'], 'month' => $plan['month'], 'half' => $half]) }}"><x-icon name="plus" class="size-3.5" /> Create the {{ $label }}</a>
                @elseif (! $data['editable'])
                    <span class="badge-warning">Not in Draft: this half won't be changed</span>
                @endif
            </header>

            <div class="space-y-2 p-4 text-sm empty:hidden">
                @if ($invalid->isNotEmpty())
                    <p class="rounded-lg bg-danger-soft px-3 py-2 text-danger">{{ $invalid->count() }} row(s) have values the payroll can't take and will be skipped: {{ $invalid->flatMap(fn ($row) => $row['errors'])->take(5)->implode(' · ') }}</p>
                @endif
                @if ($rateDiffers->isNotEmpty())
                    <p class="rounded-lg bg-warning-soft px-3 py-2 text-warning">{{ $rateDiffers->count() }} row(s) have a daily rate in the file that differs from the system's. The system's rate is kept; check those workers' pay history or wage area.</p>
                @endif
                @if ($netDiffers->isNotEmpty())
                    <p class="rounded-lg bg-warning-soft px-3 py-2 text-warning">{{ $netDiffers->count() }} row(s) will have a net pay different from the file's (shown in the table).</p>
                @endif
                @if ($data['unmatched'] !== [])
                    <details class="rounded-lg bg-surface-2 px-3 py-2">
                        <summary class="cursor-pointer font-medium">Rows not matched ({{ count($data['unmatched']) }}), not loaded</summary>
                        <ul class="mt-2 list-disc space-y-0.5 pl-5">
                            @foreach ($data['unmatched'] as $row)
                                <li>Row {{ $row['line'] }}: {{ $row['name'] }} — {{ $row['reason'] }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
                @if ($data['not_in_file'] !== [])
                    <details class="rounded-lg bg-surface-2 px-3 py-2">
                        <summary class="cursor-pointer font-medium">Payslips in the system that aren't in the file ({{ count($data['not_in_file']) }}), left as they are</summary>
                        <p class="mt-2">{{ implode(' · ', $data['not_in_file']) }}</p>
                    </details>
                @endif
            </div>

            @if ($rows->isNotEmpty())
                <div class="max-h-[32rem] overflow-auto border-t border-line">
                    <table class="table text-xs">
                        <thead class="sticky top-0 bg-surface">
                            <tr>
                                <th>Row</th><th>Name in the file</th><th>Worker in the payroll</th><th>Batch</th><th>Specific station</th>
                                <th class="text-right">Days</th><th class="text-right">Late</th><th class="text-right">OT</th><th class="text-right">OT RD/SH</th>
                                <th class="text-right">SSS</th><th class="text-right">HDMF</th><th class="text-right">CMPEAI</th><th class="text-right">Abs.</th><th class="text-right">Tard.</th>
                                <th class="text-right">Rate</th><th class="text-right">Net (file)</th><th class="text-right">Net (system)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php
                                    $values = $row['values'];
                                    $rateOff = $row['file_rate'] !== null && $row['file_rate'] !== $row['slip_rate'];
                                    $netOff = $row['file_net'] !== null && $row['new_net'] !== null && abs($row['file_net'] - $row['new_net']) > 1;
                                @endphp
                                <tr @class(['bg-danger-soft' => $row['errors'] !== []])>
                                    <td class="tabular text-muted">{{ $row['line'] }}</td>
                                    <td class="whitespace-nowrap">{{ $row['name'] }}</td>
                                    <td class="whitespace-nowrap">
                                        {{ $row['slip_name'] }}
                                        @if ($row['match'] === 'close')
                                            <span class="badge-warning ml-1" title="Matched by surname or a similar name">Close</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap">{{ $values['batch'] !== '' ? PayrollBatch::label($values['batch']) : '—' }}</td>
                                    <td>{{ $values['specific'] ?: '' }}</td>
                                    <td class="text-right tabular">{{ $values['days'] }}</td>
                                    <td class="text-right tabular">{{ $values['late'] }}</td>
                                    <td class="text-right tabular">{{ $values['ot'] }}</td>
                                    <td class="text-right tabular">{{ $values['ot_rest'] }}</td>
                                    <td class="text-right tabular">{{ $values['sss'] }}</td>
                                    <td class="text-right tabular">{{ $values['hdmf'] }}</td>
                                    <td class="text-right tabular">{{ $values['cmpeai'] }}</td>
                                    <td class="text-right tabular">{{ $values['absences'] }}</td>
                                    <td class="text-right tabular">{{ $values['tardiness'] }}</td>
                                    <td @class(['text-right tabular whitespace-nowrap', 'font-semibold text-warning' => $rateOff]) @if ($rateOff) title="File: {{ $money($row['file_rate']) }}" @endif>{{ $money($row['slip_rate']) }}</td>
                                    <td class="text-right tabular whitespace-nowrap">{{ $money($row['file_net']) }}</td>
                                    <td @class(['text-right tabular whitespace-nowrap', 'font-semibold text-warning' => $netOff])>{{ $row['errors'] !== [] ? implode(' ', $row['errors']) : $money($row['new_net']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endforeach

    <form method="post" action="{{ route('payroll.import.commit') }}" class="card flex flex-wrap items-center justify-between gap-3 p-4" data-confirm="Fill {{ $loadable }} payslip(s) from this file? Values already typed for these workers are replaced.">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}" />
        <p class="text-sm text-fg-2">{{ $loadable }} payslip(s) will be filled in. Rows not matched, rows with errors and halves not in Draft are skipped.</p>
        <div class="flex gap-2">
            <a class="btn-secondary" href="{{ route('payroll.import', ['year' => $plan['year'], 'month' => $plan['month']]) }}">Upload another file</a>
            <button class="btn-primary" @disabled($loadable === 0)><x-icon name="check" /> Load into payroll</button>
        </div>
    </form>
</x-layouts.app>
