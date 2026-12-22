@php
    use App\Support\HrDate;

    $money = fn (?int $centavos): string => $centavos === null ? '—' : '₱'.number_format($centavos / 100, 2);
    $issuable = $counts['total'] - $counts['blocked'];
    $parts = (int) ceil(max($issuable, 1) / $maxPdf);
@endphp

<x-layouts.app title="Review contracts" :heading="'Review '.number_format($counts['total']).' contract'.($counts['total'] === 1 ? '' : 's').' before issuing'" :back="['href' => route('contracts.review.edit', $token), 'label' => 'Back to edit']" description="Nothing has been issued yet and no control numbers are taken. Check every contract, preview them as they will print, remove anyone who should not be in this batch, then confirm.">
    <x-slot:actions>
        <a class="btn-secondary" href="{{ route('contracts.review.edit', $token) }}"><x-icon name="edit" /> Back to edit / add workers</a>
        @for ($part = 1; $part <= $parts; $part++)
            <a class="btn-secondary" href="{{ route('contracts.review.preview', [$token, 'part' => $part]) }}" target="_blank" rel="noopener"><x-icon name="eye" /> Preview all{{ $parts > 1 ? ' — part '.$part : '' }}</a>
        @endfor
    </x-slot:actions>

    <div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="card p-4"><p class="text-xs text-muted">Contracts in this batch</p><p class="text-2xl font-semibold tabular">{{ number_format($counts['total']) }}</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Ready</p><p class="text-2xl font-semibold tabular text-success">{{ number_format($counts['ready']) }}</p></div>
        <div @class(['card p-4', 'border-warning' => $counts['warned'] > 0])><p class="text-xs text-muted">To check (warnings)</p><p class="text-2xl font-semibold tabular text-warning">{{ number_format($counts['warned']) }}</p></div>
        <div @class(['card p-4', 'border-danger' => $counts['blocked'] > 0])><p class="text-xs text-muted">Cannot be issued (errors)</p><p class="text-2xl font-semibold tabular text-danger">{{ number_format($counts['blocked']) }}</p></div>
    </div>

    <p class="mb-4 text-sm text-fg-2">
        {{ $semester?->label ?? 'Each contract goes in the semester it starts in' }}
        · Template: {{ $template?->name ?? '—' }}
        · Date issued: {{ $draft['shared']['issued_date'] ? HrDate::format($draft['shared']['issued_date']) : HrDate::format(HrDate::today()) }}
    </p>

    <section class="card overflow-hidden" aria-labelledby="review-heading">
        <h2 id="review-heading" class="sr-only">Contracts to review</h2>
        <div class="max-h-[65vh] overflow-auto">
            <table class="table text-xs [&_td]:align-top">
                <thead class="sticky top-0 z-10">
                    <tr>
                        <th class="w-8">No.</th>
                        <th class="min-w-40">Worker</th>
                        <th class="min-w-32">Position · Scope of service</th>
                        <th class="min-w-44">Office · Supervisor</th>
                        <th>Contract period</th>
                        <th class="text-right">Daily wage</th>
                        <th>In service</th>
                        <th>Status</th>
                        <th><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($results as $number => $result)
                        @php($terms = $result['terms'])
                        @php($employee = $result['employee'])
                        <tr @class(['bg-danger-soft/40' => $result['errors'] !== []])>
                            <td class="tabular text-muted">{{ $number + 1 }}</td>
                            <td>
                                <span class="font-medium">{{ $employee?->full_name ?? 'Unknown worker' }}</span>
                                <span class="block font-mono text-[11px] text-muted">{{ $employee?->employee_id }}</span>
                                <span class="block text-[11px] text-muted">{{ $employee?->station?->name }}{{ $employee?->unit ? ' · '.$employee->unit->name : '' }}</span>
                                <span class="block text-[11px] text-muted">{{ $terms['address'] ?? '' }}</span>
                            </td>
                            <td>{{ $terms['position'] ?? '' }}<span class="block text-[11px] text-muted">{{ $result['scope']?->name ?? 'No scope of service' }}</span></td>
                            <td>{{ $terms['office'] ?? '' }}<span class="block text-[11px] text-muted">Under: {{ $terms['place_of_service'] ?? '' }}</span></td>
                            <td class="whitespace-nowrap tabular">
                                @if ($terms)
                                    {{ HrDate::format($terms['term_start']) }} – {{ HrDate::format($terms['term_end']) }}
                                    <span class="block text-[11px] text-muted">{{ $result['length'] }}{{ $result['semester'] ? ' · '.$result['semester']->label : '' }}</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-right tabular">
                                @if ($terms)
                                    {{ $money($terms['daily_wage_centavos']) }} + {{ $terms['premium_percent'] }}%
                                    @if ($terms['second_wage_centavos'])
                                        <span class="block text-[11px] text-muted">→ {{ $money($terms['second_wage_centavos']) }} from {{ HrDate::format($terms['second_wage_from']) }}</span>
                                    @endif
                                    <span class="block text-[11px] text-muted">{{ $terms['wage_order'] ? 'W.O. '.$terms['wage_order'] : 'No wage order no.' }}</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap">
                                {{ $employee?->date_hired ? 'Since '.HrDate::format($employee->date_hired) : '—' }}
                                <span class="block text-[11px] text-muted">{{ $result['service'] ? $result['service'].' at the start' : '' }}</span>
                            </td>
                            <td class="whitespace-nowrap">
                                @if ($result['errors'] !== [])
                                    <span class="badge-danger">{{ count($result['errors']) }} error{{ count($result['errors']) === 1 ? '' : 's' }}</span>
                                @elseif ($result['warnings'] !== [])
                                    <span class="badge-warning">{{ count($result['warnings']) }} to check</span>
                                @else
                                    <span class="badge-success">Ready</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-right">
                                @if ($result['contract'])
                                    <a class="btn-ghost btn-sm" href="{{ route('contracts.review.preview', [$token, 'index' => $result['index']]) }}" target="_blank" rel="noopener"><x-icon name="eye" class="size-3.5" /> Preview</a>
                                @endif
                                <form method="post" action="{{ route('contracts.review.remove', $token) }}" class="inline" data-confirm="Remove {{ $employee?->full_name ?? 'this worker' }} from this batch?">
                                    @csrf
                                    <input type="hidden" name="index" value="{{ $result['index'] }}" />
                                    <button class="btn-ghost btn-sm text-danger"><x-icon name="x" class="size-3.5" /> Remove</button>
                                </form>
                            </td>
                        </tr>
                        @if ($result['errors'] !== [] || $result['warnings'] !== [])
                            <tr @class(['bg-danger-soft/40' => $result['errors'] !== []])>
                                <td></td>
                                <td colspan="8" class="!pt-0">
                                    <ul class="space-y-0.5">
                                        @foreach ($result['errors'] as $message)
                                            <li class="text-danger"><x-icon name="alert" class="mr-0.5 inline size-3" /> <span class="font-medium">Error:</span> {{ $employee?->full_name }} {{ $message }}</li>
                                        @endforeach
                                        @foreach ($result['warnings'] as $message)
                                            <li class="text-warning"><x-icon name="info" class="mr-0.5 inline size-3" /> <span class="font-medium">Check:</span> {{ $employee?->full_name }} {{ $message }}</li>
                                        @endforeach
                                    </ul>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="card mt-6 p-5" aria-labelledby="confirm-heading">
        <h2 id="confirm-heading" class="font-semibold">Confirm and issue</h2>
        @if ($counts['blocked'] > 0)
            <p class="mt-2 text-sm text-danger">{{ $counts['blocked'] }} contract{{ $counts['blocked'] === 1 ? ' has' : 's have' }} errors. Fix {{ $counts['blocked'] === 1 ? 'it' : 'them' }} with “Back to edit”, or remove {{ $counts['blocked'] === 1 ? 'it' : 'them' }} from this batch, before issuing.</p>
        @else
            <p class="mt-2 text-sm text-fg-2">
                {{ number_format($counts['total']) }} contract{{ $counts['total'] === 1 ? '' : 's' }} will be issued with control numbers, saved under Contracts, and opened for printing and PDF download.
                @if ($counts['warned'] > 0)
                    {{ $counts['warned'] }} {{ $counts['warned'] === 1 ? 'has' : 'have' }} warnings: make sure {{ $counts['warned'] === 1 ? 'it is' : 'they are' }} intended.
                @endif
            </p>
            <form method="post" action="{{ route('contracts.store') }}" class="mt-4 flex flex-wrap items-center gap-4">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}" />
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirmed" value="1" class="size-4" required /> I have reviewed and previewed these contracts and they are correct.</label>
                <button class="btn-primary"><x-icon name="check" /> Confirm and issue {{ number_format($counts['total']) }} contract{{ $counts['total'] === 1 ? '' : 's' }}</button>
            </form>
        @endif
    </section>
</x-layouts.app>
