{{-- Every chosen contract of a semester, one per page, for printing or saving as one PDF from the browser. --}}
@php
    use App\Support\CertificateBlocks;

    $first = $contracts->first()->content;
@endphp

<x-layouts.print :title="$semester->label.' — '.$contracts->count().' contract(s)'" :paper="$first['paperSize']" :back="route('contracts.semesters.show', $semester)" :margin="CertificateBlocks::printPageMargin($first['margin'])">
    @foreach ($contracts as $contract)
        <x-certificates.certificate-sheet :paper-size="$contract->content['paperSize']" :margin="$contract->content['margin']" :void="$contract->isVoid()" print>{!! $bodies[$contract->id] !!}</x-certificates.certificate-sheet>
    @endforeach
</x-layouts.print>
