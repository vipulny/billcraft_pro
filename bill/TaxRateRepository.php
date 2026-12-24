<?php
declare(strict_types=1);
namespace BillCraft\Tax;

use DateTimeImmutable;
use PDO;
use InvalidArgumentException;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"ok":false,"error":"Forbidden"}');
}

final class TaxRateRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function ensureSchema(): void
    {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS bc_tax_rates (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            tax_type VARCHAR(24) NOT NULL DEFAULT 'GST',
            hsn_sac VARCHAR(16) NOT NULL DEFAULT '',
            rate DECIMAL(7,3) NOT NULL,
            cess_rate DECIMAL(7,3) NOT NULL DEFAULT 0,
            effective_from DATE NOT NULL,
            effective_to DATE NULL,
            financial_year VARCHAR(10) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY ix_bc_tax_rate_lookup(tax_type,hsn_sac,effective_from,effective_to,financial_year)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function add(string $fy, string $hsn, float $rate, string $from, ?string $to = null, float $cess = 0): int
    {
        $cleanHsn = trim($hsn);
        if ($cleanHsn === '' || strlen($cleanHsn) > 16) {
            throw new InvalidArgumentException('मान्य HSN/SAC कोड (अधिकतम 16 अक्षर) दर्ज करें।');
        }
        foreach ([$from, $to] as $date) {
            if ($date !== null) {
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if ($d === false || $d->format('Y-m-d') !== $date) {
                    throw new InvalidArgumentException('Tax effective date YYYY-MM-DD होनी चाहिए।');
                }
            }
        }
        if (!is_finite($rate) || $rate < 0 || $rate > 100 || !is_finite($cess) || $cess < 0 || $cess > 100 || ($to !== null && $to < $from)) {
            throw new InvalidArgumentException('GST/cess rate या effective date मान्य नहीं है।');
        }
        $q = $this->pdo->prepare("INSERT INTO bc_tax_rates(tax_type,hsn_sac,rate,cess_rate,effective_from,effective_to,financial_year) VALUES('GST',?,?,?,?,?,?)");
        $q->execute([$cleanHsn, number_format($rate, 3, '.', ''), number_format($cess, 3, '.', ''), $from, $to, $fy]);
        return (int)$this->pdo->lastInsertId();
    }

    public function resolve(string $fy, string $hsn, string $date): ?array
    {
        $cleanHsn = trim($hsn);
        if ($cleanHsn === '') return null;
        $q = $this->pdo->prepare("SELECT id,hsn_sac,rate,cess_rate,effective_from,effective_to FROM bc_tax_rates WHERE tax_type='GST' AND financial_year IN (?, 'GLOBAL') AND TRIM(hsn_sac)=? AND is_active=1 AND effective_from<=? AND (effective_to IS NULL OR effective_to>=?) ORDER BY (financial_year=?) DESC,effective_from DESC,id DESC LIMIT 1");
        $q->execute([$fy, $cleanHsn, $date, $date, $fy]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public static function calculate(float $taxable, float $rate, float $cessRate, bool $interState): array
    {
        if (!is_finite($taxable) || $taxable < 0 || !is_finite($rate) || $rate < 0 || !is_finite($cessRate) || $cessRate < 0) {
            throw new InvalidArgumentException('Taxable value और rates negative नहीं हो सकते।');
        }
        $amountPaise = (int)round(round($taxable, 2) * 100);
        if (class_exists('\InvoiceMath', false)) {
            [$cgstPaise, $sgstPaise, $igstPaise] = \InvoiceMath::splitTax($amountPaise, $rate, $interState);
        } else {
            $n = (int)round($rate * 1000);
            if ($n <= 0 || $amountPaise <= 0) {
                $cgstPaise = $sgstPaise = $igstPaise = 0;
            } elseif ($interState) {
                $d = 100000;
                $igstPaise = intdiv($amountPaise, $d) * $n + intdiv(($amountPaise % $d) * $n + intdiv($d, 2), $d);
                $cgstPaise = $sgstPaise = 0;
            } else {
                $d2 = 200000;
                $halfPaise = intdiv($amountPaise, $d2) * $n + intdiv(($amountPaise % $d2) * $n + intdiv($d2, 2), $d2);
                $cgstPaise = $halfPaise;
                $sgstPaise = $halfPaise;
                $igstPaise = 0;
            }
        }
        $cgst = $cgstPaise / 100.0;
        $sgst = $sgstPaise / 100.0;
        $igst = $igstPaise / 100.0;
        $gst = round($cgst + $sgst + $igst, 2);
        $cess = round(round($taxable, 2) * $cessRate / 100, 2);
        return [
            'taxable' => round($taxable, 2),
            'rate' => $rate,
            'igst' => $igst,
            'cgst' => $cgst,
            'sgst' => $sgst,
            'cess' => $cess,
            'totalTax' => round($gst + $cess, 2)
        ];
    }
}