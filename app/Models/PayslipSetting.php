<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\IsSingleton;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['title', 'company_name', 'address_lines', 'show_logo', 'currency_symbol', 'earning_items', 'deduction_items', 'shown_fields', 'prepared_by_name', 'prepared_by_title', 'certified_by_name', 'certified_by_title', 'footer_note', 'paper_size', 'sheet_prepared_by_name', 'sheet_prepared_by_title', 'sheet_checked_by_name', 'sheet_checked_by_title', 'sheet_reviewed_by_name', 'sheet_reviewed_by_title', 'sheet_approved_by_name', 'sheet_approved_by_title'])]
class PayslipSetting extends Model
{
    /** The payroll sheet's signature blocks, in the order they are printed. */
    public const SHEET_SIGNATORIES = ['prepared' => 'Prepared by:', 'checked' => 'Checked by:', 'reviewed' => 'Reviewed by:', 'approved' => 'Approved by:'];

    use Audited, IsSingleton;

    /**
     * Values for the row created on a fresh install.
     *
     * @return array<string, mixed>
     */
    protected static function defaultValues(): array
    {
        return [
            'earning_items' => ['Gross', 'Overtime Pay'],
            'deduction_items' => ['Late', 'SSS', 'HDMF', 'CMPEAI'],
            'shown_fields' => [
                'employee_id' => true,
                'position' => true,
                'station' => true,
                'classification' => true,
                'tin' => false,
                'sss' => false,
                'philhealth' => false,
                'pagibig' => false,
            ],
            'prepared_by_title' => 'HR Officer',
            'certified_by_title' => 'Head of Office',
            'footer_note' => 'This is a system-generated payslip. Please report any discrepancy to the HR office.',
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'show_logo' => 'boolean',
            'earning_items' => 'array',
            'deduction_items' => 'array',
            'shown_fields' => 'array',
        ];
    }
}
