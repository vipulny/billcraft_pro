<?php
declare(strict_types=1);
namespace BillCraft\Tests\Unit;
use BillCraft\Support\FinancialYear;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    exit('Forbidden');
}

final class FinancialYearTest extends TestCase
{
    public function testFinancialYearAcrossAprilBoundary(): void
    { self::assertSame('2026-27',FinancialYear::fromDate(new DateTimeImmutable('2026-04-01'))); self::assertSame('2025-26',FinancialYear::fromDate(new DateTimeImmutable('2026-03-31'))); }
}
