<?php
/* Решения антиспама для анкеты. Подключается из send.php.
   Сам по себе заявку не принимает и письмо не шлёт.
   Состояние (лимиты и отпечатки) лежит рядом с журналом заявок,
   вне корня сайта. В файле только HMAC-хеши, не сами адреса. */

declare(strict_types=1);

if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__) {
  http_response_code(404);
  header('Content-Type: text/plain; charset=utf-8');
  echo 'Not found';
  exit;
}

/* Сколько секунд форма должна быть открыта. Короче — мгновенный бот.
   Дольше месяца вкладку всё ещё принимаем: человек мог оставить её открытой.
   9 секунд: анкету с несколькими полями живой человек заполняет дольше,
   простой скрипт часто шлёт сразу. */
const LIKIYA_MIN_SECONDS = 9;
const LIKIYA_STAMP_TTL = 30 * 24 * 3600;

/* 5 заявок с одного IP в час — как было. Суточный потолок широкий,
   чтобы общий NAT мобильного оператора не отсекал живых людей. */
const LIKIYA_IP_HOUR_MAX = 5;
const LIKIYA_IP_HOUR_WIN = 3600;
const LIKIYA_IP_DAY_MAX = 30;
const LIKIYA_IP_DAY_WIN = 86400;

/* Один адрес может поправить анкету, но не слать её пачкой. */
const LIKIYA_EMAIL_DAY_MAX = 4;
const LIKIYA_EMAIL_DAY_WIN = 86400;
const LIKIYA_EMAIL_WEEK_MAX = 8;
const LIKIYA_EMAIL_WEEK_WIN = 7 * 86400;

/* Точный повтор той же анкеты (как 10 и 11 декабря) — две недели. */
const LIKIYA_DUP_WIN = 14 * 24 * 3600;

/* Адреса уже приходившего спама: 10–11 декабря 2026 и 21 декабря 2026. */
const LIKIYA_BLOCKED_EMAILS = [
  'vuu7uy67@mail.ru',
  'kcatobztwoyq@mail.ru',
];

function likiya_now(): int {
  $path = getenv('LIKIYA_NOW_FILE');
  if (is_string($path) && $path !== '' && is_file($path)) {
    $raw = trim((string)@file_get_contents($path));
    if ($raw !== '' && ctype_digit($raw)) return (int)$raw;
  }
  return time();
}

function likiya_data_dir(): string {
  $configured = getenv('LIKIYA_DATA_DIR');
  $candidates = [];
  if (is_string($configured) && $configured !== '') $candidates[] = $configured;
  $candidates[] = '/var/lib/likiya';
  $candidates[] = sys_get_temp_dir() . '/likiya-form';
  foreach ($candidates as $dir) {
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (is_dir($dir) && is_writable($dir)) return $dir;
  }
  return sys_get_temp_dir();
}

function likiya_form_key(string $dir): string {
  $path = $dir . '/form-sign.key';
  $existing = @file_get_contents($path);
  if (is_string($existing) && strlen($existing) >= 32) return $existing;
  $key = random_bytes(32);
  $fh = @fopen($path, 'xb');
  if ($fh !== false) {
    fwrite($fh, $key);
    fflush($fh);
    fclose($fh);
    @chmod($path, 0640);
    return $key;
  }
  $existing = @file_get_contents($path);
  if (is_string($existing) && strlen($existing) >= 32) return $existing;
  return '';
}

function likiya_clean($value, int $max = 5000): string {
  if (is_int($value) || is_float($value)) $value = (string)$value;
  if (!is_string($value)) return '';
  $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
  if (!is_string($value)) $value = '';
  $value = trim($value);
  if (function_exists('mb_strlen') && mb_strlen($value, 'UTF-8') > $max) {
    return mb_substr($value, 0, $max, 'UTF-8') . '…';
  }
  if (strlen($value) > $max) return substr($value, 0, $max) . '…';
  return $value;
}

