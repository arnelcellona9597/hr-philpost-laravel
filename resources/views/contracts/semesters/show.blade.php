@php
    use App\Support\HrDate;

    $closed = $semester->isClosed();
    $filters = array_filter(['q' => $search, 'branch' => $branch, 'scope' => $scopeId, 'status' => $status?->value], fn ($value) => $value !== null && $value !== '');
    $printFilters = array_filter(['q' => $search, 'branch' => $branch, 'scope' => $scopeId, 'status' => $status?->value ?? 'Valid'], fn ($value) => $value !== null && $value !== '');
@endphp

<x-layouts.app :title="$semester->label" :heading="'Contracts — '.$semester->label" :back="['href' => route('contracts.semesters.index'), 'label' => 'Semesters']" :description="HrDate::format($semester->term_start).' – '.HrDate::format($semester->term_end).($semester->template ? ' · '.$semester->template->name : '').($semester->wage_order ? ' · '.$semester->wage_order : '')">
    <x-slot:actions>
        <span class="{{ $closed ? 'badge-neutral' : 'badge-success' }}">{{ $closed ? 'Closed' : 'Open' }}</span>
        @unless ($closed)
            <a class="btn-primary" href="{{ route('contracts.create', ['semester' => $semester->id]) }}"><x-icon name="plus" /> Issue contracts</a>
        @endunless
        <a class="btn-secondary" href="{{ route('contracts.semesters.print', [$semester, ...$printFilters]) }}" target="_blank" rel="noopener"><x-icon name="printer" /> Print {{ $filters ? 'these' : 'all' }}</a>
    </x-slot:actions>

    @if ($errors->has('form'))
        <div class="mb-4 rounded-lg bg-danger-soft px-4 py-3 text-sm text-danger" role="alert">{{ $errors->first('form') }}</div>
    @endif

    @if ($closed)
        <p class="mb-4 rounded-lg bg-surface-2 px-4 py-3 text-sm text-fg-2">
            Closed {{ $semester->closed_at ? HrDate::format($semester->closed_at) : '' }}{{ $semester->closedBy ? ' by '.$semester->closedBy->name : '' }}. This semester is a read-only archive: its contracts can be searched, opened and printed, but none can be issued or voided.
        </p>
    @endif

    <div class="mb-4 grid gap-3 sm:grid-cols-3">
        <div class="card p-4"><p class="text-xs text-muted">Valid contracts</p><p class="text-2xl font-semibold tabular">{{ number_format($counts['valid']) }}</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Voided</p><p class="text-2xl font-semibold tabular">{{ number_format($counts['void']) }}</p></div>
        <div @class(['card p-4', 'border-warning' => $missingTotal > 0])><p class="text-xs text-muted">Active COS not yet contracted</p><p class="text-2xl font-semibold tabular">{{ $closed ? '—' : number_format($missingTotal) }}</p></div>
    </div>

    <nav class="mb-4 flex gap-1 border-b border-line" aria-label="Semester views">
        <a @class(['-mb-px border-b-2 px-4 py-2 text-sm font-medium', 'border-primary text-primary-ink' => $tab === 'contracts', 'border-transparent text-muted hover:text-fg' => $tab !== 'contracts']) href="{{ route('contracts.semesters.show', [$semester, ...$filters]) }}">Contracts ({{ number_format($counts['valid'] + $counts['void']) }})</a>
        @unless ($closed)
            <a @class(['-mb-px border-b-2 px-4 py-2 text-sm font-medium', 'border-primary text-primary-ink' => $tab === 'missing', 'border-transparent text-muted hover:text-fg' => $tab !== 'missing']) href="{{ route('contracts.semesters.show', [$semester, 'tab' => 'missing', ...$filters]) }}">Not yet contracted ({{ number_format($missingTotal) }})</a>
        @endunless
        <a class="-mb-px border-b-2 border-transparent px-4 py-2 text-sm font-medium text-muted hover:text-fg" href="#semester-settings">Semester details</a>
    </nav>

    <form method="get" class="card mb-4 flex flex-wrap items-end gap-3 p-4">
        <input type="hidden" name="tab" value="{{ $tab }}" />
        <div class="min-w-56 flex-1">
            <label class="label" for="q">Find</label>
            <input class="input" id="q" name="q" type="search" value="{{ $search }}" placeholder="{{ $tab === 'missing' ? 'Worker name' : 'Name, number, position or office' }}" />
        </div>
        <div>
            <label class="label" for="branch">Branch</label>
            <select class="input" id="branch" name="branch">
                <option value="">All branches</option>
                @foreach ($branches as $option)
                    <option value="{{ $option->id }}" @selected($option->id === $branch)>{{ $option->name }}</option>
                @endforeach
            </select>
        </div>
        @if ($tab === 'contracts')
            <div>
                <label class="label" for="scope">Scope of service</label>
                <select class="input max-w-64" id="scope" name="scope">
                    <option value="">All scopes</option>
                    @foreach ($scopes as $option)
                        <option value="{{ $option->id }}" @selected($option->id === $scopeId)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="label" for="status">Status</label>
                <select class="input" id="status" name="status">
                    <option value="">Any</option>
                    @foreach (['Valid', 'Void'] as $option)
                        <option @selected($option === $status?->value)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        <button class="btn-secondary"><x-icon name="filter" /> Show</button>
        @if ($filtered)
            <a class="btn-ghost" href="{{ route('contracts.semesters.show', [$semester, 'tab' => $tab]) }}">Clear</a>
        @endif
    </form>

    @if ($tab === 'missing')
        <section class="card overflow-hidden">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line p-4">
                <p class="text-sm text-fg-2">Active COS workers with no valid contract between {{ HrDate::format($semester->term_start) }} and {{ HrDate::format($semester->term_end) }}. Issuing prefills each from their last contract and pay history.</p>
                <a class="btn-primary btn-sm" href="{{ route('contracts.create', ['semester' => $semester->id]) }}"><x-icon name="plus" class="size-3.5" /> Issue for these workers</a>
            </header>
            @if ($missing->isEmpty())
                <x-empty-state title="Everyone is under contract" text="Every active COS worker has a valid contract this semester." />
            @else
                <div class="overflow-x-auto">
                    <table class="table">
                        <thead><tr><th>Worker</th><th>Position</th><th>Branch</th><th><span class="sr-only">Issue</span></th></tr></thead>
                        <tbody>
                            @foreach ($missing as $person)
                                <tr>
                                    <td class="font-medium"><a class="hover:text-primary-ink" href="{{ route('employees.show', $person) }}">{{ $person->full_name }}</a></td>
                                    <td class="text-fg-2">{{ $person->position }}</td>
                                    <td class="text-fg-2">{{ $person->station?->name }}</td>
                                    <td class="text-right"><a class="btn-ghost btn-sm" href="{{ route('contracts.create', ['semester' => $semester->id, 'employee' => $person->id]) }}">Issue</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @else
        <form method="get" action="{{ route('contracts.semesters.print', $semester) }}" target="_blank" class="card overflow-hidden">
            @if ($contracts->isEmpty())
                <x-empty-state :title="$filtered ? 'No contracts match.' : 'No contracts in this semester yet.'" :text="$closed ? 'This semester is closed.' : 'Issue them from “Not yet contracted”.'" />
            @else
                <div class="overflow-x-auto">
                    <table class="table">
                        <thead>
                            <tr>
                                <th class="w-8"><span class="sr-only">Select</span></th>
                                <th>Contract No.</th>
                                <th>Worker</th>
                                <th class="hidden lg:table-cell">Position</th>
                                <th class="hidden md:table-cell">Branch</th>
                                <th>Term</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($contracts as $contract)
                                <tr>
                                    <td><input type="checkbox" name="ids[]" value="{{ $contract->id }}" class="size-4" aria-label="Select {{ $contract->control_number }}" /></td>
                                    <td class="whitespace-nowrap font-medium tabular"><a class="text-primary-ink hover:underline" href="{{ route('contracts.show', $contract) }}">{{ $contract->control_number }}</a></td>
                                    <td>{{ $contract->employee_name }}<span class="block text-xs text-muted">{{ $contract->office }}</span></td>
                                    <td class="hidden text-fg-2 lg:table-cell">{{ $contract->position }}</td>
                                    <td class="hidden text-fg-2 md:table-cell">{{ $contract->employee?->station?->name }}</td>
                                    <td class="whitespace-nowrap text-fg-2 tabular">{{ HrDate::format($contract->term_start) }} – {{ HrDate::format($contract->term_end) }}</td>
                                    <td><span class="{{ $contract->isVoid() ? 'badge-danger' : 'badge-success' }}">{{ $contract->status->value }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="flex flex-wrap items-center gap-3 border-t border-line p-4">
                    <span class="text-xs text-muted">Tick contracts to print only those, or use “Print {{ $filters ? 'these' : 'all' }}” above for every valid contract shown. They open as one PDF ready to print (in parts of {{ $maxPrint }} for a large semester).</span>
                    <button class="btn-secondary btn-sm"><x-icon name="printer" class="size-3.5" /> Print ticked</button>
                </div>
                <x-pagination :paginator="$contracts" />
            @endif
        </form>
    @endif

    <section id="semester-settings" class="card mt-6 p-5" aria-labelledby="settings-heading">
        <h2 id="settings-heading" class="font-semibold">Semester details</h2>
        <p class="mt-1 text-sm text-muted">The defaults new contracts in this semester start from. Contracts already issued keep their own terms.</p>
        <form method="post" action="{{ route('contracts.semesters.update', $semester) }}" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @csrf
            @method('PUT')
            <div>
                <label class="label" for="term_start">Starts</label>
                <input class="input" id="term_start" name="term_start" type="date" required value="{{ old('term_start', $semester->term_start->toDateString()) }}" @disabled($closed) />
            </div>
            <div>
                <label class="label" for="term_end">Ends</label>
                <input class="input" id="term_end" name="term_end" type="date" required value="{{ old('term_end', $semester->term_end->toDateString()) }}" @disabled($closed) />
            </div>
            <div>
                <label class="label" for="template_id">Template</label>
                <select class="input" id="template_id" name="template_id" @disabled($closed)>
                    <option value="">—</option>
                    @foreach ($templates as $template)
                        <option value="{{ $template->id }}" @selected($template->id === $semester->template_id)>{{ $template->name }}{{ $template->active ? '' : ' (inactive)' }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="label" for="premium_percent">Premium (%)</label>
                <input class="input" id="premium_percent" name="premium_percent" type="number" min="0" max="100" value="{{ old('premium_percent', $semester->premium_percent) }}" @disabled($closed) />
            </div>
            <div class="lg:col-span-2">
                <label class="label" for="wage_order">Wage order reference</label>
                <input class="input" id="wage_order" name="wage_order" maxlength="255" value="{{ old('wage_order', $semester->wage_order) }}" @disabled($closed) />
            </div>
            <div class="lg:col-span-2">
                <label class="label" for="notes">Notes</label>
                <input class="input" id="notes" name="notes" maxlength="2000" value="{{ old('notes', $semester->notes) }}" @disabled($closed) />
            </div>
            @unless ($closed)
                <div class="lg:col-span-4"><button class="btn-secondary">Save details</button></div>
            @endunless
        </form>

        <div class="mt-6 flex flex-wrap items-center gap-3 border-t border-line pt-4">
            @if ($closed)
                @can('reopen', $semester)
                    <form method="post" action="{{ route('contracts.semesters.reopen', $semester) }}" data-confirm="Reopen {{ $semester->label }}? Contracts can then be issued and voided in it again.">
                        @csrf
                        <button class="btn-secondary">Reopen semester</button>
                    </form>
                @else
                    <p class="text-sm text-muted">Only a System Admin can reopen a closed semester.</p>
                @endcan
            @else
                <form method="post" action="{{ route('contracts.semesters.close', $semester) }}" data-confirm="Close {{ $semester->label }}? It becomes a read-only archive: no contract can be issued or voided in it until a System Admin reopens it.">
                    @csrf
                    <button class="btn-secondary"><x-icon name="check" /> Close semester</button>
                </form>
                <p class="text-xs text-muted">Close it once every contract is signed and filed.</p>
            @endif
            @can('delete', $semester)
                @if ($counts['valid'] + $counts['void'] === 0)
                    <form method="post" action="{{ route('contracts.semesters.destroy', $semester) }}" class="ml-auto" data-confirm="Remove {{ $semester->label }}? It has no contracts.">
                        @csrf
                        @method('DELETE')
                        <button class="btn-ghost text-danger"><x-icon name="trash" /> Remove</button>
                    </form>
                @endif
            @endcan
        </div>
    </section>
</x-layouts.app>
