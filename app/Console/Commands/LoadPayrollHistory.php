<?php

namespace App\Console\Commands;

use App\Models\PayrollArchive;
use App\Services\PayrollHistoryImport;
use App\Support\Money;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('hr:load-payroll-history {archive : The payroll archive id (see Payroll records)} {--commit : Create the payrolls. Without it nothing is changed} {--force : With --commit, do not ask first} {--details : List every unmatched row and every payslip that keeps the workbook amounts}')]
#[Description('Load the monthly sheets of an archived payroll workbook into the payroll module (past months Released, the current month Draft)')]
class LoadPayrollHistory extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(PayrollHistoryImport $import): int
    {
        $archive = PayrollArchive::query()->find((int) $this->argument('archive'));

        if ($archive === null) {
            $this->error('No payroll archive with that id.');

            return self::FAILURE;
        }

        $plan = $import->plan($archive);
        $rows = [];

        foreach ($plan as $month) {
            foreach ($month['halves'] as $half => $data) {
                $rows[] = [
                    Carbon::create($month['year'], $month['month'], 1)->format('M Y').' '.($half === 1 ? '1-15' : '16-end'),
                    $data['period_exists'] ? 'exists, skipped' : $data['status'],
                    count($data['rows']),
                    collect($data['rows'])->where('match', 'close')->count(),
                    count($data['unmatched']),
                    $data['recorded'],
                    Money::format($data['file_net']),
                    Money::format($data['net']),
                ];

                if ($this->option('details')) {
                    foreach ($data['unmatched'] as $miss) {
                        $this->line("   {$month['sheet']} row {$miss['line']}: {$miss['name']} — {$miss['reason']}");
                    }

                    foreach ($data['rows'] as $row) {
                        if ($row['match'] === 'close') {
                            $this->line("   {$month['sheet']} row {$row['line']}: {$row['name']} → {$row['employee_name']} (close match)");
                        }
                    }
                }
            }
        }

        $this->table(['Half', 'Will be', 'Payslips', 'Close names', 'Not matched', 'Workbook amounts kept', 'Net (workbook)', 'Net (system)'], $rows);

        if (! $this->option('commit')) {
            $this->info('Nothing was changed. Run again with --commit to create these payrolls.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Create these payrolls on the live data? Take a backup first (php8.5 artisan hr:backup).')) {
            $this->warn('Nothing was changed.');

            return self::FAILURE;
        }

        $result = $import->commit($plan, $archive->name);
        $this->info("Created {$result['periods']} payroll half(s) with {$result['payslips']} payslip(s). No payslip emails were sent.");

        foreach ($result['skipped'] as $line) {
            $this->warn("Skipped {$line}.");
        }

        return self::SUCCESS;
    }
}
