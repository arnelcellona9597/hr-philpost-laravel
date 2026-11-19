<?php

use App\Enums\Classification;
use App\Enums\EmploymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\PayrollArchive;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Models\User;
use App\Services\PayrollArchiveService;
use App\Services\PayrollHistoryImport;
use App\Services\PayrollService;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00');
    $this->hr = User::factory()->systemAdmin()->create();
    signIn($this->hr);
    $this->alegre = Employee::factory()->create(['classification' => Classification::Cos, 'employment_status' => EmploymentStatus::Active, 'last_name' => 'Alegre', 'first_name' => 'James Lie', 'middle_name' => 'Ortiz', 'extension' => null]);
    $this->romero = Employee::factory()->create(['classification' => Classification::Cos, 'employment_status' => EmploymentStatus::Active, 'last_name' => 'Romero', 'first_name' => 'Ronald', 'middle_name' => 'Villa', 'extension' => 'Jr.']);
});

/**
 * A small COS PAYROLL workbook: an old-layout month that paid overtime at the plain hourly rate, a
 * new-layout month, a wage differential and a hidden working sheet.
 */
function cosPayrollWorkbook(): string
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->removeSheetByIndex(0);

    $january = $spreadsheet->createSheet()->setTitle('JANUARY 2026');
    $january->setCellValue('E1', 'PAYROLL OF CONTRACT OF SERVICE (COS)');
    foreach (['A' => 'SPECIFIC STATION', 'B' => 'Period', 'C' => 'Batch', 'D' => 'No.', 'E' => 'Name', 'F' => 'Official Station', 'G' => 'Daily Rate', 'H' => '2% Premium  ', 'I' => 'Total Daily Rate', 'J' => 'Date Period', 'K' => 'No. of Days', 'L' => 'Gross', 'M' => 'No. of Late (mins)', 'N' => 'Rate/min', 'O' => 'Total Late', 'P' => 'No. of Hour', 'Q' => 'Rate/ Hour', 'R' => 'Overtime Pay', 'S' => 'Gross after Deduction of Late ', 'T' => 'SSS', 'U' => 'HDMF', 'V' => 'CMPEAI', 'W' => 'Net Amount', 'X' => 'Absences', 'Y' => 'tardiness'] as $column => $header) {
        $january->setCellValue("{$column}5", $header);
    }
    $rows = [
        ['1st', 'ALEGRE, JAMES LIE O.', 510, '1/1-15/2026', 9, 32, 10],
        ['1st', 'ROMERO, RONALD JR. V.', 510, '1/1-15/2026', 10, 0, 0],
        ['1st', 'STRANGER, NOT ON FILE', 510, '1/1-15/2026', 10, 0, 0],
        ['2nd', 'ALEGRE, JAMES LIE O.', 510, '1/16-31/2026', 11, 0, 0],
    ];
    foreach ($rows as $index => [$half, $name, $rate, $covered, $days, $late, $ot]) {
        $line = 6 + $index;
        $january->fromArray([null, $half, 1, $index + 1, $name, 'DCCPO', $rate], null, "A{$line}");
        $january->setCellValue("H{$line}", "=G{$line}*2%");
        $january->setCellValue("I{$line}", "=SUM(G{$line},H{$line})");
        $january->setCellValue("J{$line}", $covered);
        $january->setCellValue("K{$line}", $days);
        $january->setCellValue("L{$line}", "=I{$line}*K{$line}");
        $january->setCellValue("M{$line}", $late);
        $january->setCellValue("N{$line}", "=ROUND(I{$line}/(8*60),2)");
        $january->setCellValue("O{$line}", "=M{$line}*N{$line}");
        $january->setCellValue("P{$line}", $ot);
        $january->setCellValue("Q{$line}", "=ROUND(I{$line}/8,2)");
        $january->setCellValue("R{$line}", "=P{$line}*Q{$line}");
        $january->setCellValue("S{$line}", "=L{$line}-O{$line}+R{$line}");
        $january->setCellValue("W{$line}", "=S{$line}-T{$line}-U{$line}-V{$line}");
    }
    $january->setCellValue('E10', 'GRAND TOTAL');

    $october = $spreadsheet->createSheet()->setTitle('OCTOBER 2026');
    foreach (['B' => 'Period', 'C' => 'Batch', 'E' => 'Name', 'F' => 'Official Station', 'G' => 'Daily Rate', 'H' => '15% Premium ', 'I' => 'Total Daily Rate', 'K' => 'No. of Days', 'L' => 'Gross', 'Y' => 'Net Pay'] as $column => $header) {
        $october->setCellValue("{$column}5", $header);
    }
    $october->fromArray([null, 1, 4, 1, 'ALEGRE, JAMES LIE O.', 'DCCPO', 540], null, 'A6');
    $october->setCellValue('H6', '=ROUND(G6*0.15, 2)');
    $october->setCellValue('I6', '=G6+H6');
    $october->setCellValue('K6', 11);
    $october->setCellValue('L6', '=I6*K6');
    $october->setCellValue('Y6', '=ROUND(L6,2)');

    $differential = $spreadsheet->createSheet()->setTitle('BARMM DIFFL 2026');
    $differential->fromArray([['No.', 'NAME', 'Daily Rate'], [1, 'GARI, SHAYMA S.', 436]], null, 'A5');
    $differential->setCellValue('D6', "='OCTOBER 2026'!G6-411");

    $hidden = $spreadsheet->createSheet()->setTitle('COMPUTATION');
    $hidden->setCellValue('A1', 'scratch');
    $hidden->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

    $path = tempnam(sys_get_temp_dir(), 'cos').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

