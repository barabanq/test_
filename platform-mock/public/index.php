<?php
declare(strict_types=1);

header('Content-Type: application/json');

$pdo = new PDO('sqlite:/tmp/mock.sqlite');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec('CREATE TABLE IF NOT EXISTS sent_sms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    destination TEXT,
    message TEXT,
    source_address TEXT,
    created_at TEXT
)');
$pdo->exec('CREATE TABLE IF NOT EXISTS charges (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    external_trx_id TEXT UNIQUE,
    subscriber_id TEXT,
    amount TEXT,
    currency TEXT,
    status_code TEXT,
    reference_id TEXT,
    internal_trx_id TEXT,
    created_at TEXT
)');
$pdo->exec('CREATE TABLE IF NOT EXISTS configs (
    subscriber_id TEXT PRIMARY KEY,
    status_queue TEXT
)');

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];

function respond(array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function postToService(string $endpoint, array $payload): array {
    $baseUrl = rtrim(getenv('SERVICE_BASE_URL') ?: 'http://service:8080', '/');
    $ch = curl_init($baseUrl . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 5,
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['httpCode' => $httpCode, 'body' => json_decode((string)$raw, true) ?? $raw, 'error' => $err ?: null];
}

// §A — Opt-in / Opt-out
if ($method === 'POST' && $path === '/subscription/send') {
    $action = (string)($body['action'] ?? '1');
    respond([
        'version' => '1.0',
        'requestId' => (string)round(microtime(true) * 1000),
        'statusCode' => 'S1000',
        'statusDetail' => 'SUCCESS',
        'subscriptionStatus' => $action === '1' ? 'REGISTERED' : 'UNREGISTERED',
    ]);
}

// §C — Send SMS (MT)
if ($method === 'POST' && $path === '/sms/send') {
    $stmt = $pdo->prepare('INSERT INTO sent_sms (destination, message, source_address, created_at) VALUES (?, ?, ?, ?)');
    foreach ($body['destinationAddresses'] ?? [] as $dest) {
        $stmt->execute([$dest, $body['message'] ?? '', $body['sourceAddress'] ?? '', date('c')]);
    }
    respond(['statusCode' => 'S1000', 'statusDetail' => 'Success']);
}

// §D — Direct Debit
if ($method === 'POST' && $path === '/caas/direct/debit') {
    $extId = (string)($body['externalTrxId'] ?? '');
    $subId = (string)($body['subscriberId'] ?? '');

    // Проверка дубликата externalTrxId
    $stmt = $pdo->prepare('SELECT * FROM charges WHERE external_trx_id = ?');
    $stmt->execute([$extId]);
    if ($existing = $stmt->fetch(PDO::FETCH_ASSOC)) {
        respond([
            'statusCode' => 'E1337',
            'statusDetail' => 'Duplicate externalTrxId',
            'externalTrxId' => $extId,
            'referenceId' => $existing['reference_id'],
            'timeStamp' => date('c'),
        ]);
    }

    // Берём настроенный статус (для конкретного абонента или default)
    $status = 'S1000';
    foreach ([$subId, '*'] as $key) {
        $q = $pdo->prepare('SELECT status_queue FROM configs WHERE subscriber_id = ?');
        $q->execute([$key]);
        if ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $queue = json_decode($row['status_queue'], true) ?: ['S1000'];
            $status = array_shift($queue);
            if (empty($queue)) {
                $pdo->prepare('DELETE FROM configs WHERE subscriber_id = ?')->execute([$key]);
            } else {
                $pdo->prepare('UPDATE configs SET status_queue = ? WHERE subscriber_id = ?')
                    ->execute([json_encode($queue), $key]);
            }
            break;
        }
    }

    if ($status !== 'S1000') {
        respond([
            'statusCode' => $status,
            'statusDetail' => "Simulated error {$status}",
            'externalTrxId' => $extId,
            'timeStamp' => date('c'),
        ]);
    }

    $refId = (string)random_int(10000000, 99999999);
    $intId = (string)random_int(100000000000000, 999999999999999);

    $pdo->prepare('INSERT INTO charges (external_trx_id, subscriber_id, amount, currency, status_code, reference_id, internal_trx_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$extId, $subId, $body['amount'] ?? '0.00', $body['currency'] ?? 'XTS', 'S1000', $refId, $intId, date('c')]);

    respond([
        'statusCode' => 'S1000',
        'statusDetail' => 'Request was successfully processed',
        'externalTrxId' => $extId,
        'internalTrxId' => $intId,
        'referenceId' => $refId,
        'timeStamp' => date('c'),
    ]);
}

// --- Control API для демо и тестов ---

if ($method === 'POST' && $path === '/mock/config') {
    $subId = (string)($body['subscriberId'] ?? '*');
    $statuses = $body['statuses'] ?? [$body['nextChargeStatus'] ?? 'S1000'];
    $pdo->prepare('INSERT OR REPLACE INTO configs (subscriber_id, status_queue) VALUES (?, ?)')
        ->execute([$subId, json_encode(array_values($statuses))]);
    respond(['ok' => true, 'subscriberId' => $subId, 'statuses' => $statuses]);
}

if ($method === 'POST' && $path === '/mock/trigger/webhook') {
    $payload = [
        'applicationId' => $body['applicationId'] ?? 'APP_000123',
        'subscriberId' => $body['subscriberId'] ?? 'tel:1000000001',
        'frequency' => $body['frequency'] ?? 'Daily',
        'status' => $body['status'] ?? 'REGISTERED',
        'version' => '1.0',
        'timeStamp' => $body['timeStamp'] ?? date('YmdHis'),
    ];
    respond(['sent' => $payload, 'serviceResponse' => postToService('/api/webhooks/subscription', $payload)]);
}

if ($method === 'POST' && $path === '/mock/trigger/mo-sms') {
    $payload = [
        'applicationId' => $body['applicationId'] ?? 'APP_000123',
        'sourceAddress' => $body['sourceAddress'] ?? 'tel:1000000001',
        'message' => $body['message'] ?? 'STOP',
        'encoding' => '0',
        'version' => '1.0',
    ];
    respond(['sent' => $payload, 'serviceResponse' => postToService('/api/webhooks/sms/mo', $payload)]);
}

if ($method === 'GET' && $path === '/mock/sms') {
    respond($pdo->query('SELECT * FROM sent_sms ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC));
}

if ($method === 'GET' && $path === '/mock/charges') {
    respond($pdo->query('SELECT * FROM charges ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC));
}

if ($method === 'POST' && $path === '/mock/reset') {
    $pdo->exec('DELETE FROM sent_sms; DELETE FROM charges; DELETE FROM configs;');
    respond(['ok' => true]);
}

respond(['error' => 'Not found'], 404);
