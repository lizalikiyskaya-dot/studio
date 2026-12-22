<?php
/* Проверка антиспама анкеты: решения form-guard.php и живые запросы к send.php.
   Запуск: php tests/form-spam-test.php
   Почта не уходит: письма пишутся в временный файл. */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

require_once dirname(__DIR__) . '/form-guard.php';

$failures = 0;

function check(bool $cond, string $label): void {
  global $failures;
  if ($cond) {
    fwrite(STDOUT, "ok  $label\n");
    return;
  }
  $failures++;
  fwrite(STDERR, "FAIL  $label\n");
}

function http_json(string $url, ?array $body, string $method = 'POST', array $headers = []): array {
  $header = "Accept: application/json\r\n";
  if ($body !== null) $header .= "Content-Type: application/json\r\n";
  foreach ($headers as $line) $header .= $line . "\r\n";
  $opts = [
    'http' => [
      'method' => $method,
      'header' => $header,
      'ignore_errors' => true,
      'timeout' => 5,
    ],
  ];
  if ($body !== null) $opts['http']['content'] = json_encode($body, JSON_UNESCAPED_UNICODE);
  $ctx = stream_context_create($opts);
  $raw = @file_get_contents($url, false, $ctx);
  $status = 0;
  if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\b/', $http_response_header[0], $m)) {
    $status = (int)$m[1];
  }
  $json = json_decode((string)$raw, true);
  return ['status' => $status, 'json' => is_array($json) ? $json : null, 'raw' => (string)$raw];
}

function human_payload(array $over = []): array {
  return array_merge([
    'name' => "Анна-Мария О'Нил",
    'telegram' => 'WhatsApp +7 900 111-22-33',
    'email' => 'Anna.Writer+tag@example.com',
    'work' => 'есть черновые главы',
    'book' => 'Роман о Петербурге, черновик на 40 тысяч знаков',
    'goal' => 'подать в издательство',
    'goal_other' => '',
    'time' => '30–60 минут в день',
    'budget' => 'да, готов(а) начать',
    'format' => 'да',
    'sample' => 'https://example.com/fragment',
    'privacy' => 'да',
    'zp_confirm' => '',
  ], $over);
}

/* ---------- модуль ---------- */