it('keeps the visible payroll sheets with their values and formulas, and skips hidden working sheets', function () {
    $archive = app(PayrollArchiveService::class)->store(cosPayrollWorkbook(), 'COS PAYROLL.xlsx', $this->hr, 'COS PAYROLL 2026');
    $sheets = $archive->sheets()->get()->keyBy('name');

    expect($sheets->keys()->all())->toBe(['JANUARY 2026', 'OCTOBER 2026', 'BARMM DIFFL 2026'])
        ->and($sheets['JANUARY 2026'])->toMatchArray(['kind' => 'monthly', 'year' => 2026, 'month' => 1, 'header_row' => 5])
        ->and($sheets['BARMM DIFFL 2026']->kind)->toBe('differential')
        ->and($sheets['JANUARY 2026']->cells[6][18])->toMatchArray(['f' => '=P6*Q6', 'v' => 650.3])
        ->and($sheets['BARMM DIFFL 2026']->cells[6][4])->toMatchArray(['f' => "='OCTOBER 2026'!G6-411", 'v' => 129])
        ->and(Storage::disk('local')->exists($archive->path))->toBeTrue();
});

it('loads each month into the payroll, keeping the amounts the workbook recorded', function () {
    $archive = app(PayrollArchiveService::class)->store(cosPayrollWorkbook(), 'COS PAYROLL.xlsx');
    $plan = app(PayrollHistoryImport::class)->plan($archive);

    expect($plan[0]['halves'][1]['unmatched'])->toBe([['line' => 8, 'name' => 'STRANGER, NOT ON FILE', 'reason' => 'Not in the employee list']])
        ->and(collect($plan[0]['halves'][1]['rows'])->firstWhere('employee_id', $this->romero->id)['match'])->toBe('exact');

    $result = app(PayrollHistoryImport::class)->commit($plan, 'COS PAYROLL 2026');

    expect($result)->toMatchArray(['periods' => 3, 'payslips' => 4]);

    $january = PayrollPeriod::query()->where('code', '2026-01-1')->sole();
    $slip = $january->payslips()->where('employee_id', $this->alegre->id)->sole();

    expect($january->status)->toBe(PayrollStatus::Released)
        ->and(PayrollPeriod::query()->where('code', '2026-10-1')->sole()->status)->toBe(PayrollStatus::Released)
        ->and($slip->hasRecordedPay())->toBeTrue()
        ->and($slip->recorded_pay['overtime'])->toBe(65_030)
        ->and($slip->net_pay_centavos)->toBe(468_180 - 3_456 + 65_030)
        ->and($slip->batch_label)->toBe('1')
        ->and($slip->rateSourceLabel())->toBe('Payroll workbook')
        ->and($january->payslips()->where('employee_id', $this->romero->id)->sole()->hasRecordedPay())->toBeFalse();

    $this->get("/payroll/{$january->id}")->assertOk()->assertSee('workbook amounts');

    expect(app(PayrollHistoryImport::class)->commit(app(PayrollHistoryImport::class)->plan($archive)))->toMatchArray(['periods' => 0, 'payslips' => 0]);
});

