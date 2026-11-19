<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A payroll workbook from the office, kept as it was: the original file on the private disk and each
 * included sheet's cells in {@see PayrollArchiveSheet}.
 */
#[Fillable(['name', 'original_filename', 'path', 'size_bytes', 'sha256', 'uploaded_by', 'notes'])]
class PayrollArchive extends Model
{
    use Audited;

    protected static function booted(): void
    {
        static::deleted(function (PayrollArchive $archive): void {
            Storage::disk('local')->delete($archive->path);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }

    /**
     * @return HasMany<PayrollArchiveSheet, $this>
     */
    public function sheets(): HasMany
    {
        return $this->hasMany(PayrollArchiveSheet::class, 'archive_id')->orderBy('position');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