function likiya_oneline($value, int $max = 5000): string {
  $text = likiya_clean($value, $max);
  $text = str_replace(["\r\n", "\n", "\r"], ' ', $text);
  $collapsed = preg_replace('/[ \t]{2,}/u', ' ', $text);
  if (!is_string($collapsed)) $collapsed = $text;
  return trim($collapsed);
}

function likiya_fold(string $value): string {
  $folded = preg_replace('/\s+/u', ' ', trim($value));
  if (!is_string($folded)) $folded = trim($value);
  if (function_exists('mb_strtolower')) return mb_strtolower($folded, 'UTF-8');
  return strtolower($folded);
}

function likiya_norm_email(string $email): string {
  $email = trim($email);
  $lower = preg_replace_callback('/[A-Z]/', function ($m) {
    return strtolower($m[0]);
  }, $email);
  return is_string($lower) ? $lower : $email;
}

function likiya_blocked_email(string $email): bool {
  $norm = likiya_norm_email($email);
  foreach (LIKIYA_BLOCKED_EMAILS as $blocked) {
    if ($norm === $blocked) return true;
  }
  return false;
}

function likiya_spam_plain(string $text): string {
  $text = likiya_fold($text);
  $text = str_replace('ё', 'е', $text);
  $stripped = preg_replace('/[\x{00AD}\x{200B}-\x{200D}\x{FEFF}]/u', '', $text);
  if (is_string($stripped)) $text = $stripped;
  $text = str_replace(
    ["\u{00A0}", "\u{202F}", "\u{2011}", "\u{2013}", "\u{2014}", "\u{2212}"],
    [' ', ' ', '-', '-', '-', '-'],
    $text
  );
  return $text;
}

function likiya_has_phone_number(string $text): bool {
  $clean = likiya_spam_plain($text);
  if (!preg_match_all('/(?:\+|00)?[0-9](?:[0-9\s().\-]{8,22}[0-9])/u', $clean, $matches)) {
    return false;
  }
  foreach ($matches[0] as $raw) {
    $digits = preg_replace('/\D+/', '', $raw);
    if (!is_string($digits)) continue;
    $len = strlen($digits);
    if ($len < 10 || $len > 15) continue;
    $trimmed = ltrim($raw);
    $intl = (strpos($raw, '+') !== false) || (strpos($trimmed, '00') === 0);
    if ($intl) return true;
    if ($len === 11 && ($digits[0] === '7' || $digits[0] === '8')) return true;
    if ($len === 10 && $digits[0] === '9') return true;
    if ($len === 10 && preg_match('/[\s().\-]/', $raw) && strpos('3489', $digits[0]) !== false) return true;
  }
  return false;
}

function likiya_has_callback_cue(string $text): bool {
  $folded = likiya_spam_plain($text);
  $needles = [
    'дозвон',
    'перезвон',
    'позвон',
    'звоните',
    'наберите',
    'ватсап',
    'ватсапп',
    'вацап',
    'вотсап',
    'вотсапп',
    'whatsapp',
    'whats app',
    'whats-app',
    'вайбер',
    'viber',
    'телеграм',
    'telegram',
    'мессенджер',
    'messenger',
  ];
  foreach ($needles as $needle) {
    $hit = function_exists('mb_strpos')
      ? mb_strpos($folded, $needle, 0, 'UTF-8')
      : strpos($folded, $needle);
    if ($hit !== false) return true;
  }
  if (preg_match('/(?<![\p{L}\p{N}_])(?:макс|max)(?![\p{L}\p{N}_])/u', $folded)) return true;
  if (preg_match('/(?<![\p{L}\p{N}_])звони(?![\p{L}\p{N}_])/u', $folded)) return true;
  if (preg_match('/(?<![\p{L}\p{N}_])набери(?![\p{L}\p{N}_])/u', $folded)) return true;
  return false;
}

