@php
    use App\Models\PayrollArchiveSheet;
    use App\Support\HrDate;
@endphp

<x-layouts.app title="Payroll records" heading="Payroll records" :back="['href' => route('payroll.index'), 'label' => 'Payroll']" description="The office's payroll workbooks, kept exactly as they were: every monthly payroll sheet with its values and formulas, the wage differentials, summaries and absences. Open a month to read it here, or download the sheet or the original workbook.">
    @if ($archives->isEmpty())
        <div class="card">
            <x-empty-state title="No payroll workbooks archived yet" text="An administrator adds a workbook on the server with php8.5 artisan hr:archive-payroll-workbook." />
        </div>
    @endif

    @foreach ($archives as $archive)
        @php
            $monthly = $archive->sheets->where('kind', 'monthly')->sortBy([['year', 'desc'], ['month', 'desc']])->groupBy('year');
            $others = $archive->sheets->where('kind', '!=', 'monthly');
        @endphp
        <section class="card mb-6 overflow-hidden" aria-labelledby="archive-{{ $archive->id }}">
            <header class="flex flex-wrap items-start justify-between gap-3 border-b border-line p-4">
                <div>
                    <h2 id="archive-{{ $archive->id }}" class="font-semibold">{{ $archive->name }}</h2>
                    <p class="mt-0.5 text-xs text-muted">
                        {{ $archive->original_filename }} · {{ number_format($archive->size_bytes / 1048576, 1) }} MB · {{ $archive->sheets->count() }} sheets kept · added {{ HrDate::format($archive->created_at) }}{{ $archive->uploadedBy ? ' by '.$archive->uploadedBy->name : '' }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a class="btn-secondary btn-sm" href="{{ route('payroll.records.download', $archive) }}"><x-icon name="download" class="size-3.5" /> Original workbook</a>
                    @if (auth()->user()->isSystemAdmin())
                        <form method="post" action="{{ route('payroll.records.destroy', $archive) }}" data-confirm="Delete the archived workbook “{{ $archive->name }}”? Its sheets and file are removed from Payroll records; payrolls already loaded from it stay.">
                            @csrf
                            @method('DELETE')
                            <button class="btn-ghost btn-sm text-danger"><x-icon name="trash" class="size-3.5" /> Delete</button>
                        </form>
                    @endif
                </div>
            </header>

            @foreach ($monthly as $year => $sheets)
                <div class="p-4">
                    <h3 class="mb-3 text-sm font-semibold text-fg-2">Monthly payroll {{ $year }}</h3>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        @foreach ($sheets as $sheet)
                            @php($halves = $periods->get($sheet->year.'-'.$sheet->month, collect())->sortBy('half'))
                            <article class="rounded-xl border border-line p-3">
                                <div class="flex items-start justify-between gap-2">
                                    <a class="font-medium hover:text-primary-ink" href="{{ route('payroll.records.sheet', $sheet) }}">{{ $sheet->monthLabel() }}</a>
                                    <a class="text-muted hover:text-primary-ink" href="{{ route('payroll.records.sheet.download', $sheet) }}" title="Download this sheet"><x-icon name="download" class="size-4" label="Download {{ $sheet->name }}" /></a>
                                </div>
                                <p class="mt-0.5 text-xs text-muted">Sheet “{{ $sheet->name }}” · {{ number_format($sheet->formula_count) }} formulas</p>
                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    @forelse ($halves as $payroll)
                                        <a class="{{ $payroll->status->badge() }} hover:opacity-80" href="{{ route('payroll.show', $payroll) }}">{{ $payroll->half === 1 ? '1–15' : '16–end' }} · {{ $payroll->status->value }}</a>
                                    @empty
                                        <span class="text-xs text-muted">Not in the payroll module</span>
                                    @endforelse
                                </div>
                            </article>
                        @endforeach
                    </div>
                </div>
            @endforeach

            @if ($others->isNotEmpty())
                <div class="border-t border-line">
                    <table class="table">
                        <thead><tr><th>Other sheets</th><th>Kind</th><th>Month</th><th class="text-right">Formulas</th><th><span class="sr-only">Download</span></th></tr></thead>
                        <tbody>
                            @foreach ($others->sortBy('position') as $sheet)
                                <tr>
                                    <td class="font-medium"><a class="hover:text-primary-ink" href="{{ route('payroll.records.sheet', $sheet) }}">{{ $sheet->name }}</a></td>
                                    <td class="text-fg-2">{{ $sheet->kindLabel() }}</td>
                                    <td class="text-fg-2">{{ $sheet->monthLabel() ?? ($sheet->year ?: '—') }}</td>
                                    <td class="text-right tabular">{{ number_format($sheet->formula_count) }}</td>
                                    <td class="text-right"><a class="btn-ghost btn-sm" href="{{ route('payroll.records.sheet.download', $sheet) }}"><x-icon name="download" class="size-3.5" /> Excel</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endforeach
</x-layouts.app>
