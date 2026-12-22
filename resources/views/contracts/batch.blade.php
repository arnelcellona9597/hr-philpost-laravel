@php
    use App\Support\HrDate;

    $chunks = $contracts->chunk($maxPdf);
@endphp

<x-layouts.app title="Contracts issued" :heading="number_format($contracts->count()).' contract'.($contracts->count() === 1 ? '' : 's')" :back="['href' => route('contracts.index'), 'label' => 'Contracts']" description="Preview and print them all at once, download them as PDF files, or open any one of them. They stay under Contracts, where you can find them again by scope, semester or status.">
    <x-slot:actions>
        @foreach ($chunks as $index => $chunk)
            <a class="btn-primary" href="{{ route('contracts.print-many', ['ids' => $chunk->pluck('id')->implode(',')]) }}" target="_blank" rel="noopener"><x-icon name="printer" /> Preview &amp; print all{{ $chunks->count() > 1 ? ' — part '.($index + 1) : '' }}</a>
        @endforeach
    </x-slot:actions>

    @if ($contracts->isEmpty())
        <div class="card"><x-empty-state title="No contracts to show" text="They may have been deleted. Find contracts under Contracts." /></div>
    @else
        <form method="post" action="{{ route('contracts.download') }}" class="card overflow-hidden">
            @csrf
            <div class="overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th class="w-8"><span class="sr-only">Include</span></th>
                            <th>Contract No.</th>
                            <th>Worker</th>
                            <th class="hidden lg:table-cell">Scope of service</th>
                            <th class="hidden md:table-cell">Station</th>
                            <th>Term</th>
                            <th class="text-right">Daily wage</th>
                            <th><span class="sr-only">Open</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($contracts as $contract)
                            <tr>
                                <td><input type="checkbox" name="ids[]" value="{{ $contract->id }}" class="size-4" checked aria-label="Include {{ $contract->control_number }}" /></td>
                                <td class="whitespace-nowrap font-medium tabular"><a class="text-primary-ink hover:underline" href="{{ route('contracts.show', $contract) }}">{{ $contract->control_number }}</a></td>
                                <td>{{ $contract->employee_name }}<span class="block text-xs text-muted">{{ $contract->position }}</span></td>
                                <td class="hidden text-fg-2 lg:table-cell">{{ $contract->scope?->name ?? '—' }}</td>
                                <td class="hidden text-fg-2 md:table-cell">{{ $contract->employee?->station?->name }}</td>
                                <td class="whitespace-nowrap text-fg-2 tabular">{{ HrDate::format($contract->term_start) }} – {{ HrDate::format($contract->term_end) }}<span class="block text-xs text-muted">{{ $contract->semester?->label }}</span></td>
                                <td class="text-right tabular">₱{{ number_format($contract->daily_wage_centavos / 100, 2) }}</td>
                                <td class="whitespace-nowrap text-right">
                                    <a class="btn-ghost btn-sm" href="{{ route('contracts.print', $contract) }}" target="_blank" rel="noopener" title="Preview and print this contract"><x-icon name="printer" class="size-3.5" label="Print {{ $contract->control_number }}" /></a>
                                    <a class="btn-ghost btn-sm" href="{{ route('contracts.pdf', $contract) }}" title="Download this contract as PDF"><x-icon name="download" class="size-3.5" label="Download {{ $contract->control_number }}" /></a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center gap-3 border-t border-line p-4">
                <span class="text-xs text-muted">Download the ticked contracts as separate files in one ZIP (up to {{ $maxPdf }} at a time).</span>
                <button class="btn-secondary btn-sm" name="format" value="pdf"><x-icon name="download" class="size-3.5" /> PDFs (ZIP)</button>
                <button class="btn-secondary btn-sm" name="format" value="docx"><x-icon name="download" class="size-3.5" /> Word files (ZIP)</button>
            </div>
        </form>
    @endif
</x-layouts.app>
