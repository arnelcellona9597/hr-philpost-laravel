<?php

namespace App\Services;

use App\Exceptions\UserFacingException;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Support\PayrollMonthly;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Reads the office's monthly COS payroll workbook (one sheet per month, 1st half rows as Period 1 and 2nd
 * half rows as Period 2) and matches each row to a payslip of that half. The check is a plan that changes
 * nothing; {@see self::commit()} writes the attendance, batch and deductions through the payroll grid's own
 * save, so the same checks and computations apply. Names that differ slightly (Jr. placed elsewhere, a typo)
 * are matched by surname and similarity and shown for review.
 *
 * @phpstan-type PlanRow array{line: int, name: string, slip_id: int|null, slip_name: string|null, match: string, values: array<string, string>, errors: list<string>, file_rate: int|null, slip_rate: int|null, file_net: int|null, new_net: int|null}
 * @phpstan-type Half array{period_id: int|null, period_name: string|null, editable: bool, rows: list<PlanRow>, unmatched: list<array{line: int, name: string, reason: string}>, not_in_file: list<string>}
 * @phpstan-type Plan array{year: int, month: int, sheet: string, halves: array<int, Half>}
 */
class PayrollImport
{
    /** Normalised header => our key. */
    private const HEADERS = [
        'specificstation' => 'specific',
        'period' => 'half',
        'batch' => 'batch',
        'name' => 'name',
        'officialstation' => 'station',
        'dailyrate' => 'rate',
        'noofdays' => 'days',
        'nooflatemins' => 'late',
        'othours' => 'ot',
        'othoursrdsh' => 'ot_rest',
        'sss' => 'sss',
        'hdmf' => 'hdmf',
        'cmpeai' => 'cmpeai',
        'netpay' => 'net',
        'absences' => 'absences',
        'tardiness' => 'tardiness',
    ];

    /** Keys written to the payslip, as named in {@see PayrollService::INPUTS}. */
    private const INPUTS = ['batch', 'specific', 'days', 'late', 'ot', 'ot_rest', 'sss', 'hdmf', 'cmpeai', 'absences', 'tardiness'];

    private const SUFFIXES = ['JR', 'SR', 'II', 'III', 'IV'];

    public function __construct(private PayrollService $payroll) {}

    /**
     * @return Plan
     *
     * @throws UserFacingException when the file can't be read or has no payroll table
     */
    public function plan(string $path, int $year, int $month): array
    {
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
        } catch (Throwable) {
            throw new UserFacingException('That file could not be opened. Upload the payroll workbook as an .xlsx file.');
        }

        [$headerRow, $columns] = $this->headers($sheet);
        $periods = PayrollMonthly::build($year, $month)['periods'];
        $halves = [];

        foreach ([1, 2] as $half) {
            $period = $periods[$half] ?? null;
            $halves[$half] = [
                'period_id' => $period?->id,
                'period_name' => $period?->name,
                'editable' => $period?->isDraft() ?? false,
                'rows' => [],
                'unmatched' => [],
                'not_in_file' => [],
                'slips' => $period ? $period->payslips()->get() : new Collection,
                'taken' => [],
            ];
        }

        for ($line = $headerRow + 1, $last = $sheet->getHighestDataRow(); $line <= $last; $line++) {
            $cell = fn (string $key): mixed => isset($columns[$key]) ? $sheet->getCell($columns[$key].$line)->getCalculatedValue() : null;
            $name = trim((string) $cell('name'));

            if ($name === '' || preg_match('/^(grand\s+)?total$/i', $name)) {
                if ($name !== '') {
                    break;
                }

                continue;
            }

            $half = (int) $cell('half');

            if (! in_array($half, [1, 2], true)) {
                continue;
            }

            $halves[$half] = $this->addRow($halves[$half], $line, $name, $cell);
        }

        foreach ($halves as $half => $data) {
            $halves[$half]['not_in_file'] = $data['slips']->reject(fn (Payslip $slip): bool => isset($data['taken'][$slip->id]))->pluck('full_name')->sort()->values()->all();
            unset($halves[$half]['slips'], $halves[$half]['taken']);
        }

