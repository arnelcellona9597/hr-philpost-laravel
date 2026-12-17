<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * COS contracts are organised by semester (1st: January-June, 2nd: July-December). A semester keeps the
     * defaults its contracts are issued with and can be closed, which makes it a read-only archive.
     * Existing contracts are placed in the semester their term starts in.
     */
    public function up(): void
    {
        Schema::create('contract_semesters', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('semester');
            $table->date('term_start');
            $table->date('term_end');
            $table->foreignId('template_id')->nullable()->constrained('contract_templates')->nullOnDelete();
            $table->string('wage_order', 255)->nullable();
            $table->unsignedTinyInteger('premium_percent')->nullable();
            $table->string('status', 10)->default('Open')->index();
            $table->text('notes')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['year', 'semester']);
        });

        Schema::table('contracts', function (Blueprint $table): void {
            $table->foreignId('semester_id')->nullable()->after('template_id')->constrained('contract_semesters')->restrictOnDelete();
        });

        $now = now();

        foreach (DB::table('contracts')->select('id', 'term_start')->orderBy('id')->get() as $contract) {
            $start = Carbon::parse($contract->term_start);
            $semester = $start->month <= 6 ? 1 : 2;
            $id = DB::table('contract_semesters')->where('year', $start->year)->where('semester', $semester)->value('id')
                ?? DB::table('contract_semesters')->insertGetId([
                    'year' => $start->year,
                    'semester' => $semester,
                    'term_start' => Carbon::create($start->year, $semester === 1 ? 1 : 7, 1)->toDateString(),
                    'term_end' => Carbon::create($start->year, $semester === 1 ? 6 : 12, 1)->endOfMonth()->toDateString(),
                    'status' => 'Open',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            DB::table('contracts')->where('id', $contract->id)->update(['semester_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('semester_id');
        });

        Schema::dropIfExists('contract_semesters');
    }
};