$key = str_repeat('k', 32);
$issued = likiya_issue_stamp(1_700_000_000, $key);
check(likiya_stamp_problem($issued['stamp'], $issued['sig'], 1_700_000_000 + 2, $key) === 'fast', 'stamp younger than 9s is fast');
check(likiya_stamp_problem($issued['stamp'], $issued['sig'], 1_700_000_000 + 8, $key) === 'fast', 'stamp at 8s is still fast');
check(likiya_stamp_problem($issued['stamp'], $issued['sig'], 1_700_000_000 + 9, $key) === '', 'stamp at 9s is accepted');
check(likiya_stamp_problem($issued['stamp'], $issued['sig'], 1_700_000_000 + 10 * 86400, $key) === '', 'stamp after 10 open days is accepted');
check(likiya_stamp_problem($issued['stamp'], $issued['sig'], 1_700_000_000 + 31 * 86400, $key) === 'expired', 'stamp after 31 days expires');
check(likiya_stamp_problem($issued['stamp'], '00', 1_700_000_010, $key) === 'bad', 'bad signature is rejected');
check(likiya_stamp_problem('', '', 1_700_000_010, $key) === 'missing', 'missing stamp is rejected');
check(likiya_honeypot_tripped(['zp_confirm' => 'http://spam']) === true, 'filled zp_confirm trips honeypot');
check(likiya_honeypot_tripped(['_honey' => 'bot']) === true, 'filled legacy honeypot trips');
check(likiya_honeypot_tripped(['zp_confirm' => '  ', '_honey' => '']) === false, 'blank honeypot does not trip');
check(likiya_honeypot_tripped(['zp_confirm' => ['x']]) === true, 'array honeypot trips');
check(likiya_blocked_email('VUU7UY67@mail.ru') === true, 'known spam email is blocked regardless of case');
check(likiya_blocked_email('KCATOBZTWOYQ@mail.ru') === true, '21 Dec spam email is blocked regardless of case');
check(likiya_blocked_email('reader@mail.ru') === false, 'other mail.ru address is not blocked');
check(likiya_callback_spam('Если не получится дозвониться, напишите мне в макс или ватсап +79952608229') === true, 'real callback spam from 21 Dec is detected');
check(likiya_callback_spam('Если не получится дозвониться, напишите мне в макс или ватсап +7 995 260-82-29') === true, 'callback spam with spaced phone is detected');
check(likiya_callback_spam('Перезвоните пожалуйста: 8 (995) 260-82-29') === true, 'callback with bracketed phone is detected');
check(likiya_callback_spam('Write me on WhatsApp +7 995 260 82 29') === true, 'whatsapp plus international phone is detected');
check(likiya_callback_spam('Напишите в вайбер 89952608229') === true, 'viber with trunk-prefix phone is detected');
check(likiya_callback_spam('Позвоните мне 7 995 260 82 29') === true, 'call request with spaced digits is detected');
check(likiya_callback_spam('Роман о Петербурге, черновик на 40 тысяч знаков') === false, 'ordinary book note with a number is kept');
check(likiya_callback_spam('Исторический роман, действие происходит в 1812 году') === false, 'book note with a year is kept');
check(likiya_callback_spam('Герой по имени Макс ищет отца после войны') === false, 'hero named Max without a phone is kept');
check(likiya_callback_spam('Max walks through the city in 1999 and writes 300 pages') === false, 'latin Max and years without a phone are kept');
check(likiya_callback_spam('Книга про мессенджеры, одиночество и ватсап без номеров') === false, 'messenger words without a phone are kept');
check(likiya_callback_spam('Хочу максимум пользы от занятий, черновик 2026 года') === false, 'the word максимум is not treated as the Max messenger');
check(likiya_callback_spam('В тексте герой звонит маме, действие в 2005 году') === false, 'a plot phone call without a number is kept');
check(likiya_callback_spam('Мой номер для связи +7 900 111-22-33, роман о городе') === false, 'a phone in the book field without callback language is kept');
check(likiya_has_phone_number('+79952608229') === true, 'compact russian mobile is recognised as a phone');
check(likiya_has_phone_number('40 тысяч знаков, 2026 год') === false, 'short counts and years are not phones');
check(likiya_norm_email('Anna.Writer+tag@Example.com') === 'anna.writer+tag@example.com', 'ascii email is folded without touching the plus');
check(likiya_fold("  Роман\nо   городе ") === 'роман о городе', 'book text folds case and whitespace');
check(likiya_oneline("Анна\r\nБад\x00") === 'Анна Бад', 'single-line fields drop breaks and NUL');
check(likiya_clean("Черновик\nс абзацем") === "Черновик\nс абзацем", 'book text keeps newlines');

$state = likiya_empty_state();
$now = 1_700_000_000;
$ip = 'ip-hash';
$id = 'id-hash';
$dup = 'dup-hash';
check(likiya_guard_problem($state, $ip, $id, $dup, $now) === '', 'empty guard lets the first application through');
$state = likiya_guard_record($state, $ip, $id, $dup, $now);
check(likiya_guard_problem($state, 'other-ip', 'other-id', $dup, $now + 86400) === 'dup', 'identical application is blocked from another IP the next day');
check(likiya_guard_problem($state, $ip, $id, 'other-dup', $now + 60) === '', 'a corrected application from the same person is not a duplicate');
for ($i = 0; $i < 3; $i++) $state = likiya_guard_record($state, $ip, $id, 'body-' . $i, $now + 120 + $i);
check(likiya_guard_problem($state, $ip, $id, 'fresh-body', $now + 200) === 'email', 'fifth application from one address in a day is limited');
$busy = likiya_empty_state();
for ($i = 0; $i < LIKIYA_IP_HOUR_MAX; $i++) $busy = likiya_guard_record($busy, $ip, 'person-' . $i, 'fp-' . $i, $now + $i);
check(likiya_guard_problem($busy, $ip, 'person-new', 'fp-new', $now + 10) === 'ip', 'sixth application from one IP in an hour is limited');
$released = likiya_guard_unrecord($state, $ip, $id, $dup, $now);
check(likiya_guard_problem($released, 'other-ip', 'other-id', $dup, $now + 86400) === '', 'failed delivery releases the duplicate slot');