        return ['year' => $year, 'month' => $month, 'sheet' => $sheet->getTitle(), 'halves' => $halves];
    }

    /**
     * Write the matched rows that passed every check into their payroll halves. A half that isn't a
     * draft is left alone.
     *
     * @param  Plan  $plan
     * @return array{updated: int, skipped: list<string>, errors: list<string>}
     */
    public function commit(array $plan): array
    {
        $updated = 0;
        $skipped = [];
        $errors = [];

        foreach ($plan['halves'] as $half => $data) {
            $rows = array_values(array_filter($data['rows'], fn (array $row): bool => $row['slip_id'] !== null && $row['errors'] === []));
            $period = $data['period_id'] ? PayrollPeriod::query()->find($data['period_id']) : null;

            if ($rows === []) {
                continue;
            }

            if ($period === null || ! $period->isDraft()) {
                $skipped[] = ($half === 1 ? '1st' : '2nd').' half: '.($period ? "it is {$period->status->value}, so it can't be changed" : 'there is no payroll for it yet');

                continue;
            }

            $result = $this->payroll->saveRows($period, array_map(fn (array $row): array => ['id' => $row['slip_id'], 'values' => $row['values']], $rows));
            $updated += $result['updated'];

            foreach ($result['errors'] as $error) {
                $errors[] = $error['message'];
            }
        }

        return ['updated' => $updated, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Normalised name: capitals, letters only, without Jr./Sr./II-IV.
     *
     * @return list<string>
     */
    public static function nameTokens(string $name): array
    {
        $tokens = preg_split('/\s+/', trim(preg_replace('/[^A-Z]+/', ' ', mb_strtoupper($name))), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($tokens, fn (string $token): bool => ! in_array($token, self::SUFFIXES, true)));
    }

    /**
     * Find the header row (the one with "Name") in the first rows and map each known column.
     *
     * @return array{0: int, 1: array<string, string>}
     *
     * @throws UserFacingException
     */
    private function headers(Worksheet $sheet): array
    {
        $lastColumn = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 60);

        for ($row = 1; $row <= 15; $row++) {
            $columns = [];

            for ($index = 1; $index <= $lastColumn; $index++) {
                $letter = Coordinate::stringFromColumnIndex($index);
                $key = self::HEADERS[preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $sheet->getCell($letter.$row)->getValue()))] ?? null;

                if ($key !== null && ! isset($columns[$key])) {
                    $columns[$key] = $letter;
                }
            }

            if (isset($columns['name'], $columns['half'], $columns['days'])) {
                return [$row, $columns];
            }
        }

        throw new UserFacingException('No payroll table was found. The sheet needs the Period, Name and No. of Days columns, as in the office payroll workbook.');
    }

    /**
     * @param  array<string, mixed>  $half
     * @return array<string, mixed>
     */
    private function addRow(array $half, int $line, string $name, callable $cell): array
    {
        if ($half['period_id'] === null) {
            $half['unmatched'][] = ['line' => $line, 'name' => $name, 'reason' => 'No payroll for this half yet'];

            return $half;
        }

        [$slip, $match] = $this->match($name, $half['slips'], $half['taken']);

        if ($slip === null) {
            $half['unmatched'][] = ['line' => $line, 'name' => $name, 'reason' => $match];

            return $half;
        }

        $half['taken'][$slip->id] = true;
        $values = [];

        foreach (self::INPUTS as $key) {
            $values[$key] = $this->text($cell($key));
        }

        $parsed = $this->payroll->parseInputs($values, $name);
        $preview = $slip->replicate()->fill($parsed['attributes']);

        if ($parsed['errors'] === [] && $preview->cosPay()['net'] < 0) {
            $parsed['errors'][] = 'Deductions are higher than the pay (no days yet?), so net pay would be negative.';
        }
        $fileNet = $cell('net');
        $fileRate = $cell('rate');

        $half['rows'][] = [
            'line' => $line,
            'name' => $name,
            'slip_id' => $slip->id,
            'slip_name' => $slip->full_name,
            'match' => $match,
            'values' => $values,
            'errors' => $parsed['errors'],
            'file_rate' => is_numeric($fileRate) ? (int) round($fileRate * 100) : null,
            'slip_rate' => (int) $slip->daily_rate_centavos,
            'file_net' => is_numeric($fileNet) ? (int) round($fileNet * 100) : null,
            'new_net' => $parsed['errors'] === [] ? $preview->cosPay()['net'] : null,
        ];

        return $half;
    }

    /**
     * The payslip a file name belongs to: the same name (ignoring Jr. and word order), else the only worker
     * with that surname, else the closest name.
     *
     * @param  Collection<int, Payslip>  $slips
     * @param  array<int, true>  $taken
     * @return array{0: Payslip|null, 1: string} the payslip and "exact"/"close", or null and why
     */
    private function match(string $name, Collection $slips, array $taken): array
    {
        $tokens = self::nameTokens($name);
        $sorted = $tokens;
        sort($sorted);
        $surname = self::nameTokens(explode(',', $name)[0]);
        $free = $slips->reject(fn (Payslip $slip): bool => isset($taken[$slip->id]));

        $exact = $free->filter(function (Payslip $slip) use ($sorted): bool {
            $other = self::nameTokens($slip->full_name);
            sort($other);

            return $other === $sorted;
        });

        if ($exact->count() === 1) {
            return [$exact->first(), 'exact'];
        }

        $sameSurname = $free->filter(fn (Payslip $slip): bool => self::nameTokens(explode(',', $slip->full_name)[0]) === $surname);
        $key = implode(' ', $tokens);
        $score = function (Payslip $slip) use ($key): float {
            similar_text($key, implode(' ', self::nameTokens($slip->full_name)), $percent);

            return $percent;
        };

        if ($sameSurname->count() === 1 && $score($sameSurname->first()) >= 70) {
            return [$sameSurname->first(), 'close'];
        }

        $pool = $sameSurname->count() > 1 ? $sameSurname : $free;
        $best = $pool->sortByDesc($score)->first();

        if ($best !== null && $score($best) >= ($sameSurname->count() > 1 ? 80 : 88)) {
            return [$best, 'close'];
        }

        $alreadyMatched = $slips->contains(function (Payslip $slip) use ($taken, $sorted): bool {
            $other = self::nameTokens($slip->full_name);
            sort($other);

            return isset($taken[$slip->id]) && $other === $sorted;
        });

        return [null, $alreadyMatched ? 'Listed twice in the file' : 'No worker with this name in the payroll'];
    }

    /**
     * A cell as the text the grid would receive: numbers without trailing zeros.
     */
    private function text(mixed $value): string
    {
        if (is_float($value) || is_int($value)) {
            return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
        }

        return trim((string) $value);
    }
}
