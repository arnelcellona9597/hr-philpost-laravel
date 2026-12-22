<?php

namespace App\Http\Controllers;

use App\Enums\ContractStatus;
use App\Exceptions\UserFacingException;
use App\Http\Controllers\Concerns\RespondsToForms;
use App\Models\Contract;
use App\Models\ContractScope;
use App\Models\ContractSemester;
use App\Models\ContractSetting;
use App\Models\ContractTemplate;
use App\Models\Employee;
use App\Services\ContractService;
use App\Services\ContractWordExporter;
use App\Services\PdfRenderer;
use App\Support\CertificateRenderer;
use App\Support\HrDate;
use App\Support\Names;
use App\Support\PageSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class ContractController extends Controller
{
    use RespondsToForms;

    private const PER_PAGE = 25;

    private const MAX_ZIP = 100;

    /** How long a review waits to be confirmed. */
    private const DRAFT_HOURS = 8;

    /** The most contracts in one printable PDF. */
    private const MAX_BATCH_PDF = 100;

    private const ENDING_SOON_DAYS = 30;

    public function __construct(private readonly ContractService $contracts) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Contract::class);

        $search = mb_substr(trim((string) $request->query('q')), 0, 100);
        $templateId = (int) $request->query('template') ?: null;
        $scopeId = (int) $request->query('scope') ?: null;
        $status = ContractStatus::tryFrom((string) $request->query('status'));
        $ending = $request->boolean('ending');
        $year = (int) $request->query('year') ?: null;
        $semesterNumber = in_array((int) $request->query('semester'), [1, 2], true) ? (int) $request->query('semester') : null;
        $today = HrDate::today();
        $soon = HrDate::addDays($today, self::ENDING_SOON_DAYS);
        $endingSoon = fn (): Builder => Contract::query()->where('status', ContractStatus::Valid->value)->whereBetween('term_end', [$today, $soon]);

        $contracts = Contract::query()
            ->with('semester')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';

                $query->where(fn (Builder $any) => $any->where('control_number', 'like', $like)->orWhere('employee_name', 'like', $like)->orWhere('position', 'like', $like)->orWhere('office', 'like', $like));
            })
            ->when($templateId, fn (Builder $query) => $query->where('template_id', $templateId))
            ->when($scopeId, fn (Builder $query) => $query->where('contract_scope_id', $scopeId))
            ->when($status, fn (Builder $query) => $query->where('status', $status->value))
            ->when($year || $semesterNumber, fn (Builder $query) => $query->whereHas('semester', fn (Builder $semester) => $semester->when($year, fn (Builder $q) => $q->where('year', $year))->when($semesterNumber, fn (Builder $q) => $q->where('semester', $semesterNumber))))
            ->when($ending, fn (Builder $query) => $query->where('status', ContractStatus::Valid->value)->whereBetween('term_end', [$today, $soon]))
            ->orderByDesc('term_start')
            ->orderByDesc('id')
            ->paginate(PageSize::resolve($request, self::PER_PAGE))
            ->withQueryString();

        return view('contracts.index', [
            'contracts' => $contracts,
            'templates' => ContractTemplate::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'search' => $search,
            'templateId' => $templateId,
            'status' => $status,
            'ending' => $ending,
            'endingCount' => $endingSoon()->count(),
            'today' => $today,
            'soon' => $soon,
            'filtered' => $search !== '' || $templateId !== null || $scopeId !== null || $status !== null || $ending || $year !== null || $semesterNumber !== null,
            'scopeId' => $scopeId,
            'scopes' => ContractScope::query()->orderBy('name')->get(['id', 'name']),
            'year' => $year,
            'semesterNumber' => $semesterNumber,
            'years' => ContractSemester::query()->distinct()->orderByDesc('year')->pluck('year'),
            'maxZip' => self::MAX_ZIP,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Contract::class);

        $templates = ContractTemplate::query()->where('active', true)->orderBy('sort_order')->orderBy('name')->get();
        $settings = ContractSetting::current();
        $semester = ContractSemester::query()->find((int) old('semester', $request->query('semester')));

        if ($semester?->isClosed()) {
            $semester = null;
        }

        if ($semester !== null) {
            // Shown as the semester's defaults on this page only; the saved settings are untouched.
            $settings = (clone $settings)->forceFill([
                'wage_order' => $semester->wage_order ?? $settings->wage_order,
                'premium_percent' => $semester->premium_percent ?? $settings->premium_percent,
            ]);
        }

        $start = (string) old('term_start', $request->query('term_start', $semester?->term_start?->toDateString()));
        $end = (string) old('term_end', $request->query('term_end', $semester?->term_end?->toDateString()));
        // Choosing another semester brings its dates, unless the dates given already fit inside it.
        if ($semester !== null && ! (HrDate::isValid($start) && HrDate::isValid($end) && $semester->covers($start, $end))) {
            [$start, $end] = [$semester->term_start->toDateString(), $semester->term_end->toDateString()];
        }

        $ready = HrDate::isValid($start) && HrDate::isValid($end) && $end >= $start;
        $chosen = Employee::query()->with('station')->find((int) $request->query('employee'));
        $people = $ready ? $this->contracts->candidates($start, $end) : ($chosen === null ? [] : [$chosen]);
        $draft = $request->filled('draft') ? $this->draft($request, (string) $request->query('draft')) : null;
        $fromDraft = collect($draft['grid'] ?? [])->keyBy(fn (array $row): int => (int) ($row['employee'] ?? 0))->all();

        if ($draft !== null) {
            // Workers in the draft who are not in this list (picked one by one) stay in it.
            $listed = array_map(fn (Employee $employee): int => $employee->id, $people);
            $people = [...$people, ...Employee::query()->with('station')->whereIn('id', array_diff(array_keys($fromDraft), $listed))->get()->all()];
            $request->session()->flashInput(['issued_date' => $draft['shared']['issued_date'], ...array_intersect_key($draft['shared'], array_flip(['premium_percent', 'second_wage', 'second_wage_from', 'wage_order', 'scope']))]);
        }
        $scopeFilter = ContractScope::query()->where('active', true)->find((int) $request->query('scope'));

        if ($scopeFilter !== null) {
            $people = array_values(array_filter($people, fn (Employee $employee): bool => $this->contracts->belongsToScope($employee, $scopeFilter)));
        }

        if ($chosen !== null && ! collect($people)->contains('id', $chosen->id)) {
            $people[] = $chosen;
        }

        return view('contracts.create', [
            'templates' => $templates,
            'templateId' => (int) old('template', $request->query('template')) ?: ($templates->firstWhere('id', $semester?->template_id)?->id ?? $templates->first()?->id),
            'semester' => $semester,
            'openSemesters' => ContractSemester::query()->where('status', ContractSemester::OPEN)->orderByDesc('year')->orderByDesc('semester')->get(),
            'termStart' => $start,
            'termEnd' => $end,
            'issuedDate' => old('issued_date', HrDate::today()),
            'settings' => $settings,
            'scopes' => ContractScope::query()->where('active', true)->orderBy('name')->get(),
            'wageRates' => $this->contracts->wageRates(HrDate::isValid($start) ? $start : HrDate::today(), HrDate::isValid($end) ? $end : null),
            'ready' => $ready,
            'tooMany' => count($people) > ContractService::MAX_BULK,
            'scopeFilter' => $scopeFilter,
            'draftToken' => $draft !== null ? $request->query('draft') : null,
            'rows' => array_map(function (Employee $employee) use ($settings, $start, $end, $scopeFilter, $chosen, $fromDraft, $draft): array {
                $row = ['employee' => $employee, ...$this->contracts->defaults($employee, $settings, $start, $end), ...($scopeFilter ? ['scope' => $scopeFilter->id] : []), 'checked' => $chosen === null || $employee->id === $chosen->id];

                if ($draft === null) {
                    return $row;
                }

                // Back from a review: the draft's ticks and the values typed for each worker.
                $typed = $fromDraft[$employee->id] ?? null;

                return $typed === null ? [...$row, 'checked' => false] : [...$row, ...array_map(fn (mixed $value): string => (string) $value, array_intersect_key($typed, array_flip(['position', 'office', 'place_of_service', 'address', 'daily_wage', 'wage_order', 'second_wage', 'second_wage_from']))), 'scope' => (int) ($typed['scope'] ?? 0) ?: $row['scope'], 'checked' => true, 'wage_source' => 'As in your review'];
            }, array_slice($people, 0, ContractService::MAX_BULK)),
            'officialsMissing' => collect(array_keys(ContractSetting::OFFICIALS))->filter(fn (string $key): bool => trim((string) $settings->{"{$key}_name"}) === '')->isNotEmpty(),
        ]);
    }

    /**
     * Issue the ticked rows of the grid. The rows travel as one JSON field because a long list has more inputs than PHP accepts.
     */
    /**
     * The ticked rows of the issue grid go to a review first: nothing is issued and no number is taken until
     * the review is confirmed. The rows travel as one JSON field because a long list has more inputs than PHP accepts.
     */
    public function prepareReview(Request $request): RedirectResponse
    {
        Gate::authorize('create', Contract::class);

        $grid = json_decode((string) $request->input('grid'), true);

        if (! is_array($grid) || ! array_is_list($grid)) {
            return $this->refused('The list could not be read. Reload the page and try again.');
        }

        $selected = array_values(array_filter($grid, fn (mixed $row): bool => is_array($row) && ($row['selected'] ?? false)));

        if ($selected === []) {
            return $this->refused('Tick at least one worker.');
        }

        $draft = [
            'user' => $request->user()->id,
            'template' => $request->integer('template') ?: null,
            'semester' => $request->integer('semester') ?: null,
            'scope_filter' => $request->integer('scope_filter') ?: null,
            'term_start' => (string) $request->input('term_start'),
            'term_end' => (string) $request->input('term_end'),
            'shared' => [
                'issued_date' => (string) $request->input('issued_date'),
                'premium_percent' => (string) $request->input('premium_percent', ContractSetting::current()->premium_percent),
                'second_wage' => (string) $request->input('second_wage'),
                'second_wage_from' => (string) $request->input('second_wage_from'),
                'wage_order' => (string) $request->input('wage_order'),
                'scope' => (string) $request->input('scope'),
            ],
            'grid' => array_map(fn (array $row): array => array_intersect_key($row, array_flip(['employee', 'position', 'office', 'place_of_service', 'address', 'daily_wage', 'wage_order', 'second_wage', 'second_wage_from', 'scope'])), $selected),
        ];

        $token = Str::random(32);
        Cache::put($this->draftKey($token), $draft, now()->addHours(self::DRAFT_HOURS));

        return redirect()->route('contracts.review', $token);
    }

    /**
     * Every contract of the draft with the details that will be printed, checked again each time the page opens.
     */
    public function review(Request $request, string $token): View|RedirectResponse
    {
        Gate::authorize('create', Contract::class);

        $draft = $this->draft($request, $token);

        if ($draft === null) {
            return $this->flash(redirect()->route('contracts.create'), 'This review has expired or was already issued. Choose the workers again.', 'error');
        }

        try {
            $results = $this->contracts->review($draft['template'], $this->draftRows($draft), $draft['shared']['issued_date'], $this->draftSemester($draft));
        } catch (UserFacingException $exception) {
            return $this->flash(redirect()->route('contracts.review.edit', $token), $exception->getMessage(), 'error');
        }

        $results = array_map(function (array $result): array {
            $employee = $result['employee'];
            $terms = $result['terms'];

            return [
                ...$result,
                'scope' => $terms && $terms['contract_scope_id'] ? ContractScope::query()->find($terms['contract_scope_id']) : null,
                'length' => $terms ? HrDate::formatSpan(HrDate::diff($terms['term_start'], HrDate::addDays($terms['term_end'], 1))) : '',
                'service' => $employee && $employee->date_hired && $terms ? HrDate::formatSpan(HrDate::lengthOfService($employee->date_hired->toDateString(), null, $terms['term_start'])) : '',
            ];
        }, $results);

        return view('contracts.review', [
            'token' => $token,
            'draft' => $draft,
            'results' => $results,
            'template' => ContractTemplate::query()->find($draft['template']),
            'semester' => $this->draftSemester($draft),
            'counts' => [
                'total' => count($results),
                'blocked' => count(array_filter($results, fn (array $r): bool => $r['errors'] !== [])),
                'warned' => count(array_filter($results, fn (array $r): bool => $r['errors'] === [] && $r['warnings'] !== [])),
                'ready' => count(array_filter($results, fn (array $r): bool => $r['errors'] === [] && $r['warnings'] === [])),
            ],
            'maxPdf' => self::MAX_BATCH_PDF,
        ]);
    }

    /**
     * Take one worker off the draft.
     */
    public function removeFromReview(Request $request, string $token): RedirectResponse
    {
        Gate::authorize('create', Contract::class);

        $draft = $this->draft($request, $token);

        if ($draft === null) {
            return $this->flash(redirect()->route('contracts.create'), 'This review has expired or was already issued. Choose the workers again.', 'error');
        }

        $index = $request->integer('index', -1);
        $name = Employee::query()->whereKey((int) ($draft['grid'][$index]['employee'] ?? 0))->value('full_name');
        unset($draft['grid'][$index]);
        $draft['grid'] = array_values($draft['grid']);

        if ($draft['grid'] === []) {
            Cache::forget($this->draftKey($token));

            return $this->flash(redirect()->to($this->editUrl($draft, null)), 'Everyone was removed from the review. Choose the workers again.');
        }

        Cache::put($this->draftKey($token), $draft, now()->addHours(self::DRAFT_HOURS));

        return $this->flash(redirect()->route('contracts.review', $token), ($name ? Names::title($name) : 'The worker').' was removed from this batch.');
    }

    /**
     * The draft contracts (one, or all that can be issued) as they will print, marked DRAFT and without a control number.
     */
    public function previewReview(Request $request, string $token, PdfRenderer $pdf): Response|RedirectResponse
    {
        Gate::authorize('create', Contract::class);

        $draft = $this->draft($request, $token);

        if ($draft === null) {
            return $this->flash(redirect()->route('contracts.create'), 'This review has expired or was already issued. Choose the workers again.', 'error');
        }

        try {
            $results = collect($this->contracts->review($draft['template'], $this->draftRows($draft), $draft['shared']['issued_date'], $this->draftSemester($draft)));
        } catch (UserFacingException $exception) {
            return $this->flash(redirect()->route('contracts.review', $token), $exception->getMessage(), 'error');
        }

        $results = $request->filled('index') ? $results->where('index', $request->integer('index')) : $results;
        $part = max(1, $request->integer('part', 1));
        $contracts = $results->pluck('contract')->filter()->values()->slice(($part - 1) * self::MAX_BATCH_PDF, self::MAX_BATCH_PDF)->values();

        if ($contracts->isEmpty()) {
            return $this->flash(redirect()->route('contracts.review', $token), 'There is nothing to preview: fix the contract details first.', 'error');
        }

        return response($pdf->contracts($contracts, 'DRAFT — '.$contracts->count().' contract(s)', 'DRAFT'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="draft-contracts.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Back to the issue grid with the draft's workers and details, to add, change or untick anyone.
     */
    public function editReview(Request $request, string $token): RedirectResponse
    {
        Gate::authorize('create', Contract::class);

        $draft = $this->draft($request, $token);

        return $draft === null
            ? $this->flash(redirect()->route('contracts.create'), 'This review has expired or was already issued. Choose the workers again.', 'error')
            : redirect()->to($this->editUrl($draft, $token));
    }

    /**
     * Issue the reviewed contracts. Only a confirmed review is issued, and only when no contract in it has an error.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Contract::class);

        $token = (string) $request->input('token');
        $draft = $this->draft($request, $token);

        if ($draft === null) {
            return $this->flash(redirect()->route('contracts.create'), 'This review has expired or was already issued. Choose the workers again.', 'error');
        }

        if (! $request->boolean('confirmed')) {
            return $this->flash(redirect()->route('contracts.review', $token), 'Tick that you have reviewed the contracts, then confirm.', 'error');
        }

        try {
            // Checked again: records may have changed since the review was opened.
            $blocked = array_filter($this->contracts->review($draft['template'], $this->draftRows($draft), $draft['shared']['issued_date'], $this->draftSemester($draft)), fn (array $result): bool => $result['errors'] !== []);

            if ($blocked !== []) {
                return $this->flash(redirect()->route('contracts.review', $token), 'Nothing was issued: '.count($blocked).' contract(s) still have errors.', 'error');
            }

            $issued = $this->contracts->issueMany($request->user(), $draft['template'], $this->draftRows($draft), $draft['shared']['issued_date'], $this->draftSemester($draft));
        } catch (UserFacingException $exception) {
            return $this->flash(redirect()->route('contracts.review', $token), "Nothing was issued:\n".$exception->getMessage(), 'error');
        }

        Cache::forget($this->draftKey($token));

        if (count($issued) === 1) {
            return $this->flash(redirect()->route('contracts.show', $issued[0]), "Contract {$issued[0]->control_number} issued. Print it or download the PDF or Word file.");
        }

        $after = redirect()->route('contracts.batch', ['ids' => implode(',', array_map(fn (Contract $contract): int => $contract->id, $issued))]);

        return $this->flash($after, count($issued).' contracts issued, '.$issued[0]->control_number.' to '.end($issued)->control_number.'.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function draft(Request $request, string $token): ?array
    {
        $draft = preg_match('/^[A-Za-z0-9]{32}$/', $token) ? Cache::get($this->draftKey($token)) : null;

        return is_array($draft) && ($draft['user'] ?? null) === $request->user()->id ? $draft : null;
    }

    private function draftKey(string $token): string
    {
        return 'contract-review:'.$token;
    }

    /**
     * The draft's rows as the contract service takes them: each worker's own values over the shared ones.
     *
     * @param  array<string, mixed>  $draft
     * @return list<array<string, mixed>>
     */
    private function draftRows(array $draft): array
    {
        $shared = [
            'term_start' => $draft['term_start'],
            'term_end' => $draft['term_end'],
            'second_wage' => $draft['shared']['second_wage'],
            'second_wage_from' => $draft['shared']['second_wage_from'],
            'wage_order' => $draft['shared']['wage_order'],
            'premium_percent' => $draft['shared']['premium_percent'],
        ];

        return array_map(fn (array $row): array => [
            ...$shared,
            ...array_intersect_key($row, array_flip(['employee', 'position', 'office', 'place_of_service', 'address', 'daily_wage'])),
            // The wage order of the row's region, when its wage was taken from one; otherwise the shared reference.
            ...(trim((string) ($row['wage_order'] ?? '')) !== '' ? ['wage_order' => $row['wage_order']] : []),
            // A worker's own second wage (a later tranche of their region's wage order) comes before the shared one.
            ...(trim((string) ($row['second_wage'] ?? '')) !== '' ? ['second_wage' => $row['second_wage'], 'second_wage_from' => $row['second_wage_from'] ?? ''] : []),
            'scope' => ($row['scope'] ?? '') ?: $draft['shared']['scope'],
        ], $draft['grid']);
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function draftSemester(array $draft): ?ContractSemester
    {
        return $draft['semester'] ? ContractSemester::query()->find($draft['semester']) : null;
    }

    /**
     * The issue screen as the draft left it.
     *
     * @param  array<string, mixed>  $draft
     */
    private function editUrl(array $draft, ?string $token): string
    {
        return route('contracts.create', array_filter([
            'template' => $draft['template'],
            'semester' => $draft['semester'],
            'scope' => $draft['scope_filter'],
            'term_start' => $draft['term_start'],
            'term_end' => $draft['term_end'],
            'draft' => $token,
        ]));
    }

    /**
     * Contracts just issued together, or any chosen list of them: preview, print or download them all, or one by one.
     */
    public function batch(Request $request): View
    {
        Gate::authorize('viewAny', Contract::class);

        $ids = $this->ids($request);

        return view('contracts.batch', [
            'contracts' => Contract::query()->with(['semester', 'scope', 'employee.station'])->whereIn('id', $ids)->orderBy('employee_name')->get(),
            'ids' => implode(',', $ids),
            'maxPdf' => self::MAX_BATCH_PDF,
        ]);
    }

    /**
     * The chosen contracts as one PDF, opened in the browser to preview and print.
     */
    public function printMany(Request $request, PdfRenderer $pdf): Response|RedirectResponse
    {
        Gate::authorize('viewAny', Contract::class);

        $ids = $this->ids($request);

        if ($ids === [] || count($ids) > self::MAX_BATCH_PDF) {
            return $this->flash(redirect()->route('contracts.index'), 'Choose from 1 to '.self::MAX_BATCH_PDF.' contracts to print together.', 'error');
        }

        $contracts = Contract::query()->whereIn('id', $ids)->orderBy('employee_name')->get();

        return response($pdf->contracts($contracts, $contracts->count().' contract(s)'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="contracts-'.HrDate::today().'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Contract ids from "1,2,3" or ids[]=…, at most a page's worth.
     *
     * @return list<int>
     */
    private function ids(Request $request): array
    {
        $raw = $request->input('ids');
        $values = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_slice(array_values(array_unique(array_filter(array_map('intval', $values)))), 0, ContractService::MAX_BULK);
    }

    public function show(Contract $contract): View
    {
        Gate::authorize('view', $contract);

        return view('contracts.show', ['contract' => $contract, 'body' => $this->renderHtml($contract->content)]);
    }

    /**
     * The contract as a PDF opened in the browser, ready to print. The PDF, unlike a browser's own printing,
     * can leave the names off the margin of the last page, as on the office's contract.
     */
    public function print(Contract $contract, PdfRenderer $pdf): Response
    {
        Gate::authorize('view', $contract);

        return response($pdf->contract($contract), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->contractFilename($contract).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function pdf(Contract $contract, PdfRenderer $pdf): Response
    {
        Gate::authorize('view', $contract);

        return response($pdf->contract($contract), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf->contractFilename($contract).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function docx(Contract $contract, ContractWordExporter $word): Response
    {
        Gate::authorize('view', $contract);

        return response($word->render($contract), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$word->filename($contract).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The chosen contracts as one ZIP of PDF or Word files.
     */
    public function download(Request $request, PdfRenderer $pdf, ContractWordExporter $word): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('viewAny', Contract::class);

        $ids = array_slice(array_filter(array_map('intval', (array) $request->input('ids'))), 0, self::MAX_ZIP + 1);
        $format = $request->input('format') === 'docx' ? 'docx' : 'pdf';

        if ($ids === []) {
            return $this->flash(redirect()->route('contracts.index'), 'Tick the contracts you want to download.', 'error');
        }

        if (count($ids) > self::MAX_ZIP) {
            return $this->flash(redirect()->route('contracts.index'), 'Download at most '.self::MAX_ZIP.' contracts at a time.', 'error');
        }

        $path = tempnam(sys_get_temp_dir(), 'contracts');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The ZIP file could not be created.');
        }

        foreach (Contract::query()->whereIn('id', $ids)->orderBy('control_number')->get() as $contract) {
            $zip->addFromString($format === 'pdf' ? $pdf->contractFilename($contract) : $word->filename($contract), $format === 'pdf' ? $pdf->contract($contract) : $word->render($contract));
        }

        $zip->close();

        return response()->download($path, 'contracts-'.HrDate::today()."-{$format}.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    public function void(Request $request, Contract $contract): RedirectResponse
    {
        Gate::authorize('update', $contract);

        try {
            $this->contracts->void($contract, (string) $request->input('reason'));
        } catch (UserFacingException $exception) {
            return $this->refused($exception->getMessage());
        }

        return $this->flash(redirect()->route('contracts.show', $contract), 'Contract voided. It now prints with a VOID mark.');
    }

    public function destroy(Contract $contract): RedirectResponse
    {
        Gate::authorize('delete', $contract);

        $contract->delete();

        return $this->flash(redirect()->route('contracts.index'), "Contract {$contract->control_number} was deleted. Its number will not be used again.");
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function renderHtml(array $content): string
    {
        return CertificateRenderer::html($content['blocks'], [
            'companyName' => $content['companyName'],
            'font' => $content['font'],
            'logoUrl' => $content['logoId'] ? route('files.show', $content['logoId'], false) : null,
        ]);
    }
}
