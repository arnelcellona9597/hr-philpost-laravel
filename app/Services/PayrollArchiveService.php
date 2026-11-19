<?php

namespace App\Services;

use App\Models\PayrollArchive;
use App\Models\PayrollArchiveSheet;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Keeps the office's payroll workbooks as they are. The original file is stored untouched, and each
 * visible sheet of a kind HR keeps (monthly payrolls, wage differentials, summaries, absences and
 * tardiness) is read one at a time, so a large workbook never has to fit in memory at once. Every cell
 * keeps its value as Excel last calculated it and its formula.
 */
class PayrollArchiveService
{
    private const MONTHS = ['JANUARY', 'FEBRUARY', 'MARCH', 'APRIL', 'MAY', 'JUNE', 'JULY', 'AUGUST', 'SEPTEMBER', 'OCTOBER', 'NOVEMBER', 'DECEMBER'];

    /**
     * @param  list<string>|null  $kinds  which kinds of sheet to keep (all kinds when null)
     * @param  callable(string, string|null): void|null  $progress  told each sheet name and its kind (null = skipped)
     */
    public function store(string $path, string $originalName, ?User $user = null, ?string $name = null, ?array $kinds = null, ?callable $progress = null): PayrollArchive
    {
        $stored = 'payroll-archives/'.Str::uuid().'.xlsx';
        Storage::disk('local')->put($stored, file_get_contents($path));

        try {
            return DB::transaction(function () use ($path, $originalName, $user, $name, $kinds, $progress, $stored): PayrollArchive {
                $archive = PayrollArchive::query()->create([
                    'name' => $name ?: pathinfo($originalName, PATHINFO_FILENAME),
                    'original_filename' => $originalName,
                    'path' => $stored,
                    'size_bytes' => filesize($path),
                    'sha256' => hash_file('sha256', $path),
                    'uploaded_by' => $user?->id,
                ]);

                foreach (IOFactory::createReader('Xlsx')->listWorksheetNames($path) as $position => $sheetName) {
                    $sheet = $this->loadSheet($path, $sheetName);
                    $kind = $sheet->getSheetState() === Worksheet::SHEETSTATE_VISIBLE ? $this->kind($sheetName, $sheet) : null;

                    if ($kind !== null && ($kinds === null || in_array($kind, $kinds, true))) {
                        [$year, $month] = $this->period($sheetName);
                        PayrollArchiveSheet::query()->create(['archive_id' => $archive->id, 'name' => $sheetName, 'kind' => $kind, 'year' => $year, 'month' => $month, 'position' => $position, ...$this->extract($sheet)]);
                    } else {
                        $kind = null;
                    }

                    $sheet->getParent()?->disconnectWorksheets();

                    if ($progress) {
                        $progress($sheetName, $kind);
                    }
                }

                return $archive;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($stored);

            throw $exception;
        }
    }

    /**
     * A single sheet rebuilt from its saved cells: values, number formats, merged cells and every formula
     * that only uses this sheet. A formula that reads another sheet or a named table keeps the value Excel
     * showed, because that other sheet isn't in the file.
     */
    public function sheetWorkbook(PayrollArchiveSheet $sheet): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $worksheet = $spreadsheet->getActiveSheet()->setTitle(mb_substr($sheet->name, 0, 31));
        $own = "'".str_replace("'", "''", $sheet->name)."'!";

        foreach ($sheet->cells as $row => $columns) {
            foreach ($columns as $column => $cell) {
                $target = $worksheet->getCell([(int) $column, (int) $row]);
                $formula = isset($cell['f']) ? str_replace($own, '', $cell['f']) : null;

                if ($formula !== null && ! str_contains($formula, '!') && ! str_contains($formula, '[')) {
                    $target->setValueExplicit($formula, DataType::TYPE_FORMULA);
                } elseif (is_int($cell['v']) || is_float($cell['v'])) {
                    $target->setValueExplicit($cell['v'], DataType::TYPE_NUMERIC);
                } elseif (is_bool($cell['v'])) {
                    $target->setValueExplicit($cell['v'], DataType::TYPE_BOOL);
                } else {
                    $target->setValueExplicit((string) $cell['v'], DataType::TYPE_STRING);
                }

                if (isset($cell['n'])) {
                    $target->getStyle()->getNumberFormat()->setFormatCode($cell['n']);
                }
            }
        }

        foreach ($sheet->merges ?? [] as $range) {
            $worksheet->mergeCells($range);
        }

        if ($sheet->header_row) {
            $worksheet->freezePane('F'.($sheet->header_row + 1));
            $worksheet->getStyle($sheet->header_row.':'.$sheet->header_row)->getFont()->setBold(true);
        }

        return $spreadsheet;
    }

    private function loadSheet(string $path, string $sheetName): Worksheet
    {
        $reader = IOFactory::createReader('Xlsx');
        $reader->setLoadSheetsOnly([$sheetName]);

        return $reader->load($path)->getSheet(0);
    }

    /**
     * The kind of sheet from its name and headers, or null for a working sheet HR doesn't keep.
     */
    private function kind(string $name, Worksheet $sheet): ?string
    {
        $upper = mb_strtoupper(trim($name));

        if (preg_match('/^('.implode('|', self::MONTHS).')\s+\d{4}$/', $upper)) {
            return 'monthly';
        }

        if (str_contains($upper, 'DIFF')) {
            return 'differential';
        }

        if (str_contains($upper, 'SUMMARY')) {
            return 'summary';
        }

        if (str_contains($upper, 'ABSENCE') || str_contains($upper, 'TARDINESS')) {
            return 'attendance';
        }

        $top = '';

        foreach ($sheet->getRowIterator(1, 6) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $top .= ' '.mb_strtolower((string) $cell->getValue());
            }
        }

        return str_contains($top, 'absences') && str_contains($top, 'tardiness') && ! str_contains($top, 'daily rate') ? 'attendance' : null;
    }