$tmp = sys_get_temp_dir() . '/likiya-guard-unit-' . getmypid();
@mkdir($tmp, 0700, true);
$guardFile = $tmp . '/guard.json';
$reserve = likiya_guard_reserve($guardFile, $ip, $id, $dup, $now);
check(!empty($reserve['ok']), 'reserve writes the first slot');
$again = likiya_guard_reserve($guardFile, $ip, $id, $dup, $now + 5);
check(($again['problem'] ?? '') === 'dup', 'second reserve of the same fingerprint is a duplicate');
likiya_guard_release($guardFile, $ip, $id, $dup, $now);
$after = likiya_guard_reserve($guardFile, 'ip2', 'id2', $dup, $now + 9);
check(!empty($after['ok']), 'release lets the same fingerprint through again');

/* ---------- обработчик ---------- */

$root = dirname(__DIR__);
$data = sys_get_temp_dir() . '/likiya-form-http-' . getmypid();
@mkdir($data, 0700, true);
$sink = $data . '/mail.jsonl';
$nowFile = $data . '/now';
$failFile = $data . '/mail-fail';
file_put_contents($nowFile, "1700000000\n");
file_put_contents($failFile, "0\n");
touch($sink);

$listen = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($listen === false) {
  fwrite(STDERR, "FAIL  could not bind a local port: $errstr\n");
  exit(1);
}
$addr = stream_socket_get_name($listen, false);
fclose($listen);
$port = (int)substr((string)strrchr((string)$addr, ':'), 1);
$base = 'http://127.0.0.1:' . $port;

$log = $data . '/server.log';
$cmd = 'php -d display_errors=0 -d log_errors=1 -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root);
$spec = [
  0 => ['pipe', 'r'],
  1 => ['file', $log, 'w'],
  2 => ['file', $log, 'a'],
];
$env = getenv();
if (!is_array($env)) $env = [];
$env['LIKIYA_DATA_DIR'] = $data;
$env['LIKIYA_MAIL_SINK'] = $sink;
$env['LIKIYA_NOW_FILE'] = $nowFile;
$env['LIKIYA_MAIL_FAIL_FILE'] = $failFile;
$proc = proc_open($cmd, $spec, $pipes, $root, $env);
if (!is_resource($proc)) {
  fwrite(STDERR, "FAIL  php server did not start\n");
  exit(1);
}

function set_now(string $path, int $now): void {
  file_put_contents($path, (string)$now . "\n");
}

function mail_count(string $path): int {
  $raw = (string)@file_get_contents($path);
  if (trim($raw) === '') return 0;
  return substr_count($raw, "\n");
}

function wipe_guard(string $dir): void {
  @unlink($dir . '/form-guard.json');
}

function jsonl_rows(string $path): array {
  $raw = (string)@file_get_contents($path);
  $rows = [];
  foreach (preg_split("/\n/", $raw) as $line) {
    if (trim($line) === '') continue;
    $row = json_decode($line, true);
    if (is_array($row)) $rows[] = $row;
  }
  return $rows;
}

function spam_payload(): array {
  return human_payload([
    'name' => 'Ирина',
    'telegram' => '',
    'email' => 'irina.callback@example.com',
    'work' => 'пока только хочу начать писать',
    'book' => 'Если не получится дозвониться, напишите мне в макс или ватсап +79952608229',
    'goal' => 'подать в издательство',
    'time' => '30–60 минут в день',
    'budget' => 'да, готов(а) начать',
    'format' => 'да',
    'sample' => '',
  ]);
}

