<?php

namespace App\Http\Controllers;

use App\Enums\ContractStatus;
use App\Http\Controllers\Concerns\RespondsToForms;
use App\Models\Branch;
use App\Models\Contract;
use App\Models\ContractScope;
use App\Models\ContractSemester;
use App\Models\ContractSetting;
use App\Models\ContractTemplate;
use App\Services\ContractService;
use App\Services\PdfRenderer;
use App\Support\HrDate;
use App\Support\PageSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * COS contracts by semester: open a semester, issue its contracts (renewing everyone not yet under
 * contract), print them all, and close it as a read-only archive.
 */
class ContractSemesterController extends Controller
{
    use RespondsToForms;

    private const PER_PAGE = 50;

    /** The most contracts in one printable PDF; more come in parts. */
    private const PER_PDF = 100;

    public function __construct(private readonly ContractService $contracts) {}

    public function index(): View
    {
        Gate::authorize('viewAny', ContractSemester::class);

        $semesters = ContractSemester::query()
            ->withCount([
                'contracts as valid_count' => fn (Builder $query) => $query->where('status', ContractStatus::Valid->value),
                'contracts as void_count' => fn (Builder $query) => $query->where('status', ContractStatus::Void->value),
            ])
            ->orderByDesc('year')
            ->orderByDesc('semester')
            ->get();

        $today = Carbon::parse(HrDate::today());
        $next = $semesters->first();
        $suggested = $next
            ? ['year' => $next->semester === 1 ? $next->year : $next->year + 1, 'semester' => $next->semester === 1 ? 2 : 1]
            : ['year' => $today->year, 'semester' => $today->month <= 6 ? 1 : 2];

        return view('contracts.semesters.index', [
            'years' => $semesters->groupBy('year'),
            'missing' => $semesters->mapWithKeys(fn (ContractSemester $semester): array => [$semester->id => $semester->isClosed() ? null : count($this->contracts->candidates($semester->term_start->toDateString(), $semester->term_end->toDateString()))]),
            'suggested' => $suggested,
            'templates' => ContractTemplate::query()->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'defaults' => $next ?? ContractSetting::current(),
            'today' => HrDate::today(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ContractSemester::class);

        $year = (int) $request->input('year');
        $number = (int) $request->input('semester');

        if ($year < 2000 || $year > 2100 || ! in_array($number, [1, 2], true)) {
            return $this->refused('Choose the year and the semester.');
        }

        if (ContractSemester::query()->where('year', $year)->where('semester', $number)->exists()) {
            return $this->refused(($number === 1 ? '1st' : '2nd')." Semester {$year} is already open. Open it from the list.");
        }

        $attributes = [...ContractSemester::defaultsFor($year, $number), ...$this->details($request)];

        if (is_string($attributes['error'] ?? null)) {
            return $this->refused($attributes['error']);
        }

        $semester = ContractSemester::query()->create($attributes);

        return $this->flash(redirect()->route('contracts.semesters.show', $semester), "{$semester->label} is open. Issue its contracts from “Not yet contracted”.");
    }

    public function show(Request $request, ContractSemester $semester): View
    {
        Gate::authorize('view', $semester);

        $tab = in_array($request->query('tab'), ['contracts', 'missing'], true) ? $request->query('tab') : 'contracts';
        $search = mb_substr(trim((string) $request->query('q')), 0, 100);
        $branch = (int) $request->query('branch') ?: null;
        $scopeId = (int) $request->query('scope') ?: null;
        $status = ContractStatus::tryFrom((string) $request->query('status'));
        $start = $semester->term_start->toDateString();
        $end = $semester->term_end->toDateString();
        $missing = $semester->isClosed() ? [] : $this->contracts->candidates($start, $end);

        return view('contracts.semesters.show', [
            'semester' => $semester->load(['template', 'closedBy']),
            'tab' => $tab,
            'search' => $search,
            'branch' => $branch,
            'status' => $status,
            'filtered' => $search !== '' || $branch !== null || $status !== null || $scopeId !== null,
            'scopeId' => $scopeId,
            'scopes' => ContractScope::query()->orderBy('name')->get(['id', 'name']),
            'contracts' => $this->filtered($semester, $search, $branch, $status, $scopeId)->with('employee.station')->orderBy('employee_name')->paginate(PageSize::resolve($request, self::PER_PAGE))->withQueryString(),
            'counts' => ['valid' => $semester->contracts()->where('status', ContractStatus::Valid->value)->count(), 'void' => $semester->contracts()->where('status', ContractStatus::Void->value)->count()],
            'missing' => collect($missing)->when($branch, fn ($people) => $people->where('station_id', $branch))->when($search !== '', fn ($people) => $people->filter(fn ($person): bool => str_contains(mb_strtolower($person->full_name), mb_strtolower($search))))->values(),
            'missingTotal' => count($missing),
            'branches' => Branch::query()->orderBy('name')->get(['id', 'name']),
            'templates' => ContractTemplate::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'active']),
            'maxPrint' => self::PER_PDF,
        ]);
    }

    public function update(Request $request, ContractSemester $semester): RedirectResponse
    {
        Gate::authorize('update', $semester);

        if ($semester->isClosed()) {
            return $this->refused("{$semester->label} is closed. Reopen it to change it.");
        }

        $details = $this->details($request, true);

        if (is_string($details['error'] ?? null)) {
            return $this->refused($details['error']);
        }

        $outside = $semester->contracts()->where('status', ContractStatus::Valid->value)->where(fn (Builder $query) => $query->where('term_start', '<', $details['term_start'])->orWhere('term_end', '>', $details['term_end']))->count();

        if ($outside > 0) {
            return $this->refused("{$outside} valid contract(s) of this semester fall outside those dates. Keep dates that cover them.");
        }

        $semester->update($details);

        return $this->flash(redirect()->route('contracts.semesters.show', $semester), "{$semester->label} was updated. Contracts already issued keep their own terms.");
    }

