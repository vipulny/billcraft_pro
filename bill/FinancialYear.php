<?php
declare(strict_types=1);
namespace BillCraft\Support;
use DateTimeImmutable;
use InvalidArgumentException;
final class FinancialYear
{
    public static function fromDate(DateTimeImmutable $date): string
    { $year=(int)$date->format('Y'); $start=(int)$date->format('n')>=4?$year:$year-1; return sprintf('%04d-%02d',$start,($start+1)%100); }
    public static function bounds(string $fy): array
    { if(!preg_match('/^(\d{4})-(\d{2})$/',$fy,$m)||((int)$m[1]+1)%100!==(int)$m[2])throw new InvalidArgumentException('Financial year YYYY-YY format मान्य नहीं है।');$y=(int)$m[1];return ['start'=>sprintf('%04d-04-01',$y),'end'=>sprintf('%04d-03-31',$y+1)]; }
}
