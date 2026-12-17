<x-layouts.app :title="'Print — '.$semester->label" :heading="'Print '.$semester->label" :back="['href' => route('contracts.semesters.show', $semester), 'label' => $semester->label]" :description="number_format($total).' contracts, in parts of up to 100 so each PDF opens quickly. Each part opens as a PDF ready to print.'">
    <div class="card divide-y divide-line">
        @foreach ($parts as $part)
            <div class="flex flex-wrap items-center justify-between gap-3 p-4">
                <div>
                    <p class="font-medium">Part {{ $part['number'] }}</p>
                    <p class="text-sm text-muted">Contracts {{ number_format($part['from']) }}–{{ number_format($part['to']) }}, by name</p>
                </div>
                <a class="btn-secondary" href="{{ $part['url'] }}" target="_blank" rel="noopener"><x-icon name="printer" /> Open part {{ $part['number'] }}</a>
            </div>
        @endforeach
    </div>
</x-layouts.app>
