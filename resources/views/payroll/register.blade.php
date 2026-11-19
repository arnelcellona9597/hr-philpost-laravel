@php
    $query = fn (?string $batch): array => array_filter(['period' => $period, 'batch' => $batch], fn ($value) => $value !== null);
@endphp

<x-layouts.print :title="'Payroll sheet — '.$period->name.($register['batch_title'] !== '' ? ' — '.$register['batch_title'] : '')" paper="Legal landscape" margin="8mm" :back="route('payroll.show', $period)">
    <div class="no-print mx-auto mb-4 flex max-w-[13.5in] flex-wrap items-center justify-between gap-2 px-2">
        <nav class="flex flex-wrap items-center gap-1.5" aria-label="Batch">
            <span class="text-xs font-medium text-muted">Batch:</span>
            <a class="{{ $register['batch'] === null ? 'btn-primary' : 'btn-ghost' }} btn-sm" href="{{ route('payroll.register', $query(null)) }}">All</a>
            @foreach ($register['batches'] as $value => $option)
                <a class="{{ $register['batch'] !== null && strcasecmp($register['batch'], (string) $value) === 0 ? 'btn-primary' : 'btn-ghost' }} btn-sm" href="{{ route('payroll.register', $query((string) $value)) }}">{{ $option['label'] }} <span class="text-[11px] opacity-70">({{ $option['count'] }})</span></a>
            @endforeach
        </nav>
        <div class="flex gap-2">
            <a class="btn-secondary btn-sm" href="{{ route('payroll.register.pdf', $query($register['batch'])) }}">PDF</a>
            <a class="btn-secondary btn-sm" href="{{ route('payroll.export', $query($register['batch'])) }}">Excel</a>
        </div>
    </div>
    <article class="sheet mx-auto mb-6 max-w-[13.5in] rounded-lg border border-line bg-white p-6 shadow-sm">
        @include('payroll._register')
    </article>
</x-layouts.print>
