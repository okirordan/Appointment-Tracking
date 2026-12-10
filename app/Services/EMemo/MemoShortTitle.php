<?php

namespace App\Services\EMemo;

/**
 * The short role title beside a name on a memo: "Aneru – ITO". Officer grades
 * are abbreviated from the post itself, so a Senior IT Officer is always SITO
 * whatever short name the title directory holds. Other posts use their short
 * name from the directory (C/LEIT), or their title without its specialism.
 */
class MemoShortTitle
{
    /** For TO and THRU, where a name comes first: a commissioner without a short name is "C/Basic Education" or "AC/Library Services". */
    public static function brief(string $title, ?string $label = null): string
    {
        return preg_replace(['/^Assistant Commissioner\s+[–—-]\s+/iu', '/^Commissioner\s+[–—-]\s+/iu'], ['AC/', 'C/'], (string) self::for($title, $label));
    }

    public static function for(?string $title, ?string $label = null): ?string
    {
        $title = trim((string) $title);
        if ($title === '') {
            return filled($label) ? trim((string) $label) : null;
        }
        if (preg_match('/^(Ag\.|Acting)\s+(.+)$/iu', $title, $acting) === 1) {
            return 'Ag. '.self::for($acting[2], $label);
        }

        $base = trim(preg_split('/\s+[–—-]\s+/u', $title, 2)[0]);
        $grade = preg_replace('/\b(Information\s+(and\s+Communications?\s+)?Technology|ICT)\b/iu', 'IT', $base);
        if (preg_match('/^(?:[\p{L}]+ ){1,4}Officer$/u', $grade) === 1 || preg_match('/^(?:(?:Principal|Senior) )?Assistant Secretary$/iu', $grade) === 1) {
            return implode('', array_map(
                // Keep IT and TVET whole; every other word gives its first letter.
                fn (string $word) => preg_match('/^\p{Lu}{2,}$/u', $word) === 1 ? $word : mb_strtoupper(mb_substr($word, 0, 1)),
                explode(' ', $grade),
            ));
        }
        if (filled($label) && mb_strlen(trim((string) $label)) < mb_strlen($title)) {
            return trim((string) $label);
        }

        // "Commissioner" alone would not say which one.
        return preg_match('/Commissioner$/iu', $base) === 1 ? $title : $base;
    }
}
