<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

/**
 * Bounded read-only SQLite page measurements for the worker SGD model.
 */
require_once __DIR__.'/../bill/TrainingBundle.php';
$path = TrainingBundle::training('billcraft_training_10mb.db').'billcraft_training_10mb.db';
if (!is_file($path)) {
    fwrite(STDERR, "Training SQLite database not found: {$path}\n");
    exit(1);
}

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
if (defined('PDO::SQLITE_ATTR_OPEN_FLAGS') && defined('PDO::SQLITE_OPEN_READONLY')) {
    $options[PDO::SQLITE_ATTR_OPEN_FLAGS] = PDO::SQLITE_OPEN_READONLY;
}
$db = new PDO('sqlite:' . $path, null, null, $options);

$counts = [];
foreach ($db->query('SELECT domain, count(*) AS cnt FROM billcraft_records GROUP BY domain HAVING count(*) > 1') as $row) {
    $counts[(string)$row['domain']] = (int)$row['cnt'];
}
$fields = (int)$db->query('SELECT count(*) FROM billcraft_fields')->fetchColumn();

$stmt = $db->prepare(
    'SELECT r.record_id, f.field_path, f.value, f.value_type
       FROM (SELECT record_id FROM billcraft_records WHERE domain=?
             ORDER BY record_id LIMIT ? OFFSET ?) r
       JOIN billcraft_fields f
         ON f.domain=? AND f.record_id=r.record_id'
);

$batches = [];
for ($i = 0; $i < 8; $i++) {
    $batch = [];
    foreach ($counts as $domain => $count) {
        foreach ([10, 25, 50] as $size) {
            $offset = intdiv($i * max(0, $count - $size), 7);
            $start = hrtime(true);
            $stmt->execute([$domain, $size, $offset, $domain]);
            $rows = $stmt->fetchAll(PDO::FETCH_NUM);
            $stmt->closeCursor();
            $elapsed = (hrtime(true) - $start) / 1e6;
            $batch[] = [
                'collection' => $domain,
                'pageSize' => min($size, $count),
                'elapsedMs' => $elapsed,
            ];
        }
    }
    $batches[] = $batch;
}

unset($stmt,$db);
echo json_encode(['counts' => $counts, 'fields' => $fields, 'batches' => $batches], JSON_THROW_ON_ERROR) . PHP_EOL;
