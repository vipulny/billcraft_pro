<?php
declare(strict_types=1);
namespace BillCraft\Tests\Unit;
use BillCraft\Accounting\JournalValidator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    exit('Forbidden');
}

final class JournalValidatorTest extends TestCase
{
    public function testBalancedJournalIsAccepted(): void
    {
        $result=JournalValidator::validate([
            ['accountId'=>1,'debit'=>1180,'credit'=>0],
            ['accountId'=>2,'debit'=>0,'credit'=>1000],
            ['accountId'=>3,'debit'=>0,'credit'=>180],
        ]);
        self::assertSame(1180.0,$result['debit']); self::assertSame(1180.0,$result['credit']);
    }
    public function testUnbalancedJournalIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JournalValidator::validate([['accountId'=>1,'debit'=>100,'credit'=>0],['accountId'=>2,'debit'=>0,'credit'=>99]]);
    }
    public function testLineCannotContainBothDebitAndCredit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JournalValidator::validate([['accountId'=>1,'debit'=>10,'credit'=>5],['accountId'=>2,'debit'=>0,'credit'=>15]]);
    }
}
