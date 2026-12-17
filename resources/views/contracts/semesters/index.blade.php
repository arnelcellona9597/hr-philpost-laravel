@php
    use App\Support\HrDate;
@endphp

<x-layouts.app title="Contract semesters" heading="Contracts by semester" :back="['href' => route('contracts.index'), 'label' => 'Contracts']" description="COS contracts run by semester: the 1st from January to June, the 2nd from July to December. Open a semester, renew everyone not yet under contract, print them all, then close it so it stays as a read-only archive.">
    @if ($errors->has('form'))
        <div class="mb-4 rounded-lg bg-danger-soft px-4 py-3 text-sm text-danger" role="alert">{{ $errors->first('form') }}</div>
    @endif

    <details class="card mb-6 p-4" @if ($years->isEmpty()) open @endif>
        <summary class="cursor-pointer font-semibold"><x-icon name="plus" class="mr-1 inline size-4" /> Open a semester</summary>
        <form method="post" action="{{ route('contracts.semesters.store') }}" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-6">
            @csrf
            <div>
                <label class="label" for="new-year">Year</label>
                <input class="input" id="new-year" name="year" type="number" min="2000" max="2100" required value="{{ old('year', $suggested['year']) }}" />
            </div>
            <div class="lg:col-span-2">
                <label class="label" for="new-semester">Semester</label>
                <select class="input" id="new-semester" name="semester">
                    <option value="1" @selected((int) old('semester', $suggested['semester']) === 1)>1st (January–June)</option>
                    <option value="2" @selected((int) old('semester', $suggested['semester']) === 2)>2nd (July–December)</option>
                </select>
            </div>
            <div class="lg:col-span-2">
                <label class="label" for="new-template">Contract template</label>
                <select class="input" id="new-template" name="template_id">
                    @foreach ($templates as $template)
                        <option value="{{ $template->id }}" @selected((int) old('template_id', $defaults->template_id ?? null) === $template->id)>{{ $template->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="label" for="new-premium">Premium (%)</label>
                <input class="input" id="new-premium" name="premium_percent" type="number" min="0" max="100" value="{{ old('premium_percent', $defaults->premium_percent) }}" />
            </div>
            <div class="lg:col-span-6">
                <label class="label" for="new-wage-order">Wage order reference</label>
                <input class="input" id="new-wage-order" name="wage_order" maxlength="255" value="{{ old('wage_order', $defaults->wage_order) }}" />
                <p class="field-help">Filled in from the last semester (or Officials and wages). The dates are set to the semester's usual months; change them on the semester page if needed.</p>
            </div>
            <div class="lg:col-span-6">
                <button class="btn-primary"><x-icon name="plus" /> Open semester</button>
            </div>
        </form>
    </details>

    @forelse ($years as $year => $semesters)
        <section class="mb-6" aria-labelledby="year-{{ $year }}">
            <h2 id="year-{{ $year }}" class="mb-3 text-sm font-semibold text-fg-2">{{ $year }}</h2>
            <div class="grid gap-4 md:grid-cols-2">
                @foreach ($semesters->sortBy('semester') as $semester)
                    <a href="{{ route('contracts.semesters.show', $semester) }}" class="card block p-4 transition-colors hover:border-primary">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <p class="font-semibold">{{ $semester->label }}</p>
                                <p class="text-xs text-muted">{{ HrDate::format($semester->term_start) }} – {{ HrDate::format($semester->term_end) }}</p>
                            </div>
                            <span class="{{ $semester->isClosed() ? 'badge-neutral' : 'badge-success' }}">{{ $semester->isClosed() ? 'Closed' : 'Open' }}</span>
                        </div>
                        <dl class="mt-4 grid grid-cols-3 gap-2 text-center">
                            <div class="rounded-lg bg-surface-2 p-2">
                                <dt class="text-[11px] text-muted">Valid</dt>
                                <dd class="text-lg font-semibold tabular">{{ number_format($semester->valid_count) }}</dd>
                            </div>
                            <div class="rounded-lg bg-surface-2 p-2">
                                <dt class="text-[11px] text-muted">Voided</dt>
                                <dd class="text-lg font-semibold tabular">{{ number_format($semester->void_count) }}</dd>
                            </div>
                            <div @class(['rounded-lg p-2', 'bg-warning-soft text-warning' => ($missing[$semester->id] ?? 0) > 0, 'bg-surface-2' => ! (($missing[$semester->id] ?? 0) > 0)])>
                                <dt class="text-[11px]">Not yet contracted</dt>
                                <dd class="text-lg font-semibold tabular">{{ $missing[$semester->id] === null ? '—' : number_format($missing[$semester->id]) }}</dd>
                            </div>
                        </dl>
                    </a>
                @endforeach
            </div>
        </section>
    @empty
        <div class="card"><x-empty-state title="No semesters yet" text="Open the first semester above, then issue its contracts." /></div>
    @endforelse
</x-layouts.app>
