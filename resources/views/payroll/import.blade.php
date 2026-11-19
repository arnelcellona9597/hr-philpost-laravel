@php
    $months = collect(range(1, 12))->mapWithKeys(fn (int $number): array => [$number => \Illuminate\Support\Carbon::create(2000, $number, 1)->format('F')]);
@endphp

<x-layouts.app title="Import payroll workbook" heading="Import the monthly payroll workbook" :back="['href' => route('payroll.index'), 'label' => 'Payroll']" description="Fill the month's payroll from the office's Excel workbook: the 1st half rows (Period 1) and the 2nd half rows (Period 2). You'll see every row matched to a worker before anything is saved.">
    @if ($errors->has('form'))
        <div class="mb-4 flex items-start gap-3 rounded-xl border border-danger/30 bg-danger-soft px-4 py-3 text-sm text-danger" role="alert">
            <x-icon name="alert" class="mt-0.5 size-4 shrink-0" />
            <span>{{ $errors->first('form') }}</span>
        </div>
    @endif

    <form method="post" action="{{ route('payroll.import.check') }}" enctype="multipart/form-data" class="card max-w-3xl space-y-5 p-6">
        @csrf
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="label" for="month">Month</label>
                <select class="input" id="month" name="month" required>
                    @foreach ($months as $number => $name)
                        <option value="{{ $number }}" @selected((int) old('month', $month) === $number)>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="label" for="year">Year</label>
                <input class="input" id="year" name="year" type="number" min="2000" max="2100" required value="{{ old('year', $year) }}" />
            </div>
        </div>
        <div>
            <label class="label" for="file">Payroll workbook (.xlsx)</label>
            <input class="input" id="file" name="file" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required />
            <p class="field-help">The sheet needs the usual columns: Specific Station, Period, Batch, Name, Daily Rate, No. of Days, No. of Late (mins), OT Hours, SSS, HDMF, CMPEAI, Net Pay, Absences and tardiness.</p>
        </div>
        <div class="rounded-lg bg-surface-2 px-4 py-3 text-sm text-fg-2">
            <p class="font-medium">What is loaded</p>
            <ul class="mt-1 list-disc space-y-0.5 pl-5">
                <li>Days, late minutes, OT hours, SSS, HDMF, CMPEAI, absences, tardiness, batch and specific station, into each worker's payslip for that half.</li>
                <li>Rates are not taken from the file: the system keeps each worker's rate and flags any row where the file's rate differs.</li>
                <li>Both halves must already exist and be in Draft. Create a missing half first from the Payroll list.</li>
            </ul>
        </div>
        <button class="btn-primary"><x-icon name="upload" /> Check file</button>
    </form>
</x-layouts.app>