$ready = false;
$deadline = microtime(true) + 5;
while (microtime(true) < $deadline) {
  $ping = http_json($base . '/send.php', null, 'GET');
  if ($ping['status'] === 405) { $ready = true; break; }
  usleep(50000);
}
check($ready, 'GET /send.php returns 405');

function stamp_of(string $base): array {
  $res = http_json($base . '/send.php', ['op' => 'stamp']);
  $stamp = is_array($res['json']) ? (string)($res['json']['stamp'] ?? '') : '';
  $sig = is_array($res['json']) ? (string)($res['json']['sig'] ?? '') : '';
  return [$res, $stamp, $sig];
}

if ($ready) {
  set_now($nowFile, 1700000000);
  [$stampRes, $stamp, $sig] = stamp_of($base);
  check($stampRes['status'] === 200 && $stamp !== '' && $sig !== '', 'opening the form issues a stamp and does not send mail');
  check(mail_count($sink) === 0, 'stamp request does not send mail');

  $tooFast = http_json($base . '/send.php', human_payload(['stamp' => $stamp, 'sig' => $sig]));
  check($tooFast['status'] === 400 && ($tooFast['json']['reason'] ?? '') === 'fast', 'instant submission is rejected');
  check(mail_count($sink) === 0, 'instant submission does not send mail');

  set_now($nowFile, 1700000008);
  $stillFast = http_json($base . '/send.php', human_payload(['stamp' => $stamp, 'sig' => $sig]));
  check($stillFast['status'] === 400 && ($stillFast['json']['reason'] ?? '') === 'fast', 'submission after 8 seconds is still rejected');

  set_now($nowFile, 1700000010);
  $human = http_json($base . '/send.php', human_payload(['stamp' => $stamp, 'sig' => $sig]));
  check($human['status'] === 200 && !empty($human['json']['ok']), 'valid human submission is accepted');
  check(mail_count($sink) === 1, 'valid human submission sends one letter');
  $mail = json_decode(trim((string)file_get_contents($sink)), true);
  check(is_array($mail) && ($mail['note'] ?? '') === "Анна-Мария О'Нил", 'letter keeps the international name');
  $leads = (string)file_get_contents($data . '/leads.jsonl');
  check(strpos($leads, 'WhatsApp +7 900 111-22-33') !== false, 'WhatsApp handle is stored as a normal contact');
  check(strpos($leads, 'Anna.Writer+tag@example.com') !== false, 'plus-address is stored unchanged');

  $dup = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'book' => "Роман   о Петербурге,\nчерновик на 40 тысяч знаков",
  ]));
  check($dup['status'] === 409 && ($dup['json']['reason'] ?? '') === 'dup', 'same application the next moment is a duplicate');
  check(mail_count($sink) === 1, 'duplicate does not send a second letter');

  $fixed = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'book' => 'Тот же роман, но я поправила жанр: городская проза',
  ]));
  check($fixed['status'] === 200 && !empty($fixed['json']['ok']), 'a real correction with different text is accepted');

  wipe_guard($data);
  file_put_contents($sink, '');
  $honey = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'zp_confirm' => 'https://spam.example',
  ]));
  check($honey['status'] === 200 && !empty($honey['json']['ok']) && !isset($honey['json']['error']), 'honeypot looks like success');
  check(mail_count($sink) === 0, 'honeypot does not send mail');
  $legacyHoney = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    '_honey' => 'filled-by-bot',
  ]));
  check(mail_count($sink) === 0 && !empty($legacyHoney['json']['ok']), 'legacy honeypot does not send mail');

  $blocked = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'vuu7uy67@mail.ru',
    'book' => 'Повтор фейковой заявки от 10 декабря',
  ]));
  check(!empty($blocked['json']['ok']) && mail_count($sink) === 0, 'known spam address is swallowed without a letter');

  $blockedNew = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'kcatobztwoyq@mail.ru',
    'name' => 'Ирина',
    'book' => 'Если не получится дозвониться, напишите мне в макс или ватсап +79952608229',
  ]));
  check(!empty($blockedNew['json']['ok']) && mail_count($sink) === 0, '21 Dec spam address is swallowed without a letter');

  $contentSpam = http_json($base . '/send.php', spam_payload() + [
    'stamp' => $stamp,
    'sig' => $sig,
  ]);
  check(!empty($contentSpam['json']['ok']) && mail_count($sink) === 0, 'callback spam in the book field is swallowed without a letter');

  $contentSpaced = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'callback.spaced@example.com',
    'book' => 'Если не дозвонюсь, напишите в WhatsApp +7 (995) 260-82-29',
  ]));
  check(!empty($contentSpaced['json']['ok']) && mail_count($sink) === 0, 'callback spam with a formatted phone is swallowed');

  $liveMax = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'max.hero@example.com',
    'name' => 'Олег',
    'telegram' => '@oleg_writer',
    'book' => 'Герой по имени Макс ищет отца, действие в 1999 году, черновик на 40 тысяч знаков',
  ]));
  check($liveMax['status'] === 200 && !empty($liveMax['json']['ok']) && mail_count($sink) === 1, 'live application with Max and years is accepted');

  $liveYear = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'year.note@example.com',
    'name' => 'Нина',
    'telegram' => '@nina_writer',
    'book' => 'Исторический роман, действие в 1812 году, рукопись почти готова',
  ]));
  check($liveYear['status'] === 200 && !empty($liveYear['json']['ok']) && mail_count($sink) === 2, 'live application with a year in the book field is accepted');

  $spamRows = jsonl_rows($data . '/spam.jsonl');
  $reasons = [];
  foreach ($spamRows as $row) $reasons[] = (string)($row['reason'] ?? '');
  check(in_array('honeypot', $reasons, true), 'silent log records a honeypot rejection');
  check(in_array('blocked_email', $reasons, true), 'silent log records a blocked email');
  check(in_array('content', $reasons, true), 'silent log records callback spam');
  $loggedSpam = false;
  foreach ($spamRows as $row) {
    if (($row['reason'] ?? '') !== 'content') continue;
    if (($row['email'] ?? '') === 'irina.callback@example.com' && strpos((string)($row['book'] ?? ''), 'ватсап') !== false) {
      $loggedSpam = isset($row['ts'], $row['ip']);
    }
  }
  check($loggedSpam, 'silent log stores time, IP and the rejected book text');
  if (is_file($data . '/leads.jsonl') && is_file($data . '/spam.jsonl')) {
    check((fileperms($data . '/spam.jsonl') & 0777) === (fileperms($data . '/leads.jsonl') & 0777), 'spam log uses the same permissions as the leads journal');
  }

  $missing = http_json($base . '/send.php', human_payload());
  check($missing['status'] === 400 && ($missing['json']['reason'] ?? '') === 'stamp', 'submission without a stamp is rejected');

  set_now($nowFile, 1700000000 + 31 * 86400);
  $stale = http_json($base . '/send.php', human_payload(['stamp' => $stamp, 'sig' => $sig]));
  check(($stale['json']['reason'] ?? '') === 'stamp', 'month-old tab is asked to refresh');
  set_now($nowFile, 1700000000 + 10 * 86400);
  wipe_guard($data);
  $longOpen = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'long-open@example.com',
  ]));
  check($longOpen['status'] === 200 && !empty($longOpen['json']['ok']), 'tab left open for 10 days still submits');

  set_now($nowFile, 1700000010);
  wipe_guard($data);
  file_put_contents($failFile, "1\n");
  $failedMail = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'retry@example.com',
    'name' => 'Ян',
    'telegram' => '@yan_writer',
  ]));
  check($failedMail['status'] === 502, 'mail failure is reported');
  file_put_contents($failFile, "0\n");
  $retried = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'retry@example.com',
    'name' => 'Ян',
    'telegram' => '@yan_writer',
  ]));
  check($retried['status'] === 200 && !empty($retried['json']['ok']), 'retry after a mail failure is not treated as a duplicate');

  wipe_guard($data);
  $accepted = 0;
  for ($i = 1; $i <= LIKIYA_IP_HOUR_MAX + 1; $i++) {
    $res = http_json($base . '/send.php', human_payload([
      'stamp' => $stamp,
      'sig' => $sig,
      'name' => 'Заявитель ' . $i,
      'email' => 'person' . $i . '@example.com',
      'telegram' => '@person' . $i,
      'book' => 'Отдельная книга номер ' . $i,
    ]), 'POST', ['X-Forwarded-For: 203.0.113.' . $i]);
    if ($i <= LIKIYA_IP_HOUR_MAX) {
      if ($res['status'] === 200 && !empty($res['json']['ok'])) $accepted++;
    } else {
      check($res['status'] === 429 && ($res['json']['reason'] ?? '') === 'rate', 'rate limit ignores a spoofed forwarding header');
    }
  }
  check($accepted === LIKIYA_IP_HOUR_MAX, 'five different applications from one IP are accepted');

  wipe_guard($data);
  $onlyTelegram = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => '',
    'telegram' => '@только_телеграм',
    'name' => 'Мария',
    'book' => 'Повесть без почты, связь только в телеграме',
  ]));
  check($onlyTelegram['status'] === 200 && !empty($onlyTelegram['json']['ok']), 'telegram without email is a valid application');

  $legacy = http_json($base . '/send.php', [
    'name' => 'Иван Петров',
    'email' => 'ivan.petrov@example.com',
    'channel' => 'WhatsApp',
    'contact' => '+7 900 000-00-00',
    'message' => 'Хочу заниматься прозой',
    'stamp' => $stamp,
    'sig' => $sig,
  ]);
  check($legacy['status'] === 200 && !empty($legacy['json']['ok']), 'previous form fields are still accepted with a stamp');

  $legacyMail = mail_count($sink);
  $legacySpam = http_json($base . '/send.php', [
    'name' => 'Ирина',
    'email' => 'legacy.callback@example.com',
    'channel' => 'email',
    'contact' => '',
    'message' => 'Если не получится дозвониться, напишите мне в макс или ватсап +79952608229',
    'stamp' => $stamp,
    'sig' => $sig,
  ]);
  check(!empty($legacySpam['json']['ok']), 'legacy callback spam looks like success');
  check(mail_count($sink) === $legacyMail, 'legacy callback spam does not send a letter');
  $legacyRows = jsonl_rows($data . '/spam.jsonl');
  $legacyLogged = false;
  foreach ($legacyRows as $row) {
    if (($row['reason'] ?? '') === 'content' && ($row['email'] ?? '') === 'legacy.callback@example.com') $legacyLogged = true;
  }
  check($legacyLogged, 'legacy callback spam is written to the silent log');

  @unlink($data . '/spam.jsonl');
  @mkdir($data . '/spam.jsonl', 0700);
  $beforeFailMail = mail_count($sink);
  $honeyAfterLogFail = http_json($base . '/send.php', human_payload([
    'stamp' => $stamp,
    'sig' => $sig,
    'email' => 'log.fail@example.com',
    'zp_confirm' => 'https://spam.example',
  ]));
  check($honeyAfterLogFail['status'] === 200 && !empty($honeyAfterLogFail['json']['ok']), 'honeypot still succeeds when the silent log cannot be written');
  check(mail_count($sink) === $beforeFailMail, 'unwritable silent log still does not send mail');
  @rmdir($data . '/spam.jsonl');
}


proc_terminate($proc);
proc_close($proc);

if ($failures > 0) {
  fwrite(STDERR, "\n$failures failed\n");
  if (is_file($log)) fwrite(STDERR, file_get_contents($log));
  exit(1);
}
fwrite(STDOUT, "\nall checks passed\n");
exit(0);
