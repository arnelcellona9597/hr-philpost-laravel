<?php

namespace App\Services;

use App\Enums\Classification;
use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\PayrollArchive;
use App\Models\PayrollArchiveSheet;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Support\AuditTrail;
use App\Support\CosPay;
use App\Support\HrDate;
use App\Support\NameMatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Loads the monthly sheets of an archived payroll workbook into the payroll module: each sheet's
 * Period 1 rows become the 1st half (1-15) and Period 2 rows the 2nd half (16-end); a third period, as
 * in March 2026 (30-31, after a wage order), is added to the same worker's 2nd-half payslip. Each row is
 * matched to an employee by name. A payslip keeps the workbook's own gross, late, overtime and net when
 * they differ from today's computation, so every half adds up exactly as the workbook did. Months before
 * the current one are loaded as Released (no emails are sent), the current month as Draft. Halves that
 * already exist are left alone.
 *
 * @phpstan-type Row array{line: int, name: string, employee_id: int, employee_name: string, match: string, merged: bool, attributes: array<string, mixed>, file: array<string, int>, recorded: bool}
 * @phpstan-type Half array{period_exists: bool, status: string, rows: list<Row>, unmatched: list<array{line: int, name: string, reason: string}>, file_net: int, net: int, recorded: int}
 * @phpstan-type Month array{sheet_id: int, sheet: string, year: int, month: int, premium: float, halves: array<int, Half>}
 */
class PayrollHistoryImport
{
    /** Normalised header => key. Older and newer sheets name a few columns differently. */
    private const HEADERS = [
        'specificstation' => 'specific', 'period' => 'half', 'batch' => 'batch', 'name' => 'name', 'officialstation' => 'station',
        'dailyrate' => 'rate', 'dateperiodcovered' => 'covered', 'dateperiod' => 'covered', 'noofdays' => 'days', 'gross' => 'gross',
        'nooflatemins' => 'late_minutes', 'totallate' => 'late', 'othours' => 'ot', 'noofhour' => 'ot', 'othoursrdsh' => 'ot_rest',
        'overtimepay' => 'overtime', 'grossafterdeductionoflate' => 'gross_after_late', 'sss' => 'sss', 'hdmf' => 'hdmf', 'cmpeai' => 'cmpeai',
        'netpay' => 'net', 'netamount' => 'net', 'absences' => 'absences', 'tardiness' => 'tardiness',
    ];

    /** @var Collection<int, Employee> employees who are no longer COS, matched by exact name only */
    private Collection $others;

    public function __construct(private PayrollService $payroll, private PayHistoryService $payHistory)
    {
        $this->others = new Collection;
    }

    /**
     * What loading would do, changing nothing.
     *
     * @return list<Month>
     */
    public function plan(PayrollArchive $archive): array
    {
        $everyone = Employee::query()->with(['station', 'unit'])->get();
        // COS workers first; someone who has since become Regular or Contractual is found by exact name.
        $employees = $everyone->where('classification', Classification::Cos)->values();
        $this->others = $everyone->where('classification', '!=', Classification::Cos)->values();
        $months = [];

        foreach ($archive->sheets()->where('kind', 'monthly')->orderBy('year')->orderBy('month')->get() as $sheet) {
            $months[] = $this->month($sheet, $employees);
        }

        return $months;
    }

