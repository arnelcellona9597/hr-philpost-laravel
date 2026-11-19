<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Matches a name as typed in a payroll workbook ("ROMERO, RONALD JR. V.") to a person on file
 * ("Romero, Ronald V. Jr."): the same words in any order without Jr./Sr./II-IV, else the only person
 * with that surname when the rest is similar, else the closest name. Used by the payroll imports.
 */
class NameMatcher
{
    private const SUFFIXES = ['JR', 'SR', 'II', 'III', 'IV'];

    /** @var array<string, list<string>> */
    private static array $tokens = [];

    /**
     * Capitals, letters only, without Jr./Sr./II-IV.
     *
     * @return list<string>
     */
    public static function tokens(string $name): array
    {
        if (isset(self::$tokens[$name])) {
            return self::$tokens[$name];
        }

        if (count(self::$tokens) > 20_000) {
            self::$tokens = [];
        }

        $words = preg_split('/\s+/', trim(preg_replace('/[^A-Z]+/', ' ', mb_strtoupper(strtr($name, ['ñ' => 'n', 'Ñ' => 'N'])))), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return self::$tokens[$name] = array_values(array_filter($words, fn (string $word): bool => ! in_array($word, self::SUFFIXES, true)));
    }

    /**
     * @template T
     *
     * @param  Collection<int, T>  $people  those not matched yet
     * @param  callable(T): string  $nameOf
     * @return array{0: T|null, 1: string} the person and "exact" or "close", or null and "none"
     */
    public static function match(string $name, Collection $people, callable $nameOf): array
    {
        $sorted = self::sorted($name);
        $exact = $people->filter(fn ($person): bool => self::sorted($nameOf($person)) === $sorted);

        if ($exact->count() === 1) {
            return [$exact->first(), 'exact'];
        }

        $surname = self::tokens(explode(',', $name)[0]);
        $sameSurname = $people->filter(fn ($person): bool => self::tokens(explode(',', $nameOf($person))[0]) === $surname);
        $key = implode(' ', self::tokens($name));
        $score = function ($person) use ($key, $nameOf): float {
            similar_text($key, implode(' ', self::tokens($nameOf($person))), $percent);

            return $percent;
        };

        if ($sameSurname->count() === 1 && $score($sameSurname->first()) >= 70) {
            return [$sameSurname->first(), 'close'];
        }

        $pool = $sameSurname->count() > 1 ? $sameSurname : $people;
        $best = null;
        $bestScore = -1.0;

        foreach ($pool as $person) {
            $personScore = $score($person);

            if ($personScore > $bestScore) {
                [$best, $bestScore] = [$person, $personScore];
            }
        }

        if ($best !== null && $bestScore >= ($sameSurname->count() > 1 ? 80 : 88)) {
            return [$best, 'close'];
        }

        return [null, 'none'];
    }

    /**
     * @return list<string>
     */
    private static function sorted(string $name): array
    {
        $tokens = self::tokens($name);
        sort($tokens);

        return $tokens;
    }
}
