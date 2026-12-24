<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'&&!defined('BILLCRAFT_INTERNAL'))exit;

final class AiPreferences
{
    const FLAGS=['businessLearning','learning','chatLearning','bookLearning','adaptive','prefetch'];
    const SCHEMA="CREATE TABLE IF NOT EXISTS billcraft_ai_preferences (
        account_kind VARCHAR(32) NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
        financial_year VARCHAR(32) NOT NULL, options_json TEXT NULL, routing_mode VARCHAR(16) NULL,
        PRIMARY KEY(account_kind,account_id,financial_year)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    public const LABELS = [
        'businessLearning'=>'Learn accounting rules and API workflows',
        'learning'=>'Learn from verified activity and timings',
        'chatLearning'=>'Review suggestions and use approved chat meanings',
        'bookLearning'=>'Learn weekly trends from saved totals',
        'adaptive'=>'Adjust page size and search delay',
        'prefetch'=>'Load the next page in advance',
    ];
    public const MODES = ['observe'=>'Observe','assist'=>'Assist','gradual'=>'Gradual','mcp_first'=>'MCP first'];

    public static function central(PDO $db): array
    {
        $defaults = array_fill_keys(self::FLAGS, true);
        $defaults['prefetch'] = false;
        $saved = self::run($db, ['table'=>'billcraft_account','id'=>0,'role'=>'admin'], 'global', null);
        return ['options'=>($saved['options'] ?? []) + $defaults, 'mode'=>$saved['mode'] ?? 'gradual'];
    }

    public static function saveCentral(PDO $db, array $input): void
    {
        $mode = $input['mode'] ?? '';
        if (!isset(self::MODES[$mode])) throw new InvalidArgumentException('Invalid routing mode.');
        $options = [];
        foreach (self::FLAGS as $flag) $options[$flag] = isset($input[$flag]);
        $db->exec(self::SCHEMA);
        $db->prepare("INSERT INTO billcraft_ai_preferences
            (account_kind,account_id,financial_year,options_json,routing_mode)
            VALUES ('billcraft_account',0,'global',?,?)
            ON DUPLICATE KEY UPDATE options_json=VALUES(options_json),routing_mode=VALUES(routing_mode)")
            ->execute([json_encode($options,JSON_THROW_ON_ERROR),$mode]);
    }

    public static function run(PDO $db,array $target,string $fy,?array $patch):array
    {
        if($target['role']!=='admin'||$target['table']!=='billcraft_account')throw new RuntimeException('Owner access required.');
        $key=[$target['table'],$target['id'],$fy];
        $params=$key;
        if($patch!==null){
            if(array_keys($patch)===['mode']&&in_array($patch['mode'],['observe','assist','gradual','mcp_first'],true)){
                $column='routing_mode';
                $value=$patch['mode'];
            }elseif(array_keys($patch)===['options']&&is_array($patch['options'])){
                $options=$patch['options'];
                if(count($options)!==count(self::FLAGS))throw new InvalidArgumentException('Invalid AI preferences.');
                foreach(self::FLAGS as $flag)if(!is_bool($options[$flag]??null))throw new InvalidArgumentException('Invalid AI option.');
                $column='options_json';
                $value=json_encode($options,JSON_THROW_ON_ERROR);
            }else throw new InvalidArgumentException('Invalid AI settings.');
            $sql="INSERT INTO billcraft_ai_preferences (account_kind,account_id,financial_year,$column)
                VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE $column=?";
            $params[]=$value;
            $params[]=$value;
        }else{
            $sql='SELECT options_json,routing_mode FROM billcraft_ai_preferences WHERE account_kind=? AND account_id=? AND financial_year=?';
        }
        try{
            $query=$db->prepare($sql);
            $query->execute($params);
        }catch(PDOException $e){
            if(($e->errorInfo[1]??0)!==1146)throw $e;
            if($patch===null)return [];
            $db->exec(self::SCHEMA);
            $db->prepare($sql)->execute($params);
        }
        if($patch!==null)return $column==='options_json'?['options'=>$options]:['mode'=>$value];
        $row=$query->fetch(PDO::FETCH_ASSOC);
        if(!$row)return [];
        $result=[];
        if($row['routing_mode']!==null)$result['mode']=$row['routing_mode'];
        if($row['options_json']!==null){
            $result['options']=json_decode($row['options_json'],true,16,JSON_THROW_ON_ERROR);
        }
        return $result;
    }
}