    /**
     * Create the halves of the plan that don't exist yet, with their payslips.
     *
     * @param  list<Month>  $plan
     * @return array{periods: int, payslips: int, skipped: list<string>}
     */
    public function commit(array $plan, ?string $source = null): array
    {
        $periods = 0;
        $payslips = 0;
        $skipped = [];

        foreach ($plan as $month) {
            foreach ($month['halves'] as $half => $data) {
                $label = Carbon::create($month['year'], $month['month'], 1)->format('F Y').($half === 1 ? ' 1st half' : ' 2nd half');

                if ($data['rows'] === []) {
                    continue;
                }

                $created = DB::transaction(function () use ($month, $half, $data, $source): ?int {
                    $attributes = PayrollPeriod::forHalf($month['year'], $month['month'], $half);

                    if (PayrollPeriod::query()->where('code', $attributes['code'])->orWhere(fn ($query) => $query->where('year', $month['year'])->where('month', $month['month'])->where('half', $half))->exists()) {
                        return null;
                    }

                    $period = PayrollPeriod::query()->create([...$attributes, 'pay_date' => $attributes['period_end'], 'notes' => 'Loaded from the payroll workbook'.($source ? " “{$source}”" : '').', sheet '.$month['sheet'].'.']);
                    $status = PayrollStatus::from($data['status']);

                    if ($status === PayrollStatus::Released) {
                        $period->forceFill(['status' => PayrollStatus::Released, 'released_at' => Carbon::parse($attributes['period_end'])->endOfDay()])->save();
                    }

                    AuditTrail::withoutRecording(function () use ($period, $data): void {
                        foreach ($data['rows'] as $row) {
                            $this->createPayslip($period, $row);
                        }
                    });

                    AuditTrail::record('create', 'payroll-periods', $period->name, ['loaded' => ['from' => null, 'to' => count($data['rows']).' payslip(s) from sheet '.$month['sheet']]], $period->id);

                    return count($data['rows']);
                });

                if ($created === null) {
                    $skipped[] = "{$label}: already in the payroll";

                    continue;
                }

                $periods++;
                $payslips += $created;
            }
        }

        return ['periods' => $periods, 'payslips' => $payslips, 'skipped' => $skipped];
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return Month
     */
    private function month(PayrollArchiveSheet $sheet, Collection $employees): array
    {
        $cells = $sheet->cells;
        $headerRow = (int) $sheet->header_row;
        $columns = [];
        $premium = 15.0;

        foreach ($cells[$headerRow] ?? [] as $column => $cell) {
            $text = (string) ($cell['v'] ?? '');
            $key = self::HEADERS[preg_replace('/[^a-z0-9]/', '', mb_strtolower($text))] ?? null;

            if ($key !== null && ! isset($columns[$key])) {
                $columns[$key] = (int) $column;
            }

            if (preg_match('/(\d+(?:\.\d+)?)\s*%\s*premium/i', $text, $matches)) {
                $premium = (float) $matches[1];
            }
        }

        $current = Carbon::parse(HrDate::today());
        $past = $sheet->year < $current->year || ($sheet->year === $current->year && $sheet->month < $current->month);
        $halves = [];

        foreach ([1, 2] as $half) {
            $code = PayrollPeriod::forHalf($sheet->year, $sheet->month, $half)['code'];
            $halves[$half] = [
                'period_exists' => PayrollPeriod::query()->where('code', $code)->orWhere(fn ($query) => $query->where('year', $sheet->year)->where('month', $sheet->month)->where('half', $half))->exists(),
                'status' => ($past ? PayrollStatus::Released : PayrollStatus::Draft)->value,
                'rows' => [],
                'unmatched' => [],
                'file_net' => 0,
                'net' => 0,
                'recorded' => 0,
            ];
        }

        $index = [1 => [], 2 => []];

        foreach ($cells as $line => $row) {
            if ($line <= $headerRow) {
                continue;
            }

            $value = fn (string $key): mixed => isset($columns[$key]) ? ($row[$columns[$key]]['v'] ?? null) : null;
            $name = trim((string) $value('name'));

            if (preg_match('/^grand\s+total$/i', $name)) {
                break;
            }

            $period = mb_strtolower(trim((string) $value('half')));
            $period = match (true) {
                in_array($period, ['1', '1st'], true) => 1,
                in_array($period, ['2', '2nd'], true) => 2,
                in_array($period, ['3', '3rd'], true) => 3,
                default => null,
            };

            if ($name === '' || $period === null) {
                continue;
            }

            $half = min($period, 2);
            $entry = $this->entry((int) $line, $name, $value, $premium);
            [$employee, $quality] = NameMatcher::match($name, $employees, fn (Employee $employee): string => $employee->full_name);

            if ($employee === null) {
                [$employee, $quality] = NameMatcher::match($name, $this->others, fn (Employee $employee): string => $employee->full_name);
                $employee = $quality === 'exact' ? $employee : null;
            }

            if ($employee === null) {
                $halves[$half]['unmatched'][] = ['line' => (int) $line, 'name' => $name, 'reason' => 'Not in the employee list'];

                continue;
            }

            if (isset($index[$half][$employee->id])) {
                $position = $index[$half][$employee->id];

                if ($period === 3) {
                    $halves[$half]['rows'][$position] = $this->merge($halves[$half]['rows'][$position], $entry);
                } else {
                    $halves[$half]['unmatched'][] = ['line' => (int) $line, 'name' => $name, 'reason' => "Listed twice (same worker as row {$halves[$half]['rows'][$position]['line']})"];
                }

                continue;
            }

            $index[$half][$employee->id] = count($halves[$half]['rows']);
            $halves[$half]['rows'][] = [...$entry, 'employee_id' => $employee->id, 'employee_name' => $employee->full_name, 'match' => $quality, 'merged' => false];
        }

        foreach ($halves as $half => $data) {
            foreach ($data['rows'] as $position => $row) {
                $computed = CosPay::compute($row['attributes']);
                $recorded = $row['merged'] || collect(Payslip::RECORDED)->contains(fn (string $key): bool => $computed[$key] !== $row['file'][$key]);
                $halves[$half]['rows'][$position]['recorded'] = $recorded;
                $halves[$half]['file_net'] += $row['file']['net'];
                $halves[$half]['net'] += $recorded ? $row['file']['net'] : $computed['net'];
                $halves[$half]['recorded'] += $recorded ? 1 : 0;
            }
        }

        return ['sheet_id' => $sheet->id, 'sheet' => $sheet->name, 'year' => (int) $sheet->year, 'month' => (int) $sheet->month, 'premium' => $premium, 'halves' => $halves];
    }

    /**
     * One worksheet row as payslip inputs and the amounts the workbook shows.
     *
     * @return array{line: int, name: string, attributes: array<string, mixed>, file: array<string, int>}
     */
    private function entry(int $line, string $name, callable $value, float $premium): array
    {
        $number = fn (string $key): float => is_numeric($value($key)) ? (float) $value($key) : 0.0;
        $centavos = fn (string $key): int => (int) round($number($key) * 100);
        $text = fn (string $key, int $length): ?string => mb_substr(trim((string) $value($key)), 0, $length) ?: null;

        return [
            'line' => $line,
            'name' => $name,
            'attributes' => [
                'daily_rate_centavos' => $centavos('rate'),
                'premium_percent' => $premium,
                'days_worked' => round($number('days'), 2),
                'late_minutes' => (int) round($number('late_minutes')),
                'ot_hours' => round($number('ot'), 2),
                'ot_rest_hours' => round($number('ot_rest'), 2),
                'sss_centavos' => $centavos('sss'),
                'hdmf_centavos' => $centavos('hdmf'),
                'cmpeai_centavos' => $centavos('cmpeai'),
                'absences' => round($number('absences'), 2),
                'tardiness' => (int) round($number('tardiness')),
                'batch_label' => $text('batch', 20),
                'specific_station' => $text('specific', 120),
                'period_covered' => $text('covered', 120),
                'station' => $text('station', 255),
            ],
            'file' => [
                'gross' => $centavos('gross'),
                'late' => $centavos('late'),
                'overtime' => $centavos('overtime'),
                'gross_after_late' => $centavos('gross_after_late'),
                'net' => $centavos('net'),
            ],
        ];
    }

    /**
     * A third-period row (March 30-31) folded into the worker's 2nd-half payslip: quantities and amounts
     * add up, the daily rate is the newer one, and the workbook's amounts are kept.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function merge(array $row, array $extra): array
    {
        foreach (['days_worked', 'ot_hours', 'ot_rest_hours', 'absences'] as $key) {
            $row['attributes'][$key] = round($row['attributes'][$key] + $extra['attributes'][$key], 2);
        }

        foreach (['late_minutes', 'tardiness', 'sss_centavos', 'hdmf_centavos', 'cmpeai_centavos'] as $key) {
            $row['attributes'][$key] += $extra['attributes'][$key];
        }

        foreach (Payslip::RECORDED as $key) {
            $row['file'][$key] += $extra['file'][$key];
        }

        $row['attributes']['daily_rate_centavos'] = $extra['attributes']['daily_rate_centavos'];
        $row['attributes']['period_covered'] = mb_substr(trim(($row['attributes']['period_covered'] ?? '').'; '.($extra['attributes']['period_covered'] ?? ''), '; '), 0, 120);
        $row['merged'] = true;

        return $row;
    }

    /**
     * @param  Row  $row
     */
    private function createPayslip(PayrollPeriod $period, array $row): Payslip
    {
        $employee = Employee::query()->with(['station', 'unit'])->findOrFail($row['employee_id']);
        $slip = new Payslip([
            ...$row['attributes'],
            'recorded_pay' => $row['recorded'] ? $row['file'] : null,
            'rate_source' => 'workbook',
            'region' => $this->payHistory->regionOf($employee)?->value,
            'wage_area' => $this->payHistory->wageAreaOf($employee),
        ]);

        return Payslip::query()->create([
            ...$slip->getAttributes(),
            ...$this->payroll->items($slip),
            'recorded_pay' => $row['recorded'] ? $row['file'] : null,
            'period_id' => $period->id,
            'employee_id' => $employee->id,
            'full_name' => $employee->full_name,
            'employee_code' => $employee->employee_id,
            'position' => $employee->position,
            'classification' => $employee->classification?->value,
            'tin' => $employee->tin,
            'sss' => $employee->sss,
            'philhealth' => $employee->philhealth,
            'pagibig' => $employee->pagibig,
        ]);
    }
}