/* Коллбэк-спам: в тексте о книге есть и номер, и просьба позвонить
   или написать в мессенджер. Годы, объём рукописи и герой Макс
   без номера сюда не попадают. */
function likiya_callback_spam(string $text): bool {
  if (trim($text) === '') return false;
  return likiya_has_phone_number($text) && likiya_has_callback_cue($text);
}

function likiya_honeypot_tripped(array $in): bool {
  foreach (['zp_confirm', '_honey'] as $key) {
    if (!array_key_exists($key, $in)) continue;
    $value = $in[$key];
    if (is_array($value) || is_object($value)) return true;
    if (trim((string)$value) !== '') return true;
  }
  return false;
}

function likiya_identity(string $email, string $other): string {
  $email = likiya_norm_email($email);
  if ($email !== '') return 'e:' . $email;
  return 'o:' . likiya_fold($other);
}

/** @return array{stamp:string,sig:string} */
function likiya_issue_stamp(int $now, string $key): array {
  $stamp = $now . '.' . bin2hex(random_bytes(8));
  return [
    'stamp' => $stamp,
    'sig' => hash_hmac('sha256', $stamp, $key),
  ];
}

/** Пустая строка — штамп годится. Иначе missing, bad, fast или expired. */
function likiya_stamp_problem(string $stamp, string $sig, int $now, string $key): string {
  if ($stamp === '' || $sig === '') return 'missing';
  if (!preg_match('/^(\d+)\.[0-9a-f]{16}$/', $stamp, $m)) return 'bad';
  $calc = hash_hmac('sha256', $stamp, $key);
  if (!hash_equals($calc, $sig)) return 'bad';
  $age = $now - (int)$m[1];
  if ($age < LIKIYA_MIN_SECONDS) return 'fast';
  if ($age > LIKIYA_STAMP_TTL) return 'expired';
  return '';
}

function likiya_empty_state(): array {
  return ['ip' => [], 'email' => [], 'dup' => []];
}

function likiya_decode_state($raw): array {
  $state = likiya_empty_state();
  if (!is_string($raw) || trim($raw) === '') return $state;
  $data = json_decode($raw, true);
  if (!is_array($data)) return $state;
  foreach (['ip', 'email', 'dup'] as $key) {
    if (isset($data[$key]) && is_array($data[$key])) $state[$key] = $data[$key];
  }
  return $state;
}

function likiya_count_since(array $times, int $now, int $window): int {
  $count = 0;
  $cutoff = $now - $window;
  foreach ($times as $time) {
    if (is_numeric($time) && (int)$time > $cutoff) $count++;
  }
  return $count;
}

function likiya_prune_times(array $times, int $now, int $window): array {
  $kept = [];
  $cutoff = $now - $window;
  foreach ($times as $time) {
    if (is_numeric($time) && (int)$time > $cutoff) $kept[] = (int)$time;
  }
  return $kept;
}

function likiya_prune_state(array $state, int $now): array {
  $ip = [];
  foreach ($state['ip'] as $hash => $times) {
    if (!is_string($hash) || !is_array($times)) continue;
    $kept = likiya_prune_times($times, $now, LIKIYA_IP_DAY_WIN);
    if ($kept) $ip[$hash] = $kept;
  }
  $email = [];
  foreach ($state['email'] as $hash => $times) {
    if (!is_string($hash) || !is_array($times)) continue;
    $kept = likiya_prune_times($times, $now, LIKIYA_EMAIL_WEEK_WIN);
    if ($kept) $email[$hash] = $kept;
  }
  $dup = [];
  $cutoff = $now - LIKIYA_DUP_WIN;
  foreach ($state['dup'] as $hash => $time) {
    if (!is_string($hash) || !is_numeric($time)) continue;
    if ((int)$time > $cutoff) $dup[$hash] = (int)$time;
  }
  return ['ip' => $ip, 'email' => $email, 'dup' => $dup];
}

