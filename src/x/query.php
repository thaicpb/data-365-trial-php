<?php

declare(strict_types=1);

/**
 * Build an X (Twitter) search query from include/exclude keyword lists.
 *
 * For each comma-separated sub-keyword:
 *   - Split by space into individual words
 *   - Quote each word individually
 *   - If multiple words → wrap in parentheses: ("word1" "word2")
 *   - If single word   → just quote: "word"
 * Combine all sub-keyword groups with OR.
 *
 * Exclude keywords follow the same quoting/grouping rules, prefixed with -.
 *
 * Example:
 *   keywords       = ['ラグーナ 恐竜', 'ラグナシア 恐竜', '3D恐竜迷路']
 *   ignoreKeywords = ['spam']
 *   → ("ラグーナ" "恐竜") OR ("ラグナシア" "恐竜") OR "3D恐竜迷路" -"spam"
 */
function buildXQuery(array $keywords, array $ignoreKeywords = []): string
{
    $toPhrase = function (string $kw): string {
        $words = array_values(array_filter(
            array_map('trim', explode(' ', $kw)),
            fn($w) => $w !== ''
        ));
        $quoted = array_map(fn($w) => '"' . $w . '"', $words);
        return count($quoted) === 1 ? $quoted[0] : '(' . implode(' ', $quoted) . ')';
    };

    $includeParts = [];
    foreach ($keywords as $kw) {
        $kw = trim($kw);
        if ($kw === '') {
            continue;
        }
        $includeParts[] = $toPhrase($kw);
    }

    $excludeParts = [];
    foreach ($ignoreKeywords as $kw) {
        $kw = trim($kw);
        if ($kw === '') {
            continue;
        }
        $excludeParts[] = '-' . $toPhrase($kw);
    }

    $parts = array_filter(array_merge(
        [implode(' OR ', $includeParts)],
        $excludeParts
    ));

    return implode(' ', $parts);
}
