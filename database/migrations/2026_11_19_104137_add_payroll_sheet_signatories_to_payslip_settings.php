<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The four people who sign the COS payroll sheet, as on the office's payroll workbook: prepared,
     * checked, reviewed and approved by. Payslips keep their own prepared/certified signatories.
     */
    public function up(): void
    {
        Schema::table('payslip_settings', function (Blueprint $table): void {
            foreach (['prepared', 'checked', 'reviewed', 'approved'] as $role) {
                $table->string("sheet_{$role}_by_name", 120)->nullable();
                $table->string("sheet_{$role}_by_title", 120)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('payslip_settings', function (Blueprint $table): void {
            foreach (['prepared', 'checked', 'reviewed', 'approved'] as $role) {
                $table->dropColumn(["sheet_{$role}_by_name", "sheet_{$role}_by_title"]);
            }
        });
    }
};
