<?php
// Приём заявок: сохраняет заявку на сервере хостинга (РФ) и уведомляет рабочий чат в Telegram.
// Токен бота и chat_id лежат в config.php (в git не коммитить).
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, ['ok' => false]);

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) out(500, ['ok' => false, 'error' => 'config']);
$cfg = require $cfgFile;

$raw = file_get_contents('php://input', false, null, 0, 20000);
$in = json_decode($raw ?: '', true);
if (!is_array($in)) out(400, ['ok' => false]);

$clean = static function ($v, int $max): string {
    $v = is_string($v) ? trim($v) : '';
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? '';
    return mb_substr($v, 0, $max);
};

// антиспам: заполненная ловушка или отправка быстрее 2 секунд — молча «успех», без пересылки
if (($in['website'] ?? '') !== '' || (isset($in['_t']) && is_numeric($in['_t']) && $in['_t'] < 2000)) {
    out(200, ['ok' => true]);
}

$name = $clean($in['name'] ?? '', 100);
$phone = $clean($in['phone'] ?? '', 30);
$messenger = $clean($in['messenger'] ?? '', 30);
$email = $clean($in['email'] ?? '', 100);
$comment = $clean($in['comment'] ?? '', 500);
$consent = ($in['consent'] ?? '') === 'on';

if ($name === '' || strlen(preg_replace('/\D/', '', $phone)) < 10 || !$consent) {
    out(422, ['ok' => false, 'error' => 'validation']);
}
if (!in_array($messenger, ['Telegram', 'ВКонтакте', 'Почта'], true)) $messenger = 'не указан';
if ($messenger === 'Почта' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    out(422, ['ok' => false, 'error' => 'validation']);
}
if ($messenger !== 'Почта') $email = '';

$dir = __DIR__ . '/data';
if (!is_dir($dir)) @mkdir($dir, 0750, true);
if (!is_file($dir . '/.htaccess')) {
    @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
}

// Простой лимит: не более 5 заявок за 10 минут с одного адреса (адрес не хранится, только хеш)
$key = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . ($cfg['salt'] ?? 'espada'));
$rl = $dir . '/rl_' . substr($key, 0, 24);
$now = time();
$hits = is_file($rl) ? array_filter(array_map('intval', explode("\n", (string)file_get_contents($rl))), fn($t) => $t > $now - 600) : [];
if (count($hits) >= 5) out(429, ['ok' => false, 'error' => 'rate']);
$hits[] = $now;
@file_put_contents($rl, implode("\n", $hits), LOCK_EX);

// Срок хранения заявок: не более 180 дней (п. 4.3 Политики). Чистим старые записи при каждой десятой заявке
$file = $dir . '/leads.jsonl';
if (is_file($file) && random_int(1, 10) === 1) {
    $limit = $now - 180 * 86400;
    $keep = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $row = json_decode($line, true);
        if (is_array($row) && strtotime((string)($row['ts'] ?? '')) > $limit) $keep[] = $line;
    }
    @file_put_contents($file, $keep ? implode("\n", $keep) . "\n" : '', LOCK_EX);
    foreach (glob($dir . '/rl_*') ?: [] as $f) if (filemtime($f) < $now - 86400) @unlink($f);
}

// 1) Первичная запись в РФ (сервер хостинга) вместе с фактом согласия
$lead = [
    'ts' => gmdate('c'),
    'name' => $name,
    'phone' => $phone,
    'messenger' => $messenger,
    'email' => $email,
    'comment' => $comment,
    'consent' => true,
    'policy' => '2026-11-14',
];
$saved = @file_put_contents($dir . '/leads.jsonl', json_encode($lead, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
if ($saved === false) out(500, ['ok' => false, 'error' => 'storage']);

// 2) Уведомление в рабочий чат Telegram
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
$text = "🔔 <b>Новая заявка</b>\n\n"
    . "Имя: " . $h($name) . "\n"
    . "Телефон: " . $h($phone) . "\n"
    . "Связь: " . $h($messenger)
    . ($email !== '' ? "\nПочта: " . $h($email) : '')
    . ($comment !== '' ? "\nКомментарий: " . $h($comment) : '');
if (!empty($cfg['bot_token']) && !empty($cfg['chat_id']) && function_exists('curl_init')) {
    $ch = curl_init('https://api.telegram.org/bot' . $cfg['bot_token'] . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => ['chat_id' => $cfg['chat_id'], 'text' => $text, 'parse_mode' => 'HTML'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
    ]);
    curl_exec($ch);
    curl_close($ch);
}

// 3) Уведомление на почту (если указана в config.php)
if (!empty($cfg['mail_to'])) {
    $host = preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
    $body = "Имя: $name\nТелефон: $phone\nСвязь: $messenger\nПочта: $email\nКомментарий: $comment\n";
    @mail($cfg['mail_to'], '=?UTF-8?B?' . base64_encode('Новая заявка с сайта') . '?=', $body,
        "From: noreply@$host\r\nContent-Type: text/plain; charset=UTF-8");
}

// Заявка уже сохранена, поэтому клиенту отвечаем успехом, даже если Telegram временно недоступен
out(200, ['ok' => true]);
