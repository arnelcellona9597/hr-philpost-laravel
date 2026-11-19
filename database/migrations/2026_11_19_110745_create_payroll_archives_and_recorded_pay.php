<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payroll records: the office's payroll workbooks kept as they are (the original file plus every
     * sheet's cells, values and formulas) so each month can be read and downloaded on the site. Payslips
     * loaded from such a workbook keep the amounts the workbook recorded when they differ from today's
     * computation (older months paid overtime without the 25% premium, March had three periods).
     */
    public function up(): void
    {
        Schema::create('payroll_archives', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('original_filename', 255);
            $table->string('path', 255);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('sha256', 64);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_archive_sheets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('archive_id')->constrained('payroll_archives')->cascadeOnDelete();
            $table->string('name', 64);
            $table->string('kind', 20);
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedTinyInteger('month')->nullable();
            $table->unsignedSmallInteger('position');
            $table->unsignedInteger('row_count');
            $table->unsignedSmallInteger('column_count');
            $table->unsignedInteger('header_row')->nullable();
            $table->unsignedInteger('formula_count')->default(0);
            $table->longText('cells');
            $table->text('merges')->nullable();
            $table->timestamps();
            $table->index(['year', 'month']);
        });

        Schema::table('payslips', function (Blueprint $table): void {
            $table->text('recorded_pay')->nullable()->after('regional_minimum_centavos');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table): void {
            $table->dropColumn('recorded_pay');
        });

        Schema::dropIfExists('payroll_archive_sheets');
        Schema::dropIfExists('payroll_archives');
    }
};
