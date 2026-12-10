<?php
declare(strict_types=1);
namespace BillCraft\Tests\Unit;
use BillCraft\Inventory\FifoCosting;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    exit('Forbidden');
}

final class FifoCostingTest extends TestCase
{
    public function testConsumesOldestLayerFirst(): void
    {
        $r=FifoCosting::consume([
            ['quantity'=>5,'unitCost'=>10,'receivedAt'=>'2026-04-02'],
            ['quantity'=>10,'unitCost'=>12,'receivedAt'=>'2026-04-10'],
        ],8);
        self::assertSame(86.0,$r['cost']); self::assertSame(7.0,$r['remaining'][0]['quantity']);
    }
    public function testInsufficientStockIsRejected(): void
    { $this->expectException(RuntimeException::class); FifoCosting::consume([['quantity'=>2,'unitCost'=>5,'receivedAt'=>'2026-04-01']],3); }
}
