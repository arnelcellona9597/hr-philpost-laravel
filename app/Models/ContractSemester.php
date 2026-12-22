<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A semester of COS contracts: the 1st (January-June) or 2nd (July-December) of a year. It carries the
 * defaults its contracts are issued with, and once closed its contracts are a read-only archive.
 */
#[Fillable(['year', 'semester', 'term_start', 'term_end', 'template_id', 'wage_order', 'premium_percent', 'notes'])]
class ContractSemester extends Model
{
    use Audited;

    public const OPEN = 'Open';

    public const CLOSED = 'Closed';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'semester' => 'integer',
            'term_start' => 'date:Y-m-d',
            'term_end' => 'date:Y-m-d',
            'premium_percent' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * The usual dates of a semester: January 1 to June 30, or July 1 to December 31.
     *
     * @return array{year: int, semester: int, term_start: string, term_end: string}
     */
    public static function defaultsFor(int $year, int $semester): array
    {
        return [
            'year' => $year,
            'semester' => $semester,
            'term_start' => Carbon::create($year, $semester === 1 ? 1 : 7, 1)->toDateString(),
            'term_end' => Carbon::create($year, $semester === 1 ? 6 : 12, 1)->endOfMonth()->toDateString(),
        ];
    }

    /**
     * The semester a date falls in, created with the usual dates if there is none yet.
     */
    public static function forDate(string $date, bool $create = true): self
    {
        $day = Carbon::parse($date);
        $semester = $day->month <= 6 ? 1 : 2;
        $found = self::query()->where('year', $day->year)->where('semester', $semester)->first();

        if ($found !== null) {
            return $found;
        }

        // Not saved when only checking: the semester is created when the contract is issued.
        return $create ? self::query()->create(self::defaultsFor($day->year, $semester)) : new self(self::defaultsFor($day->year, $semester));
    }

    /**
     * "1st Semester 2027".
     *
     * @return Attribute<string, never>
     */
    protected function label(): Attribute
    {
        return Attribute::get(fn (): string => ($this->semester === 1 ? '1st' : '2nd').' Semester '.$this->year);
    }

    /**
     * "January – June 2027", from the semester's own dates.
     *
     * @return Attribute<string, never>
     */
    protected function months(): Attribute
    {
        return Attribute::get(fn (): string => $this->term_start->format('F').' – '.$this->term_end->format('F Y'));
    }

    public function isClosed(): bool
    {
        return $this->status === self::CLOSED;
    }

    /**
     * True when a contract's dates fit inside this semester.
     */
    public function covers(string $termStart, string $termEnd): bool
    {
        return $termStart >= $this->term_start->toDateString() && $termEnd <= $this->term_end->toDateString();
    }

    /**
     * Contracts stay for the record, so a semester with contracts is kept.
     */
    public function deleteBlocker(): ?string
    {
        $count = $this->contracts()->count();

        return $count > 0 ? "This semester has {$count} contract(s), so it is kept for the record." : null;
    }

    /**
     * @return HasMany<Contract, $this>
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class, 'semester_id');
    }

    /**
     * @return BelongsTo<ContractTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ContractTemplate::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
