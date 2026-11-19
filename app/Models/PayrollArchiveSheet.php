<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One sheet of an archived payroll workbook. `cells` holds every non-empty cell as
 * row => [column => ['v' => value as Excel last showed it, 'f' => formula, 't' => displayed text]],
 * so the sheet can be shown and rebuilt without the original file.
 *
 * @phpstan-type Cell array{v: mixed, f?: string, t?: string}
 */
#[Fillable(['archive_id', 'name', 'kind', 'year', 'month', 'position', 'row_count', 'column_count', 'header_row', 'formula_count', 'cells', 'merges'])]
class PayrollArchiveSheet extends Model
{
    public const KINDS = [
        'monthly' => 'Monthly payroll',
        'differential' => 'Wage differential',
        'summary' => 'Summary',
        'attendance' => 'Absences and tardiness',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cells' => 'array',
            'merges' => 'array',
            'year' => 'integer',
            'month' => 'integer',
            'header_row' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<PayrollArchive, $this>
     */
    public function archive(): BelongsTo
    {
        return $this->belongsTo(PayrollArchive::class, 'archive_id');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? 'Sheet';
    }

    /**
     * "October 2026", or null for a sheet not tied to one month.
     */
    public function monthLabel(): ?string
    {
        return $this->year && $this->month ? Carbon::create($this->year, $this->month, 1)->format('F Y') : null;
    }
}
