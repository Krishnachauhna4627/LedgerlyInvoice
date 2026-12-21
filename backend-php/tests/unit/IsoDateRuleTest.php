<?php

use App\Validation\LedgerlyRules;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * iso_date accepts only real calendar days: MySQL (non-strict) would store 2026-02-30 as 0000-00-00,
 * which then drops out of every date-filtered list and report.
 *
 * @internal
 */
final class IsoDateRuleTest extends CIUnitTestCase
{
    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function dates(): iterable
    {
        yield 'normal day' => ['2026-12-21', true];
        yield 'leap day in a leap year' => ['2024-02-29', true];
        yield 'last day of the year' => ['2026-12-31', true];
        yield '30 February' => ['2026-02-30', false];
        yield '31 February' => ['2026-02-31', false];
        yield '29 February, not a leap year' => ['2026-02-29', false];
        yield '31 April' => ['2026-04-31', false];
        yield 'month 13' => ['2026-13-01', false];
        yield 'month 00' => ['2026-00-10', false];
        yield 'day 00' => ['2026-12-00', false];
        yield 'all zeros' => ['0000-00-00', false];
        yield 'year 0000' => ['0000-01-01', false];
        yield 'two-digit year' => ['26-12-01', false];
        yield 'with time' => ['2026-12-01T10:00:00', false];
        yield 'trailing newline' => ["2026-12-01\n", false];
        yield 'day first' => ['21-12-2026', false];
        yield 'empty' => ['', false];
        yield 'null without nullable' => [null, false];
        yield 'number' => [20261221, false];
    }

    #[DataProvider('dates')]
    public function testIsoDate(mixed $value, bool $valid): void
    {
        $this->assertSame($valid, (new LedgerlyRules())->iso_date($value));
    }

    public function testNullableAllowsNullOnly(): void
    {
        $rules = new LedgerlyRules();

        $this->assertTrue($rules->iso_date(null, 'nullable'));
        $this->assertFalse($rules->iso_date('2026-02-30', 'nullable'));
        $this->assertTrue($rules->iso_date('2026-02-28', 'nullable'));
    }
}