    public function close(ContractSemester $semester): RedirectResponse
    {
        Gate::authorize('update', $semester);

        $semester->forceFill(['status' => ContractSemester::CLOSED, 'closed_at' => now(), 'closed_by' => auth()->id()])->save();

        return $this->flash(redirect()->route('contracts.semesters.show', $semester), "{$semester->label} is closed. Its contracts stay searchable and printable, but no contract can be issued or voided in it.");
    }

    public function reopen(ContractSemester $semester): RedirectResponse
    {
        Gate::authorize('reopen', $semester);

        $semester->forceFill(['status' => ContractSemester::OPEN, 'closed_at' => null, 'closed_by' => null])->save();

        return $this->flash(redirect()->route('contracts.semesters.show', $semester), "{$semester->label} is open again.");
    }

    public function destroy(ContractSemester $semester): RedirectResponse
    {
        Gate::authorize('delete', $semester);

        if ($blocker = $semester->deleteBlocker()) {
            return $this->flash(redirect()->route('contracts.semesters.show', $semester), $blocker, 'error');
        }

        $semester->delete();

        return $this->flash(redirect()->route('contracts.semesters.index'), "{$semester->label} was removed.");
    }

    /**
     * Every contract shown on the semester page (or the ticked ones), one per page, ready to print or
     * save as a single PDF from the browser. Valid contracts only, unless void ones are asked for.
     */
    public function print(Request $request, ContractSemester $semester, PdfRenderer $pdf): View|RedirectResponse|Response
    {
        Gate::authorize('view', $semester);

        $ids = array_filter(array_map('intval', (array) $request->input('ids')));
        $status = $request->query('status') === 'all' ? null : ($request->query('status') === 'Void' ? ContractStatus::Void : ContractStatus::Valid);
        $query = $ids !== []
            ? $semester->contracts()->whereIn('id', $ids)
            : $this->filtered($semester, mb_substr(trim((string) $request->query('q')), 0, 100), (int) $request->query('branch') ?: null, $status, (int) $request->query('scope') ?: null);
        $total = (clone $query)->count();

        if ($total === 0) {
            return $this->flash(redirect()->route('contracts.semesters.show', $semester), 'There are no contracts to print with these filters.', 'error');
        }

        $parts = (int) ceil($total / self::PER_PDF);
        $part = (int) $request->query('part');

        // A large selection comes in parts, so each PDF is made in well under a minute.
        if ($parts > 1 && ($part < 1 || $part > $parts)) {
            return view('contracts.semesters.print', [
                'semester' => $semester,
                'total' => $total,
                'parts' => collect(range(1, $parts))->map(fn (int $number): array => [
                    'number' => $number,
                    'from' => ($number - 1) * self::PER_PDF + 1,
                    'to' => min($number * self::PER_PDF, $total),
                    'url' => $request->fullUrlWithQuery(['part' => $number]),
                ]),
            ]);
        }

        $contracts = $query->orderBy('employee_name')->orderBy('id')->skip((max($part, 1) - 1) * self::PER_PDF)->take(self::PER_PDF)->get();
        $name = str_replace(' ', '-', strtolower($semester->label)).($parts > 1 ? '-part-'.max($part, 1) : '').'.pdf';

        return response($pdf->contracts($contracts, $semester->label.' — '.$contracts->count().' contract(s)'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return Builder<Contract>
     */
    private function filtered(ContractSemester $semester, string $search, ?int $branch, ?ContractStatus $status, ?int $scopeId = null): Builder
    {
        return Contract::query()
            ->where('semester_id', $semester->id)
            ->when($scopeId, fn (Builder $query) => $query->where('contract_scope_id', $scopeId))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $any) => $any->where('control_number', 'like', $like)->orWhere('employee_name', 'like', $like)->orWhere('position', 'like', $like)->orWhere('office', 'like', $like));
            })
            ->when($branch, fn (Builder $query) => $query->whereHas('employee', fn (Builder $employee) => $employee->where('station_id', $branch)))
            ->when($status, fn (Builder $query) => $query->where('status', $status->value));
    }

    /**
     * The editable details of a semester, or ['error' => message].
     *
     * @return array<string, mixed>
     */
    private function details(Request $request, bool $withDates = false): array
    {
        $details = [
            'template_id' => ContractTemplate::query()->whereKey((int) $request->input('template_id'))->value('id'),
            'wage_order' => mb_substr(trim((string) $request->input('wage_order')), 0, 255) ?: null,
            'premium_percent' => $request->filled('premium_percent') ? (int) $request->input('premium_percent') : null,
            'notes' => mb_substr(trim((string) $request->input('notes')), 0, 2000) ?: null,
        ];

        if ($details['premium_percent'] !== null && ($details['premium_percent'] < 0 || $details['premium_percent'] > 100)) {
            return ['error' => 'The premium must be from 0 to 100 percent.'];
        }

        if ($withDates) {
            $start = (string) $request->input('term_start');
            $end = (string) $request->input('term_end');

            if (! HrDate::isValid($start) || ! HrDate::isValid($end) || $end < $start) {
                return ['error' => 'Enter a valid start and end date for the semester.'];
            }

            $details += ['term_start' => $start, 'term_end' => $end];
        }

        return $details;
    }
}
