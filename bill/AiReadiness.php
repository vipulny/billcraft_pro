<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL')) exit;

// Read-only indicators. No score here authorizes a prediction or changes routing.
final class AiReadiness
{
    private array $checks = [];

    private function observe(string $key,bool $ready): void
    {
        $this->checks[$key] ??= [0,0];
        $this->checks[$key][0] += (int)$ready;
        ++$this->checks[$key][1];
    }

    public function profile(int $xp,array $actions,array $mind): void
    {
        require_once __DIR__.'/micro_ai_api.php';
        $this->observe('micro',bcMicroAiMaturityLevel($xp)['level']===5);
        foreach (bcMicroAiApiBlueprint() as $name=>$mapping) {
            $action=$actions[$name]??[];
            if (($action['calls']??0)>0) $this->observe('mcp',($action['readinessScore']??0)>=75);
        }
        if ($mind) {
            $this->observe('digital',($mind['sourceRevision']??null)===MindKnowledge::revision()
                && (DigitalMind::valid($mind['active']??null)||DigitalMind::valid($mind['previous']??null)));
        }
    }

    // Match invoice-learning.js sample, streak and regression checks.
    private static function invoiceReady(array $m):bool
    {
        foreach (['n','streak','checks','errors'] as $field) {
            if (!is_int($m[$field]??null) || $m[$field]<0) return false;
        }
        if ($m['n']<48 || $m['streak']<24 || !is_array($m['rows']??null) || count($m['rows'])!==4) return false;
        foreach ($m['rows'] as $row) {
            if (!is_array($row)||!array_is_list($row)||count($row)!==5) return false;
            foreach ($row as $v) if (!is_float($v)&&!is_int($v)) return false;
            [$aa,$ab,$bb,$ay,$by]=$row;
            $d=$aa*$bb-$ab*$ab;
            if (!($d>1e-6)) return false;
            foreach ([($ay*$bb-$by*$ab)/$d,($by*$aa-$ay*$ab)/$d] as $w) {
                if (!is_finite($w)||abs($w)>3||abs($w-round($w))>.002) return false;
            }
        }
        return true;
    }

    public function snapshot(string $slot,array $model):void
    {
        switch ($slot) {
            case 'invoice':
                $this->observe('invoice',self::invoiceReady($model));
                break;
            case 'rules':
                foreach ($model as $entry) {
                    $r=$entry[1]??null;
                    if (!is_array($r)||!is_array($r['rules']??null)) continue;
                    $this->observe('rules',count($r['rules'])===1 && ($r['streak']??0)>=5);
                }
                break;
            case 'amount':
                foreach ($model as $r) if (is_array($r)) $this->observe('amount',is_int($r['streak']??null)&&$r['streak']>=24);
                break;
            case 'reports':
                $now=time()*1000;
                foreach ((array)($model['memory']??[]) as $r) {
                    if (!is_array($r)||($r['at']??0)<=$now-2592000000||$r['at']>$now+1000) continue;
                    $this->observe('reports',($r['confidence']??0)>=.6 && $r['confidence']<=1);
                }
                break;
            case 'phrases':
                $counts=[];
                foreach ($model as $r) {
                    if (!is_string($r['key']??null)||($r['count']??0)<1) continue;
                    $key=$r['key'];
                    $counts[$key]=1+($counts[$key]??0);
                }
                foreach ($counts as $n) $this->observe('phrases',$n===1);
                break;
        }
    }

    private static function hint(string $key):string
    {
        return match ($key) {
            'micro' => 'Use Micro-AI chat and reports more frequently to reach Autonomous maturity (Level 5).',
            'digital' => 'Keep Owner learning enabled so Digital Mind collects fresh holdout receipts and promotes calibrated weights.',
            'mcp' => 'Run eligible read/report tasks so MCP readiness scores reach 75%+ across blueprints.',
            'invoice' => 'Preview/save more Tax Invoices (48+ lines, 24+ streak) to stabilize invoice regression.',
            'amount' => 'Preview payroll, TDS, PF, and return calculations to build a 24+ streak per amount head.',
            'rules' => 'Keep business rules consistent across 5+ consecutive entries to harden rule confidence.',
            'reports' => 'Ask verified report questions inside Micro-AI to refresh recent report pattern confidence.',
            'phrases' => 'Deduplicate overlapping phrase triggers to keep phrase routing sharp and unambiguous.',
            default => 'Continue normal workspace usage with learning enabled to improve readiness.',
        };
    }

    public function summary():array
    {
        $scores=[];
        $recommendations=[];
        foreach ($this->checks as $key=>[$ready,$total]) {
            $pct=round(100*$ready/$total,1);
            $scores[$key]=['ready'=>$ready,'total'=>$total,'pct'=>$pct];
            if ($pct<100.0) {
                $recommendations[]=['module'=>$key,'pct'=>$pct,'action'=>self::hint($key)];
            }
        }
        usort($recommendations,static fn(array $a,array $b):int=>$a['pct']<=>$b['pct']);
        return [
            'groups'=>$scores,
            'mean'=>$scores?round(array_sum(array_column($scores,'pct'))/count($scores),1):null,
            'recommendations'=>$recommendations,
        ];
    }
}
