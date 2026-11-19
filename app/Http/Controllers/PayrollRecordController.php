<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RespondsToForms;
use App\Models\PayrollArchive;
use App\Models\PayrollArchiveSheet;
use App\Models\PayrollPeriod;
use App\Services\PayrollArchiveService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Payroll records: the office's payroll workbooks as they were kept, month by month. Each sheet can be
 * read on the site (values as Excel showed them, formulas on hover) and downloaded, and the original
 * workbook is kept untouched.
 */
class PayrollRecordController extends Controller
{
    use RespondsToForms;

    public function index(): View
    {
        Gate::authorize('viewAny', PayrollPeriod::class);

        $archives = PayrollArchive::query()->with(['sheets' => fn ($query) => $query->select(['id', 'archive_id', 'name', 'kind', 'year', 'month', 'position', 'row_count', 'formula_count']), 'uploadedBy:id,name'])->latest('id')->get();
        $periods = PayrollPeriod::query()->whereNotNull('year')->get(['id', 'year', 'month', 'half', 'status'])->groupBy(fn (PayrollPeriod $period): string => $period->year.'-'.$period->month);

        return view('payroll.records.index', ['archives' => $archives, 'periods' => $periods]);
    }

    public function sheet(Request $request, PayrollArchiveSheet $sheet): View
    {
        Gate::authorize('viewAny', PayrollPeriod::class);

        $cells = $sheet->cells;
        $header = (int) $sheet->header_row;
        $search = Str::limit(trim((string) $request->query('q')), 100, '');
        $periodColumn = $header ? collect($cells[$header] ?? [])->search(fn (array $cell): bool => strcasecmp(trim((string) ($cell['v'] ?? '')), 'Period') === 0) : false;
        $period = in_array($request->query('period'), ['1', '2', '3'], true) ? (string) $request->query('period') : null;

        $columns = collect($cells)->flatMap(fn (array $row): array => array_keys($row))->unique()->sort()->values()->all();
        $rows = [];

        foreach ($cells as $line => $row) {
            $isData = $header && $line > $header;

            if ($isData && $period !== null && $periodColumn !== false) {
                $value = mb_strtolower(trim((string) ($row[$periodColumn]['v'] ?? '')));

                if (! in_array($value, [$period, $period.($period === '1' ? 'st' : ($period === '2' ? 'nd' : 'rd'))], true)) {
                    continue;
                }
            }

            if ($isData && $search !== '' && ! collect($row)->contains(fn (array $cell): bool => str_contains(mb_strtolower((string) ($cell['t'] ?? $cell['v'] ?? '')), mb_strtolower($search)))) {
                continue;
            }

            $rows[(int) $line] = $row;
        }

        $year = $sheet->year;
        $month = $sheet->month;

        return view('payroll.records.sheet', [
            'sheet' => $sheet->load('archive'),
            'columns' => $columns,
            'rows' => $rows,
            'header' => $header,
            'search' => $search,
            'period' => $period,
            'hasPeriods' => $periodColumn !== false,
            'siblings' => PayrollArchiveSheet::query()->where('archive_id', $sheet->archive_id)->orderBy('kind')->orderByDesc('year')->orderByDesc('month')->orderBy('position')->get(['id', 'name', 'kind', 'year', 'month']),
            'payrolls' => $sheet->kind === 'monthly' && $year && $month ? PayrollPeriod::query()->where('year', $year)->where('month', $month)->orderBy('half')->get() : collect(),
        ]);
    }

    public function download(PayrollArchive $archive): StreamedResponse
    {
        Gate::authorize('viewAny', PayrollPeriod::class);

        return Storage::disk('local')->download($archive->path, $archive->original_filename, ['Cache-Control' => 'no-store']);
    }

    public function downloadSheet(PayrollArchiveSheet $sheet, PayrollArchiveService $archives): StreamedResponse
    {
        Gate::authorize('viewAny', PayrollPeriod::class);

        $spreadsheet = $archives->sheetWorkbook($sheet);

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
        }, preg_replace('/[^\w.-]+/', '_', $sheet->name).'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function destroy(Request $request, PayrollArchive $archive): RedirectResponse
    {
        abort_unless($request->user()?->isSystemAdmin(), 403);

        $archive->delete();

        return $this->flash(redirect()->route('payroll.records.index'), "The archived workbook “{$archive->name}” was deleted. Payrolls loaded from it stay in the payroll module.");
    }
}