/** Пустая строка — можно принимать. Иначе dup, email или ip. */
function likiya_guard_problem(array $state, string $ipHash, string $idHash, string $dupHash, int $now): string {
  if ($dupHash !== '' && isset($state['dup'][$dupHash]) && is_numeric($state['dup'][$dupHash])) {
    if ((int)$state['dup'][$dupHash] > $now - LIKIYA_DUP_WIN) return 'dup';
  }
  $emailTimes = (isset($state['email'][$idHash]) && is_array($state['email'][$idHash])) ? $state['email'][$idHash] : [];
  if (likiya_count_since($emailTimes, $now, LIKIYA_EMAIL_DAY_WIN) >= LIKIYA_EMAIL_DAY_MAX) return 'email';
  if (likiya_count_since($emailTimes, $now, LIKIYA_EMAIL_WEEK_WIN) >= LIKIYA_EMAIL_WEEK_MAX) return 'email';
  $ipTimes = (isset($state['ip'][$ipHash]) && is_array($state['ip'][$ipHash])) ? $state['ip'][$ipHash] : [];
  if (likiya_count_since($ipTimes, $now, LIKIYA_IP_HOUR_WIN) >= LIKIYA_IP_HOUR_MAX) return 'ip';
  if (likiya_count_since($ipTimes, $now, LIKIYA_IP_DAY_WIN) >= LIKIYA_IP_DAY_MAX) return 'ip';
  return '';
}

function likiya_guard_record(array $state, string $ipHash, string $idHash, string $dupHash, int $now): array {
  if (!isset($state['ip'][$ipHash]) || !is_array($state['ip'][$ipHash])) $state['ip'][$ipHash] = [];
  if (!isset($state['email'][$idHash]) || !is_array($state['email'][$idHash])) $state['email'][$idHash] = [];
  $state['ip'][$ipHash][] = $now;
  $state['email'][$idHash][] = $now;
  if ($dupHash !== '') $state['dup'][$dupHash] = $now;
  return likiya_prune_state($state, $now);
}

function likiya_pull_time(array $times, int $now): array {
  $kept = [];
  $removed = false;
  foreach ($times as $time) {
    if (!$removed && is_numeric($time) && (int)$time === $now) {
      $removed = true;
      continue;
    }
    if (is_numeric($time)) $kept[] = (int)$time;
  }
  return $kept;
}

function likiya_guard_unrecord(array $state, string $ipHash, string $idHash, string $dupHash, int $now): array {
  if (isset($state['ip'][$ipHash]) && is_array($state['ip'][$ipHash])) {
    $state['ip'][$ipHash] = likiya_pull_time($state['ip'][$ipHash], $now);
  }
  if (isset($state['email'][$idHash]) && is_array($state['email'][$idHash])) {
    $state['email'][$idHash] = likiya_pull_time($state['email'][$idHash], $now);
  }
  if ($dupHash !== '' && isset($state['dup'][$dupHash]) && is_numeric($state['dup'][$dupHash]) && (int)$state['dup'][$dupHash] === $now) {
    unset($state['dup'][$dupHash]);
  }
  return likiya_prune_state($state, $now);
}

/**
 * @param callable(array, bool): array $fn
 * @return array
 */
function likiya_with_guard(string $path, callable $fn): array {
  $dir = dirname($path);
  if (!is_dir($dir)) @mkdir($dir, 0750, true);
  $fh = @fopen($path, 'c+');
  if ($fh === false) return $fn(likiya_empty_state(), false);
  if (!flock($fh, LOCK_EX)) {
    fclose($fh);
    return $fn(likiya_empty_state(), false);
  }
  rewind($fh);
  $raw = stream_get_contents($fh);
  $state = likiya_decode_state(is_string($raw) ? $raw : '');
  $result = $fn($state, true);
  if (!empty($result['save']) && isset($result['state']) && is_array($result['state'])) {
    $json = json_encode($result['state'], JSON_UNESCAPED_UNICODE);
    if ($json === false) $json = '{}';
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, $json);
    fflush($fh);
  }
  flock($fh, LOCK_UN);
  fclose($fh);
  return $result;
}

