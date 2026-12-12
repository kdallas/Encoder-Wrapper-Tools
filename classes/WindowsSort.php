<?php

/**
 * ASCII-focused approximation of the Windows Shell's StrCmpLogicalW order,
 * used for Explorer-style filename sorting.
 *
 * - Case-insensitive natural sort: digit runs compare numerically, and a run
 *   with more leading zeros sorts first ("02" < "2").
 * - Apostrophe and hyphen are ignorable at the primary level; when two names
 *   tie, the one carrying them sorts after ("A-Movie" > "AMovie").
 * - Remaining punctuation follows Windows' order:
 *   space ! " # $ % & ( ) * , . / : ; ? @ [ \ ] ^ _ ` { | } ~ + < = >
 * - Non-ASCII bytes fall back to byte order after ASCII letters.
 */
class WindowsSort
{
    // Weighted punctuation, in Windows order.
    private const PUNCTUATION = [
        ' '  => 1,
        '!'  => 2,
        '"'  => 3,
        '#'  => 4,
        '$'  => 5,
        '%'  => 6,
        '&'  => 7,
        '('  => 8,
        ')'  => 9,
        '*'  => 10,
        ','  => 11,
        '.'  => 12,
        '/'  => 13,
        ':'  => 14,
        ';'  => 15,
        '?'  => 16,
        '@'  => 17,
        '['  => 18,
        '\\' => 19,
        ']'  => 20,
        '^'  => 21,
        '_'  => 22,
        '`'  => 23,
        '{'  => 24,
        '|'  => 25,
        '}'  => 26,
        '~'  => 27,
        '+'  => 28,
        '<'  => 29,
        '='  => 30,
        '>'  => 31,
    ];

    // Ignorable at the primary level; only used by the secondary comparison.
    private const IGNORABLE = [
        "'" => 2000,
        '-' => 2001,
    ];

    public static function compare($a, $b)
    {
        $primary = self::comparePrimary($a, $b);
        if ($primary !== 0) {
            return $primary;
        }

        return self::compareSecondary($a, $b);
    }

    private static function comparePrimary($a, $b)
    {
        $i = 0;
        $j = 0;
        $lenA = strlen($a);
        $lenB = strlen($b);

        while (true) {
            while ($i < $lenA && isset(self::IGNORABLE[$a[$i]])) {
                $i++;
            }
            while ($j < $lenB && isset(self::IGNORABLE[$b[$j]])) {
                $j++;
            }

            if ($i >= $lenA || $j >= $lenB) {
                if ($i >= $lenA && $j >= $lenB) {
                    return 0;
                }
                return $i >= $lenA ? -1 : 1;
            }

            $ca = $a[$i];
            $cb = $b[$j];

            if (self::isDigit($ca) && self::isDigit($cb)) {
                $runA = self::digitRun($a, $i);
                $runB = self::digitRun($b, $j);
                $cmp = self::compareDigitRuns($runA, $runB);
                if ($cmp !== 0) {
                    return $cmp;
                }
                $i += strlen($runA);
                $j += strlen($runB);
                continue;
            }

            $wa = self::weight($ca);
            $wb = self::weight($cb);
            if ($wa !== $wb) {
                return $wa < $wb ? -1 : 1;
            }
            $i++;
            $j++;
        }
    }

    private static function compareSecondary($a, $b)
    {
        $lenA = strlen($a);
        $lenB = strlen($b);
        $max = max($lenA, $lenB);

        for ($i = 0; $i < $max; $i++) {
            if ($i >= $lenA) {
                return -1;
            }
            if ($i >= $lenB) {
                return 1;
            }

            $wa = self::weight($a[$i]);
            $wb = self::weight($b[$i]);
            if ($wa !== $wb) {
                return $wa < $wb ? -1 : 1;
            }
        }

        return 0;
    }

    private static function isDigit($ch)
    {
        return $ch >= '0' && $ch <= '9';
    }

    private static function digitRun($s, $start)
    {
        $len = strlen($s);
        $end = $start;
        while ($end < $len && self::isDigit($s[$end])) {
            $end++;
        }
        return substr($s, $start, $end - $start);
    }

    private static function compareDigitRuns($a, $b)
    {
        $sigA = ltrim($a, '0');
        $sigB = ltrim($b, '0');

        // Longer significant part means a larger number.
        if (strlen($sigA) !== strlen($sigB)) {
            return strlen($sigA) < strlen($sigB) ? -1 : 1;
        }

        $cmp = strcmp($sigA, $sigB);
        if ($cmp !== 0) {
            return $cmp < 0 ? -1 : 1;
        }

        // Same value: fewer leading zeros sorts first ("02" < "2").
        if (strlen($a) !== strlen($b)) {
            return strlen($a) > strlen($b) ? -1 : 1;
        }

        return 0;
    }

    private static function weight($ch)
    {
        $ord = ord($ch);

        if ($ord >= 48 && $ord <= 57) {
            return 40; // digits; runs are compared numerically in the primary pass
        }

        if ($ord >= 65 && $ord <= 90) { // A-Z
            return 1000 + ($ord - 65) * 2;
        }

        if ($ord >= 97 && $ord <= 122) { // a-z
            return 1000 + ($ord - 97) * 2;
        }

        if (isset(self::IGNORABLE[$ch])) {
            return self::IGNORABLE[$ch];
        }

        if (isset(self::PUNCTUATION[$ch])) {
            return self::PUNCTUATION[$ch];
        }

        // Non-ASCII fallback: after ASCII letters, in byte order.
        return 5000 + $ord;
    }
}
