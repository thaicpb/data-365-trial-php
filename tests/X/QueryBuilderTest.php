<?php

declare(strict_types=1);

namespace Tests\X;

use PHPUnit\Framework\TestCase;

class QueryBuilderTest extends TestCase
{
    // --- single sub-keyword ---

    public function testSingleWordNoSpace(): void
    {
        $this->assertSame('"3D恐竜迷路"', buildXQuery(['3D恐竜迷路']));
    }

    public function testTwoWords(): void
    {
        $this->assertSame('("ラグーナ" "恐竜")', buildXQuery(['ラグーナ 恐竜']));
    }

    public function testThreeWords(): void
    {
        $this->assertSame('("ラグーナ" "テーマ" "パーク")', buildXQuery(['ラグーナ テーマ パーク']));
    }

    // --- multiple sub-keywords joined with OR ---

    public function testFullSpecExample(): void
    {
        $this->assertSame(
            '("ラグーナ" "恐竜") OR ("ラグナシア" "恐竜") OR ("ラグーナ" "ダイナソー") OR ("ラグーナテンボス" "恐竜") OR "3D恐竜迷路"',
            buildXQuery(['ラグーナ 恐竜', 'ラグナシア 恐竜', 'ラグーナ ダイナソー', 'ラグーナテンボス 恐竜', '3D恐竜迷路'])
        );
    }

    public function testTwoMultiWordSubKeywordsOrJoined(): void
    {
        $this->assertSame(
            '("ラグーナ" "恐竜") OR ("ラグナシア" "恐竜")',
            buildXQuery(['ラグーナ 恐竜', 'ラグナシア 恐竜'])
        );
    }

    // --- exclude keywords ---

    public function testExcludeSingleWord(): void
    {
        $this->assertSame('("ラグーナ" "恐竜") -"spam"', buildXQuery(['ラグーナ 恐竜'], ['spam']));
    }

    public function testExcludeMultiWord(): void
    {
        $this->assertSame('("ラグーナ" "恐竜") -("bar" "baz")', buildXQuery(['ラグーナ 恐竜'], ['bar baz']));
    }

    public function testMultipleExcludes(): void
    {
        $this->assertSame(
            '("ラグーナ" "恐竜") -"spam" -("bar" "baz")',
            buildXQuery(['ラグーナ 恐竜'], ['spam', 'bar baz'])
        );
    }

    // --- empty / whitespace handling ---

    public function testEmptyIncludeKeywordsIgnored(): void
    {
        $this->assertSame('"3D恐竜迷路"', buildXQuery(['', '3D恐竜迷路', '   ']));
    }

    public function testEmptyExcludeKeywordsIgnored(): void
    {
        $this->assertSame('("ラグーナ" "恐竜") -"spam"', buildXQuery(['ラグーナ 恐竜'], ['spam', '', '   ']));
    }

    public function testExtraSpacesBetweenWordsCollapsed(): void
    {
        $this->assertSame('("ラグーナ" "恐竜")', buildXQuery(['ラグーナ  恐竜']));
    }
}