it('finds a worker who has since become Regular, by exact name only', function () {
    $this->romero->update(['classification' => Classification::Regular]);
    Employee::factory()->create(['classification' => Classification::Regular, 'last_name' => 'Stranger', 'first_name' => 'Not On', 'middle_name' => 'Filed', 'extension' => null]);

    $plan = app(PayrollHistoryImport::class)->plan(app(PayrollArchiveService::class)->store(cosPayrollWorkbook(), 'COS PAYROLL.xlsx'));

    expect(collect($plan[0]['halves'][1]['rows'])->pluck('employee_id')->all())->toContain($this->romero->id)
        ->and($plan[0]['halves'][1]['unmatched'][0]['name'])->toBe('STRANGER, NOT ON FILE');
});

it('folds a third period into the 2nd half, as in March 2026', function () {
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet()->setTitle('MARCH 2026');
    $sheet->fromArray([['Period', 'Name', 'Daily Rate', 'Date Period  Covered', 'No. of Days', 'Gross', 'Net Amount']], null, 'B5');
    $sheet->fromArray([['2nd', 'ALEGRE, JAMES LIE O.', 510, '3/16-27/2026', 9, 5278.5, 5278.5], ['3rd', 'ALEGRE, JAMES LIE O.', 525, '3/30-31/2026', 2, 1207.5, 1207.5]], null, 'B6');
    $path = tempnam(sys_get_temp_dir(), 'mar').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $archive = app(PayrollArchiveService::class)->store($path, 'march.xlsx');
    app(PayrollHistoryImport::class)->commit(app(PayrollHistoryImport::class)->plan($archive));
    $slip = Payslip::query()->sole();

    expect((float) $slip->days_worked)->toBe(11.0)
        ->and($slip->daily_rate_centavos)->toBe(52_500)
        ->and($slip->period_covered)->toBe('3/16-27/2026; 3/30-31/2026')
        ->and($slip->net_pay_centavos)->toBe(648_600);
});

it('drops the workbook amounts once a figure is corrected', function () {
    $archive = app(PayrollArchiveService::class)->store(cosPayrollWorkbook(), 'COS PAYROLL.xlsx');
    app(PayrollHistoryImport::class)->commit(app(PayrollHistoryImport::class)->plan($archive));
    $slip = Payslip::query()->whereNotNull('recorded_pay')->firstOrFail();

    app(PayrollService::class)->saveRows($slip->period, [['id' => $slip->id, 'values' => ['batch' => '2']]]);
    expect($slip->fresh()->hasRecordedPay())->toBeTrue();

    app(PayrollService::class)->saveRows($slip->period, [['id' => $slip->id, 'values' => ['ot' => '9']]]);
    expect($slip->fresh()->hasRecordedPay())->toBeFalse()
        ->and($slip->fresh()->net_pay_centavos)->toBe($slip->fresh()->cosPay()['net']);
});

it('shows the archive by month, each sheet with its formulas, and downloads them', function () {
    $archive = app(PayrollArchiveService::class)->store(cosPayrollWorkbook(), 'COS PAYROLL.xlsx', $this->hr, 'COS PAYROLL 2026');
    $january = $archive->sheets()->where('name', 'JANUARY 2026')->sole();

    $this->get('/payroll/records')->assertOk()->assertSee('COS PAYROLL 2026')->assertSee('January 2026')->assertSee('BARMM DIFFL 2026')->assertSee('Not in the payroll module');
    $this->get("/payroll/records/sheets/{$january->id}")->assertOk()->assertSee('ROMERO, RONALD JR. V.')->assertSee('title="=P6*Q6"', false);
    $this->get("/payroll/records/sheets/{$january->id}?q=romero")->assertOk()->assertSee('ROMERO')->assertDontSee('STRANGER');
    $this->get("/payroll/records/sheets/{$january->id}?period=2")->assertOk()->assertDontSee('ROMERO');
    $this->get("/payroll/records/{$archive->id}/download")->assertOk()->assertDownload('COS PAYROLL.xlsx');

    $response = $this->get("/payroll/records/sheets/{$archive->sheets()->where('name', 'BARMM DIFFL 2026')->value('id')}/download")->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $sheet = IOFactory::load($path)->getActiveSheet();

    expect($sheet->getCell('D6')->getValue())->toEqual(129)
        ->and($sheet->getCell('B6')->getValue())->toBe('GARI, SHAYMA S.');
});

it('lets only a System Admin delete an archived workbook', function () {
    $archive = app(PayrollArchiveService::class)->store(cosPayrollWorkbook(), 'COS PAYROLL.xlsx');

    signIn(User::factory()->create());
    $this->delete("/payroll/records/{$archive->id}")->assertForbidden();

    signIn($this->hr);
    $this->delete("/payroll/records/{$archive->id}")->assertRedirect('/payroll/records');

    expect(PayrollArchive::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($archive->path))->toBeFalse();
});
