<?php

namespace App\Support;

use App\Models\Payslip;
use Illuminate\Support\Collection;

/**
 * The batches a payroll half is processed in. Each payslip carries its batch (1, 2, 3, ... as the DTRs
 * come in), and the payroll sheet is printed one batch at a time, as in the office's payroll workbook.
 * Two letters have a meaning of their own: R for a worker who resigned and V for pay settled by voucher.
 */
class PayrollBatch
{
    /** The filter value for payslips without a batch. */
    public const NONE = '-';

    public const MEANINGS = ['R' => 'Resigned', 'V' => 'Voucher'];

    /**
     * "4", or "R — Resigned" for a lettered batch with a meaning.
     */
    public static function label(?string $batch): string
    {
        $batch = trim((string) $batch);

        if ($batch === '') {
            return 'No batch';
        }

        $meaning = self::MEANINGS[strtoupper($batch)] ?? null;

        return $meaning ? "{$batch} — {$meaning}" : $batch;
    }

    /**
     * The sheet heading: "BATCH 4", "BATCH R — RESIGNED", or nothing when all batches are shown.
     */
    public static function title(?string $filter): string
    {
        return match (true) {
            $filter === null || $filter === '' => '',
            $filter === self::NONE => 'NO BATCH',
            default => 'BATCH '.mb_strtoupper(self::label($filter)),
        };
    }

    /**
     * The batch filter from a request value: null for all, NONE for unbatched, else the batch.
     */
    public static function filter(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 20);
    }

    /**
     * @param  Collection<int, Payslip>  $slips
     * @return Collection<int, Payslip>
     */
    public static function apply(Collection $slips, ?string $filter): Collection
    {
        if ($filter === null) {
            return $slips;
        }

        return $slips->filter(fn (Payslip $slip): bool => $filter === self::NONE
            ? trim((string) $slip->batch_label) === ''
            : strcasecmp(trim((string) $slip->batch_label), $filter) === 0)->values();
    }

    /**
     * The batches in use, numbers first in order, then letters, then "no batch", with how many workers each.
     *
     * @param  Collection<int, Payslip>  $slips
     * @return array<string, array{label: string, count: int}> filter value => label and count
     */
    public static function options(Collection $slips): array
    {
        $counts = $slips->countBy(fn (Payslip $slip): string => trim((string) $slip->batch_label) === '' ? self::NONE : mb_strtoupper(trim((string) $slip->batch_label)))->all();

        uksort($counts, fn (string $a, string $b): int => [$a === self::NONE, ! is_numeric($a), is_numeric($a) ? (float) $a : 0, $a] <=> [$b === self::NONE, ! is_numeric($b), is_numeric($b) ? (float) $b : 0, $b]);

        return collect($counts)->mapWithKeys(fn (int $count, string $batch): array => [$batch => ['label' => $batch === self::NONE ? 'No batch' : self::label($batch), 'count' => $count]])->all();
    }
}
