<?php

use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Models\PayslipSetting;
use App\Models\User;
use App\Services\PayrollImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    Storage::fake('local');
    $this->hr = User::factory()->systemAdmin()->create();
    signIn($this->hr);
    $this->first = PayrollPeriod::query()->create([...PayrollPeriod::forHalf(2026, 11, 1), 'pay_date' => '2026-11-20']);
    $this->second = PayrollPeriod::query()->create([...PayrollPeriod::forHalf(2026, 11, 2), 'pay_date' => '2026-12-05']);
});

function novemberSlip(PayrollPeriod $period, string $name, array $attributes = []): Payslip
{
    return Payslip::factory()->create([
        'period_id' => $period->id, 'employee_id' => Employee::factory()->create()->id, 'full_name' => $name, 'station' => 'DCCPO',
        'daily_rate_centavos' => 54_000, 'premium_percent' => 15, 'days_worked' => 0, 'late_minutes' => 0, 'ot_hours' => 0, 'ot_rest_hours' => 0,
        'sss_centavos' => 0, 'hdmf_centavos' => 0, 'cmpeai_centavos' => 0, 'absences' => 0, 'tardiness' => 0, ...$attributes,
    ]);
}

/**
 * A workbook laid out like the office's monthly payroll: notes above, headers on row 5, rows from row 6.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function novemberWorkbook(array $rows): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet()->setTitle('NOVEMBER 2026');
    $sheet->setCellValue('A1', 'AO DEC. 2025, The COS 170');
    $sheet->setCellValue('E1', 'PAYROLL OF CONTRACT OF SERVICE (COS)');
    $headers = ['A' => 'SPECIFIC STATION', 'B' => 'Period', 'C' => 'Batch', 'D' => 'No.', 'E' => 'Name', 'F' => 'Official Station', 'G' => 'Daily Rate', 'H' => '15% Premium ', 'I' => 'Total Daily Rate', 'J' => 'Date Period  Covered', 'K' => 'No. of Days', 'L' => 'Gross', 'M' => 'No. of Late (mins)', 'N' => 'Rate/min', 'O' => 'Total Late', 'P' => 'OT Hours', 'Q' => 'Hourly rate', 'R' => 'OT Hours RD/SH', 'S' => 'Hourly rate RD/SH', 'T' => 'Overtime Pay', 'U' => 'Gross after Deduction of Late ', 'V' => 'SSS', 'W' => 'HDMF', 'X' => 'CMPEAI', 'Y' => 'Net Pay', 'Z' => 'Absences', 'AA' => 'tardiness', 'AB' => 'Excess'];

    foreach ($headers as $column => $header) {
        $sheet->setCellValue("{$column}5", $header);
    }

    $line = 6;

    foreach ($rows as $row) {
        foreach ($row as $column => $value) {
            $sheet->setCellValue("{$column}{$line}", $value);
        }

        $sheet->setCellValue("H{$line}", "=ROUND(G{$line}*0.15, 2)");
        $sheet->setCellValue("I{$line}", "=G{$line}+H{$line}");
        $sheet->setCellValue("L{$line}", "=I{$line}*K{$line}");
        $sheet->setCellValue("N{$line}", "=ROUND(I{$line}/(8*60),2)");
        $sheet->setCellValue("O{$line}", "=M{$line}*N{$line}");
        $sheet->setCellValue("Q{$line}", "=ROUND((I{$line}/8)*1.25, 2)");
        $sheet->setCellValue("S{$line}", "=ROUND((I{$line}/8)*1.5, 2)");
        $sheet->setCellValue("T{$line}", "=(P{$line}*Q{$line})+(R{$line}*S{$line})");
        $sheet->setCellValue("U{$line}", "=L{$line}-O{$line}+T{$line}");
        $sheet->setCellValue("Y{$line}", "=ROUND(U{$line}-V{$line}-W{$line}-X{$line},2)");
        $line++;
    }

    $sheet->setCellValue("E{$line}", 'GRAND TOTAL');
    $path = tempnam(sys_get_temp_dir(), 'nov').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'PAYROLL NOV 2026.xlsx', test: true);
}

it('matches names that differ only by Jr., word order or a small typo, and refuses strangers', function () {
    $romero = novemberSlip($this->first, 'Romero, Ronald V. Jr.');
    $deLeon = novemberSlip($this->first, 'De Leon, Rodulfo A. Jr.');
    $gonzales = novemberSlip($this->first, 'Gonzales, Miles T.');
    novemberSlip($this->first, 'Alegre, James Lie O.');

    $plan = app(PayrollImport::class)->plan(novemberWorkbook([
        ['B' => 1, 'E' => 'ROMERO, RONALD JR. V.', 'G' => 540, 'K' => 9],
        ['B' => 1, 'E' => 'DE LEON, RODOLFO JR. A.', 'G' => 540, 'K' => 9],
        ['B' => 1, 'E' => 'GONZALES, MILES  G.', 'G' => 540, 'K' => 9],
        ['B' => 1, 'E' => 'ASTROLOGO, ENRICO F.', 'C' => 'R', 'G' => 540, 'K' => 9],
    ])->getRealPath(), 2026, 11);

    $rows = collect($plan['halves'][1]['rows'])->keyBy('name');

    expect($rows['ROMERO, RONALD JR. V.'])->toMatchArray(['slip_id' => $romero->id, 'match' => 'exact'])
        ->and($rows['DE LEON, RODOLFO JR. A.'])->toMatchArray(['slip_id' => $deLeon->id, 'match' => 'close'])
        ->and($rows['GONZALES, MILES  G.'])->toMatchArray(['slip_id' => $gonzales->id, 'match' => 'close'])
        ->and($plan['halves'][1]['unmatched'])->toBe([['line' => 9, 'name' => 'ASTROLOGO, ENRICO F.', 'reason' => 'No worker with this name in the payroll']])
        ->and($plan['halves'][1]['not_in_file'])->toBe(['Alegre, James Lie O.']);
});

it('checks the monthly workbook, then fills both halves from it', function () {
    $alegre = novemberSlip($this->first, 'Alegre, James Lie O.');
    $bancale = novemberSlip($this->first, 'Bancale, Melven Jay P.', ['sss_centavos' => 75_000]);
    $alegreLater = novemberSlip($this->second, 'Alegre, James Lie O.');

    $check = $this->post('/payroll/import', ['year' => 2026, 'month' => 11, 'file' => novemberWorkbook([
        ['A' => 'Sanggunian', 'B' => 1, 'C' => 1, 'E' => 'ALEGRE, JAMES LIE O.', 'F' => 'DCCPO', 'G' => 540, 'K' => 9, 'M' => 19, 'Z' => 0, 'AA' => 3],
        ['B' => 1, 'C' => 2, 'E' => 'BANCALE, MELVEN JAY P.', 'F' => 'DCCPO', 'G' => 540, 'K' => 8.5, 'V' => 750, 'W' => 400, 'Z' => 0.5],
        ['B' => 2, 'C' => 'V', 'E' => 'ALEGRE, JAMES LIE O.', 'F' => 'DCCPO', 'G' => 540, 'K' => 10, 'P' => 2],
    ])])->assertOk()->assertSee('Check the payroll workbook for November 2026')->assertSee('V — Voucher')->assertSee('₱5,564.49');

    expect($alegre->fresh()->days_worked)->toEqual(0);

    $this->post('/payroll/import/commit', ['token' => $check->viewData('token')])->assertRedirect()->assertSessionHas('flash.message', '3 payslip(s) were filled in from the file.');

    expect($alegre->fresh())->toMatchArray(['batch_label' => '1', 'specific_station' => 'Sanggunian', 'late_minutes' => 19, 'tardiness' => 3])
        ->and((float) $alegre->fresh()->days_worked)->toBe(9.0)
        ->and($bancale->fresh()->hdmf_centavos)->toBe(40_000)
        ->and($bancale->fresh()->cosPay()['net'])->toBe(412_850)
        ->and($alegreLater->fresh()->batch_label)->toBe('V')
        ->and((float) $alegreLater->fresh()->ot_hours)->toBe(2.0);

    $this->post('/payroll/import/commit', ['token' => $check->viewData('token')])->assertSessionHas('flash.message', 'This check has expired. Upload the file again.');
});

it('skips a row whose deductions exceed its pay and still loads the others', function () {
    $alegre = novemberSlip($this->second, 'Alegre, James Lie O.');
    $bancale = novemberSlip($this->second, 'Bancale, Melven Jay P.');

    $check = $this->post('/payroll/import', ['year' => 2026, 'month' => 11, 'file' => novemberWorkbook([
        ['B' => 2, 'C' => 1, 'E' => 'ALEGRE, JAMES LIE O.', 'G' => 540, 'K' => 10],
        ['B' => 2, 'C' => 2, 'E' => 'BANCALE, MELVEN JAY P.', 'G' => 540, 'X' => 300],
    ])])->assertOk()->assertSee('net pay would be negative');

    $this->post('/payroll/import/commit', ['token' => $check->viewData('token')])->assertSessionHas('flash.message', '1 payslip(s) were filled in from the file.');

    expect($alegre->fresh()->batch_label)->toBe('1')
        ->and($bancale->fresh()->cmpeai_centavos)->toBe(0);
});

it('leaves a half alone when it is no longer a draft', function () {
    $slip = novemberSlip($this->first, 'Alegre, James Lie O.');
    $this->first->forceFill(['status' => PayrollStatus::Approved])->save();

    $check = $this->post('/payroll/import', ['year' => 2026, 'month' => 11, 'file' => novemberWorkbook([
        ['B' => 1, 'E' => 'ALEGRE, JAMES LIE O.', 'G' => 540, 'K' => 9],
    ])])->assertOk()->assertSee("Not in Draft: this half won't be changed", false);

    $this->post('/payroll/import/commit', ['token' => $check->viewData('token')]);

    expect((float) $slip->fresh()->days_worked)->toBe(0.0);
});

it('refuses a file without the payroll columns', function () {
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->setCellValue('A1', 'Hello');
    $path = tempnam(sys_get_temp_dir(), 'bad').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $this->from('/payroll/import')->post('/payroll/import', ['year' => 2026, 'month' => 11, 'file' => new UploadedFile($path, 'bad.xlsx', test: true)])
        ->assertRedirect('/payroll/import')->assertSessionHasErrors('form');
});

it('prints and exports one batch with a summary by station and the four signatories', function () {
    PayslipSetting::current()->update([
        'sheet_prepared_by_name' => 'Ana Cruz', 'sheet_prepared_by_title' => 'HR Staff',
        'sheet_checked_by_name' => 'Ben Reyes', 'sheet_checked_by_title' => 'Clerk III',
        'sheet_reviewed_by_name' => 'Carla Diaz', 'sheet_reviewed_by_title' => 'Acting Chief, HRM Section',
        'sheet_approved_by_name' => 'Dan Lim', 'sheet_approved_by_title' => 'Acting Chief, AdFin Division',
    ]);
    novemberSlip($this->first, 'Alegre, James Lie O.', ['batch_label' => '4', 'station' => 'Mati City', 'days_worked' => 9]);
    novemberSlip($this->first, 'Bancale, Melven Jay P.', ['batch_label' => '2', 'days_worked' => 9]);
    novemberSlip($this->first, 'Cruz, Rey A.', ['batch_label' => 'R', 'days_worked' => 1]);

    $this->get("/payroll/{$this->first->id}/register?batch=4")->assertOk()
        ->assertSee('BATCH 4')->assertSee('ALEGRE, JAMES LIE O.')->assertDontSee('BANCALE')
        ->assertSee('Summary by official station')->assertSee('Checked by:')->assertSee('Ben Reyes')->assertSee('Approved by:');
    $this->get("/payroll/{$this->first->id}/register?batch=R")->assertOk()->assertSee('BATCH R — RESIGNED');
    $this->get("/payroll/{$this->first->id}/register/pdf?batch=4")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $response = $this->get("/payroll/{$this->first->id}/export?batch=4")->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'batch').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $sheet = IOFactory::load($path)->getActiveSheet();

    expect($sheet->getCell('E3')->getValue())->toBe('BATCH 4')
        ->and($sheet->getCell('E6')->getValue())->toBe('ALEGRE, JAMES LIE O.')
        ->and($sheet->getCell('E7')->getValue())->toBe('GRAND TOTAL')
        ->and($sheet->getCell('I9')->getValue())->toBe('Checked by:')
        ->and($sheet->getCell('M11')->getValue())->toBe('CARLA DIAZ');
});

it('exports the whole month in one sheet: 1st half, then 2nd half, with a station summary for each', function () {
    novemberSlip($this->first, 'Alegre, James Lie O.', ['batch_label' => '1', 'days_worked' => 9]);
    novemberSlip($this->first, 'Bancale, Melven Jay P.', ['station' => 'Mati City', 'days_worked' => 9]);
    novemberSlip($this->second, 'Alegre, James Lie O.', ['days_worked' => 10]);

    $response = $this->get('/payroll/monthly/2026/11/export')->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'month').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $book = IOFactory::load($path);
    $sheet = $book->getSheet(0);

    expect($sheet->getTitle())->toBe('NOVEMBER 2026')
        ->and($sheet->getCell('E2')->getValue())->toBe('NOVEMBER 1-30, 2026')
        ->and([$sheet->getCell('B6')->getValue(), $sheet->getCell('D6')->getValue(), $sheet->getCell('E6')->getValue()])->toEqual([1, 1, 'ALEGRE, JAMES LIE O.'])
        ->and([$sheet->getCell('B8')->getValue(), $sheet->getCell('D8')->getValue()])->toEqual([2, 1])
        ->and($sheet->getCell('E9')->getValue())->toBe('GRAND TOTAL')
        ->and($sheet->getCell('Y9')->getCalculatedValue())->toEqual(17_388)
        ->and($sheet->getCell('E11')->getValue())->toBe('Period')
        ->and($sheet->getCell('E13')->getValue())->toBe('DCCPO')
        ->and($sheet->getCell('F13')->getCalculatedValue())->toEqual(5_589)
        ->and($book->getSheet(1)->getTitle())->toStartWith('SUMMARY');
});

it('saves the payroll sheet signatories on the payslip template page', function () {
    $this->get('/payroll/settings')->assertOk()->assertSee('Payroll sheet signatories');

    $this->put('/payroll/settings', ['title' => 'PAYSLIP', 'earning_items' => "Gross\nOvertime Pay", 'deduction_items' => "Late\nSSS", 'sheet_checked_by_name' => '  Ben Reyes ', 'sheet_checked_by_title' => 'Clerk III'])->assertRedirect();

    expect(PayslipSetting::current()->sheet_checked_by_name)->toBe('Ben Reyes')
        ->and(PayslipSetting::current()->sheet_checked_by_title)->toBe('Clerk III');
});
