<?php

declare(strict_types=1);

require __DIR__ . '/query.php';

$pass = 0;
$fail = 0;

function test(string $description, string $expected, string $actual): void
{
    global $pass, $fail;
    if ($expected === $actual) {
        echo "\033[32m  PASS\033[0m  {$description}\n";
        $pass++;
    } else {
        echo "\033[31m  FAIL\033[0m  {$description}\n";
        echo "         Expected : {$expected}\n";
        echo "         Actual   : {$actual}\n";
        $fail++;
    }
}

echo "\nbuildXQuery() — test cases\n";
echo str_repeat('─', 70) . "\n";

// --- single sub-keyword ---

test(
    'single word (no space) → "word"',
    '"3D恐竜迷路"',
    buildXQuery(['3D恐竜迷路'])
);

test(
    'two words → ("word1" "word2")',
    '("ラグーナ" "恐竜")',
    buildXQuery(['ラグーナ 恐竜'])
);

test(
    'three words → ("w1" "w2" "w3")',
    '("ラグーナ" "テーマ" "パーク")',
    buildXQuery(['ラグーナ テーマ パーク'])
);

// --- multiple sub-keywords joined with OR ---

test(
    'full example from spec (5 sub-keywords → OR)',
    '("ラグーナ" "恐竜") OR ("ラグナシア" "恐竜") OR ("ラグーナ" "ダイナソー") OR ("ラグーナテンボス" "恐竜") OR "3D恐竜迷路"',
    buildXQuery(['ラグーナ 恐竜', 'ラグナシア 恐竜', 'ラグーナ ダイナソー', 'ラグーナテンボス 恐竜', '3D恐竜迷路'])
);

test(
    'two multi-word sub-keywords → OR',
    '("ラグーナ" "恐竜") OR ("ラグナシア" "恐竜")',
    buildXQuery(['ラグーナ 恐竜', 'ラグナシア 恐竜'])
);

// --- exclude keywords ---

test(
    'exclude single word → -"word"',
    '("ラグーナ" "恐竜") -"spam"',
    buildXQuery(['ラグーナ 恐竜'], ['spam'])
);

test(
    'exclude multi-word → -("w1" "w2")',
    '("ラグーナ" "恐竜") -("bar" "baz")',
    buildXQuery(['ラグーナ 恐竜'], ['bar baz'])
);

test(
    'multiple excludes',
    '("ラグーナ" "恐竜") -"spam" -("bar" "baz")',
    buildXQuery(['ラグーナ 恐竜'], ['spam', 'bar baz'])
);

// --- empty / whitespace handling ---

test(
    'empty string in keywords is ignored',
    '"3D恐竜迷路"',
    buildXQuery(['', '3D恐竜迷路', '   '])
);

test(
    'empty string in ignore keywords is ignored',
    '("ラグーナ" "恐竜") -"spam"',
    buildXQuery(['ラグーナ 恐竜'], ['spam', '', '   '])
);

test(
    'extra spaces between words are collapsed',
    '("ラグーナ" "恐竜")',
    buildXQuery(['ラグーナ  恐竜'])
);

echo str_repeat('─', 70) . "\n";
$total = $pass + $fail;
echo "Results: \033[32m{$pass}/{$total} passed\033[0m";
if ($fail > 0) {
    echo ", \033[31m{$fail} failed\033[0m";
}
echo "\n\n";

exit($fail > 0 ? 1 : 0);
