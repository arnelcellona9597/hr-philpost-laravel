@php
    use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

    $display = function (?array $cell): string {
        if ($cell === null) {
            return '';
        }

        if (isset($cell['t'])) {
            return trim((string) $cell['t']);
        }

        $value = $cell['v'] ?? null;

        return match (true) {
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_float($value) && floor($value) != $value => number_format($value, 2),
            is_float($value) || is_int($value) => abs($value) >= 1000 ? number_format($value, 0) : (string) (int) $value,
            default => (string) $value,
        };
    };
    $numeric = fn (?array $cell): bool => $cell !== null && (is_int($cell['v'] ?? null) || is_float($cell['v'] ?? null));
    $title = $sheet->monthLabel() ? $sheet->kindLabel().' — '.$sheet->monthLabel() : $sheet->name;
    $headRows = array_filter($rows, fn (int $line): bool => $header && $line <= $header, ARRAY_FILTER_USE_KEY);
    $bodyRows = array_filter($rows, fn (int $line): bool => ! $header || $line > $header, ARRAY_FILTER_USE_KEY);
@endphp

<x-layouts.app :title="$sheet->name" :heading="$title" :back="['href' => route('payroll.records.index'), 'label' => 'Payroll records']" :description="'Sheet “'.$sheet->name.'” of '.$sheet->archive->name.' · shown as Excel last calculated it; point at a computed cell to see its formula.'">
    <x-slot:actions>
        @foreach ($payrolls as $payroll)
            <a class="btn-secondary" href="{{ route('payroll.show', $payroll) }}"><x-icon name="wallet" /> {{ $payroll->half === 1 ? '1st half' : '2nd half' }} · {{ $payroll->status->value }}</a>
        @endforeach
        <a class="btn-secondary" href="{{ route('payroll.records.sheet.download', $sheet) }}"><x-icon name="download" /> This sheet</a>
        <a class="btn-secondary" href="{{ route('payroll.records.download', $sheet->archive) }}"><x-icon name="download" /> Original workbook</a>
    </x-slot:actions>

    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <form method="get" class="flex flex-wrap items-end gap-3">
            <div>
                <label class="label" for="q">Find a name or station</label>
                <input class="input w-64" id="q" name="q" type="search" value="{{ $search }}" />
            </div>
            @if ($hasPeriods)
                <div>
                    <label class="label" for="period">Period</label>
                    <select class="input" id="period" name="period">
                        <option value="">All periods</option>
                        <option value="1" @selected($period === '1')>1st (1–15)</option>
                        <option value="2" @selected($period === '2')>2nd (16–end)</option>
                        <option value="3" @selected($period === '3')>3rd</option>
                    </select>
                </div>
            @endif
            <button class="btn-secondary"><x-icon name="filter" /> Show</button>
            @if ($search !== '' || $period)
                <a class="btn-ghost" href="{{ route('payroll.records.sheet', $sheet) }}">Clear</a>
            @endif
        </form>
        <details class="relative">
            <summary class="btn-secondary cursor-pointer list-none"><x-icon name="sheet" /> Other sheets</summary>
            <nav class="card absolute right-0 z-10 mt-1 max-h-96 w-72 overflow-auto p-1" aria-label="Sheets in this workbook">
                @foreach ($siblings as $other)
                    <a @class(['block rounded-md px-3 py-1.5 text-sm hover:bg-surface-2', 'font-semibold text-primary-ink' => $other->id === $sheet->id]) href="{{ route('payroll.records.sheet', $other) }}">{{ $other->name }}</a>
                @endforeach
            </nav>
        </details>
    </div>

    <div class="card overflow-hidden">
        <div class="max-h-[75vh] overflow-auto">
            <table class="w-max min-w-full border-collapse text-xs">
                <thead class="sticky top-0 z-[2] bg-surface-2">
                    <tr>
                        <th class="sticky left-0 z-[3] border-b border-r border-line bg-surface-2 px-2 py-1 text-right font-mono text-[10px] text-muted">#</th>
                        @foreach ($columns as $column)
                            <th class="border-b border-r border-line px-2 py-1 font-mono text-[10px] font-normal text-muted">{{ Coordinate::stringFromColumnIndex($column) }}</th>
                        @endforeach
                    </tr>
                    @foreach ($headRows as $line => $row)
                        <tr>
                            <th class="sticky left-0 z-[3] border-b border-r border-line bg-surface-2 px-2 py-1 text-right font-mono text-[10px] font-normal text-muted">{{ $line }}</th>
                            @foreach ($columns as $column)
                                <th class="max-w-48 border-b border-r border-line px-2 py-1 text-left align-bottom font-semibold">{{ $display($row[$column] ?? null) }}</th>
                            @endforeach
                        </tr>
                    @endforeach
                </thead>
                <tbody>
                    @forelse ($bodyRows as $line => $row)
                        <tr class="hover:bg-surface-2">
                            <td class="sticky left-0 z-[1] border-b border-r border-line bg-surface px-2 py-1 text-right font-mono text-[10px] text-muted">{{ $line }}</td>
                            @foreach ($columns as $column)
                                @php($cell = $row[$column] ?? null)
                                <td @class(['whitespace-nowrap border-b border-r border-line px-2 py-1', 'text-right tabular' => $numeric($cell), 'cursor-help text-primary-ink' => isset($cell['f'])]) @if (isset($cell['f'])) title="{{ $cell['f'] }}" @endif>{{ $display($cell) }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td class="px-4 py-6 text-center text-muted" colspan="{{ count($columns) + 1 }}">No rows match.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <p class="mt-2 text-xs text-muted">{{ number_format(count($bodyRows)) }} row(s) shown · {{ number_format($sheet->formula_count) }} formulas in this sheet. Blue cells are computed by a formula. “This sheet” downloads it with its formulas; formulas that read another sheet are given as their value. The original workbook is unchanged.</p>
</x-layouts.app>
