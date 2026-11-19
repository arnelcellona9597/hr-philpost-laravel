<?php

namespace App\Console\Commands;

use App\Models\PayrollArchive;
use App\Models\PayrollArchiveSheet;
use App\Services\PayrollArchiveService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\IOFactory;

#[Signature('hr:archive-payroll-workbook {file : The payroll workbook (.xlsx)} {--name= : How the archive is named on the site} {--commit : Save it. Without it, only list the sheets that would be kept}')]
#[Description('Keep a payroll workbook as it is (file, values and formulas) under Payroll records; one sheet is read at a time')]
class ArchivePayrollWorkbook extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(PayrollArchiveService $archives): int
    {
        $path = (string) $this->argument('file');

        if (! is_file($path)) {
            $this->error("No file at {$path}.");

            return self::FAILURE;
        }

        $hash = hash_file('sha256', $path);

        if ($existing = PayrollArchive::query()->where('sha256', $hash)->first()) {
            $this->warn("This exact file is already archived as “{$existing->name}” (#{$existing->id}). Nothing was changed.");

            return self::SUCCESS;
        }

        if (! $this->option('commit')) {
            $this->line('Sheets in the file: '.implode(', ', IOFactory::createReader('Xlsx')->listWorksheetNames($path)));
            $this->info('Run again with --commit to archive it. Visible monthly, differential, summary and absences/tardiness sheets are kept; hidden working sheets are skipped.');

            return self::SUCCESS;
        }

        $archive = $archives->store($path, basename($path), null, $this->option('name') ?: null, null, function (string $sheet, ?string $kind): void {
            $this->line(sprintf('  %-30s %s', $sheet, $kind ? PayrollArchiveSheet::KINDS[$kind] : 'skipped'));
        });

        $this->info("Archived as “{$archive->name}” (#{$archive->id}) with {$archive->sheets()->count()} sheet(s).");

        return self::SUCCESS;
    }
}