/** @return array{ok:bool,problem:string} */
function likiya_guard_reserve(string $path, string $ipHash, string $idHash, string $dupHash, int $now): array {
  return likiya_with_guard($path, function ($state, $locked) use ($ipHash, $idHash, $dupHash, $now) {
    if (!$locked) return ['ok' => false, 'problem' => 'store', 'save' => false];
    $state = likiya_prune_state($state, $now);
    $problem = likiya_guard_problem($state, $ipHash, $idHash, $dupHash, $now);
    if ($problem !== '') return ['ok' => false, 'problem' => $problem, 'save' => false];
    $state = likiya_guard_record($state, $ipHash, $idHash, $dupHash, $now);
    return ['ok' => true, 'problem' => '', 'save' => true, 'state' => $state];
  });
}

function likiya_guard_release(string $path, string $ipHash, string $idHash, string $dupHash, int $now): void {
  likiya_with_guard($path, function ($state, $locked) use ($ipHash, $idHash, $dupHash, $now) {
    if (!$locked) return ['save' => false];
    return [
      'save' => true,
      'state' => likiya_guard_unrecord($state, $ipHash, $idHash, $dupHash, $now),
    ];
  });
}

function likiya_spam_fields(array $in): array {
  $keys = [
    'name', 'telegram', 'email', 'work', 'book', 'goal', 'goal_other',
    'time', 'budget', 'format', 'sample', 'channel', 'contact', 'message',
    'newsletter', 'zp_confirm', '_honey',
  ];
  $out = [];
  foreach ($keys as $key) {
    if (!array_key_exists($key, $in)) continue;
    $value = $in[$key];
    if (is_array($value) || is_object($value)) {
      $out[$key] = '[complex]';
      continue;
    }
    $out[$key] = likiya_clean((string)$value, 2000);
  }
  return $out;
}

function likiya_spam_mode(string $dir): int {
  $leads = $dir . '/leads.jsonl';
  if (is_file($leads)) {
    $perm = @fileperms($leads);
    if ($perm !== false) return $perm & 0777;
  }
  return 0640;
}

/** Тихий журнал отклонённых заявок. Любая ошибка записи глотается. */
function likiya_log_spam(string $dir, string $reason, int $now, string $ip, array $in): void {
  try {
    if ($dir === '' || $reason === '') return;
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $path = $dir . '/spam.jsonl';
    $row = [
      'ts' => date('c', $now),
      'ip' => $ip,
      'reason' => $reason,
    ] + likiya_spam_fields($in);
    $line = json_encode($row, JSON_UNESCAPED_UNICODE);
    if (!is_string($line)) return;
    $existed = is_file($path);
    $written = @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
    if ($written === false) return;
    if (!$existed || is_file($dir . '/leads.jsonl')) {
      @chmod($path, likiya_spam_mode($dir));
    }
  } catch (Throwable $e) {
    return;
  }
}

function likiya_deliver(string $to, string $subject, string $body, string $headers, string $params, string $note = ''): bool {
  if (getenv('LIKIYA_MAIL_FAIL') === '1') return false;
  $failFile = getenv('LIKIYA_MAIL_FAIL_FILE');
  if (is_string($failFile) && $failFile !== '' && is_file($failFile)) {
    if (trim((string)@file_get_contents($failFile)) === '1') return false;
  }
  $sink = getenv('LIKIYA_MAIL_SINK');
  if (is_string($sink) && $sink !== '') {
    $line = json_encode([
      'to' => $to,
      'subject' => $subject,
      'note' => $note,
      'at' => likiya_now(),
    ], JSON_UNESCAPED_UNICODE);
    if ($line === false) return false;
    return @file_put_contents($sink, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
  }
  return @mail($to, $subject, $body, $headers, $params);
}