    /**
     * The month a sheet belongs to, from its name ("OCTOBER 2026", "PREMIUM DIFFL JANUARY 2026").
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function period(string $name): array
    {
        $upper = mb_strtoupper($name);
        $year = preg_match('/\b(20\d{2})\b/', $upper, $matches) ? (int) $matches[1] : null;

        foreach (self::MONTHS as $index => $month) {
            if (preg_match('/(?<![A-Z])'.$month.'(?![A-Z])/', $upper)) {
                return [$year, $index + 1];
            }
        }

        return [$year, null];
    }

    /**
     * @return array{cells: array<int, array<int, array<string, mixed>>>, merges: list<string>, row_count: int, column_count: int, header_row: int|null, formula_count: int}
     */
    private function extract(Worksheet $sheet): array
    {
        $cells = [];
        $formulas = 0;
        $header = null;
        $lastRow = 0;
        $lastColumn = 0;

        foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            $raw = $cell->getValue();
            $isFormula = $cell->isFormula();

            if (! $isFormula && ($raw === null || $raw === '')) {
                continue;
            }

            [$column, $row] = Coordinate::indexesFromString($coordinate);
            $value = $isFormula ? $cell->getOldCalculatedValue() : ($raw instanceof RichText ? $raw->getPlainText() : $raw);
            $entry = ['v' => $value instanceof RichText ? $value->getPlainText() : $value];

            if ($isFormula) {
                $entry['f'] = (string) $raw;
                $formulas++;
            }

            if (is_int($value) || is_float($value)) {
                $format = $cell->getStyle()->getNumberFormat()->getFormatCode();

                if ($format !== NumberFormat::FORMAT_GENERAL && $format !== '') {
                    $entry['n'] = $format;
                    $entry['t'] = NumberFormat::toFormattedString($value, $format);
                }
            }

            $cells[$row][$column] = $entry;
            $lastRow = max($lastRow, $row);
            $lastColumn = max($lastColumn, $column);

            if ($header === null && $row <= 15 && ! $isFormula && strcasecmp(trim((string) $entry['v']), 'Name') === 0) {
                $header = $row;
            }
        }

        ksort($cells);

        foreach ($cells as &$columns) {
            ksort($columns);
        }

        return [
            'cells' => $cells,
            'merges' => array_values(array_keys($sheet->getMergeCells())),
            'row_count' => $lastRow,
            'column_count' => $lastColumn,
            'header_row' => $header,
            'formula_count' => $formulas,
        ];
    }

    /**
     * The archive's monthly sheet for a month, if any.
     */
    public static function monthlySheet(int $year, int $month): ?PayrollArchiveSheet
    {
        return PayrollArchiveSheet::query()->where('kind', 'monthly')->where('year', $year)->where('month', $month)->latest('id')->first();
    }

    public static function monthName(int $month): string
    {
        return Carbon::create(2000, $month, 1)->format('F');
    }
}
