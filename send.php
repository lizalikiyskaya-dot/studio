<?php
/* Приём заявки и письмо владелице.
   Адрес получателя и почта живут только на сервере (mail → sendmail → msmtp).
   Новая анкета: имя обязательно, Telegram или e-mail — хотя бы одно.
   Старый набор полей (name, email, channel, contact, message) по-прежнему принимается.

   Антиспам без капчи (form-guard.php):
   скрытое поле, которое человек не видит; штамп времени с момента открытия
   формы (слишком быстрые запросы отсекаются, вкладка открытая неделями — нет);
   лимит по IP и по адресу почты; повтор той же анкеты не уходит письмом;
   известные спам-адреса и коллбэк с номером в тексте о книге.
   Тихие отказы пишутся в spam.jsonl рядом с журналом заявок. */

declare(strict_types=1);

require_once __DIR__ . '/form-guard.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const TO_EMAIL  = 'lizalikiyskaya@gmail.com';
const FROM_MAIL = 'lizalikiyskaya@gmail.com';
const FROM_NAME = 'Сайт lizandwriter.ru';
const MAX_BODY  = 65536;

function fail(string $msg, int $code = 400, string $reason = '') {
  http_response_code($code);
  $out = ['ok' => false, 'error' => $msg];
  if ($reason !== '') $out['reason'] = $reason;
  echo json_encode($out, JSON_UNESCAPED_UNICODE);
  exit;
}
function ok_silent(string $reason = '', array $in = [], string $dataDir = '', int $now = 0) {
  if ($reason !== '' && $dataDir !== '') {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    likiya_log_spam($dataDir, $reason, $now > 0 ? $now : likiya_now(), $ip, $in);
  }
  echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
  exit;
}
function hdr(string $s): string { return trim(str_replace(["\r", "\n", "\0"], ' ', $s)); }
function mime(string $s): string { return '=?UTF-8?B?' . base64_encode($s) . '?='; }
function one_of(string $value, array $allowed, string $error): string {
  if (!in_array($value, $allowed, true)) fail($error);
  return $value;
}

function likiya_handle_http(): void {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Метод не поддерживается', 405);

  $raw = file_get_contents('php://input');
  if ($raw === false || strlen($raw) > MAX_BODY) fail('Слишком большой запрос', 413);
  $in = json_decode($raw, true);
  if (!is_array($in)) fail('Некорректные данные');

  $dataDir = likiya_data_dir();
  $key = likiya_form_key($dataDir);
  if ($key === '') fail('Не удалось отправить. Напишите на почту.', 503);
  $now = likiya_now();

  if (($in['op'] ?? '') === 'stamp') {
    $issued = likiya_issue_stamp($now, $key);
    echo json_encode(['ok' => true, 'stamp' => $issued['stamp'], 'sig' => $issued['sig']], JSON_UNESCAPED_UNICODE);
    return;
  }

  if (likiya_honeypot_tripped($in)) ok_silent('honeypot', $in, $dataDir, $now);

  $name = likiya_oneline($in['name'] ?? '');
  if ($name === '') fail('Укажите имя');

  $isNew = array_key_exists('work', $in) || array_key_exists('budget', $in) || array_key_exists('telegram', $in);

  if ($isNew) {
    $email = likiya_oneline($in['email'] ?? '');
    $telegram = likiya_oneline($in['telegram'] ?? '');
    if ($telegram === '' && $email === '') fail('Укажите Telegram или e-mail');
    if ($email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))) fail('Проверьте e-mail');

    $work = one_of(likiya_clean($in['work'] ?? ''), [
      'пока только хочу начать писать',
      'есть идея',
      'есть черновые главы',
      'рукопись готова',
    ], 'Выберите, над чем вы работаете');
    $book = likiya_clean($in['book'] ?? '');
    if ($book === '') fail('Напишите жанр и пару слов о книге');
    $goal = one_of(likiya_clean($in['goal'] ?? ''), [
      'подать в издательство',
      'участвовать в конкурсах',
      'научиться писать и развиваться',
      'другое',
    ], 'Выберите, чего хотите добиться');
    $goalOther = likiya_oneline($in['goal_other'] ?? '');
    if ($goal === 'другое' && $goalOther === '') fail('Напишите, чего хотите добиться');
    $time = one_of(likiya_clean($in['time'] ?? ''), [
      '30–60 минут в день',
      'в основном по выходным',
      'пока не знаю',
    ], 'Выберите, сколько времени готовы уделять книге');
    $budget = one_of(likiya_clean($in['budget'] ?? ''), [
      'да, готов(а) начать',
      'да, но позже',
      'нет, сейчас не по бюджету',
    ], 'Ответьте, подходит ли стоимость');
    $format = one_of(likiya_clean($in['format'] ?? ''), [
      'да',
      'есть вопросы',
    ], 'Ответьте, подходит ли формат');
    $sample = likiya_clean($in['sample'] ?? '');
    if (likiya_clean($in['privacy'] ?? '') === '') fail('Подтвердите согласие с политикой конфиденциальности');

    $rows = [
      'Имя' => $name,
      'Telegram' => $telegram !== '' ? $telegram : '—',
      'E-mail' => $email !== '' ? $email : '—',
      'Над чем работает' => $work,
      'О книге' => $book,
      'Чего хочет добиться' => $goal === 'другое' ? ('другое: ' . $goalOther) : $goal,
      'Сколько времени' => $time,
      'Стоимость' => $budget,
      'Формат без созвонов' => $format,
      'Фрагмент' => $sample !== '' ? $sample : '—',
      'Согласие' => 'да',
    ];
    $replyEmail = $email;
    $otherContact = $telegram;
    $fingerprintBody = implode("\n", [$work, $book, $goal, $goalOther, $time, $budget, $format, $sample]);
  } else {
    $email = likiya_oneline($in['email'] ?? '');
    $channel = likiya_oneline($in['channel'] ?? '');
    $contact = likiya_oneline($in['contact'] ?? '');
    $message = likiya_clean($in['message'] ?? '');
    $news = likiya_clean($in['newsletter'] ?? '');
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Проверьте электронную почту');
    $rows = [
      'Имя' => $name,
      'E-mail' => $email,
      'Способ связи' => $channel !== '' ? $channel : '—',
      'Контакт' => $contact !== '' ? $contact : '—',
      'Сообщение' => $message !== '' ? $message : '—',
      'Рассылка' => $news !== '' ? $news : 'нет',
    ];
    $replyEmail = $email;
    $otherContact = $contact;
    $fingerprintBody = implode("\n", [$channel, $contact, $message, $news]);
  }

  if (likiya_blocked_email($email)) ok_silent('blocked_email', $in, $dataDir, $now);

  $spamText = $isNew ? $book : $message;
  if (likiya_callback_spam($spamText)) ok_silent('content', $in, $dataDir, $now);

  $stamp = is_string($in['stamp'] ?? null) ? (string)$in['stamp'] : '';
  $sig = is_string($in['sig'] ?? null) ? (string)$in['sig'] : '';
  $stampProblem = likiya_stamp_problem($stamp, $sig, $now, $key);
  if ($stampProblem === 'fast') {
    fail('Форма открыта только что. Подождите несколько секунд и отправьте ещё раз.', 400, 'fast');
  }
  if ($stampProblem !== '') {
    fail('Обновите страницу и отправьте заявку ещё раз.', 400, 'stamp');
  }

  $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
  $identity = likiya_identity($email, $otherContact);
  $fingerprint = implode("\n", [
    likiya_fold($name),
    likiya_norm_email($email),
    likiya_fold($otherContact),
    likiya_fold($fingerprintBody),
  ]);
  $ipHash = hash_hmac('sha256', "ip\n" . $ip, $key);
  $idHash = hash_hmac('sha256', "id\n" . $identity, $key);
  $dupHash = hash_hmac('sha256', "dup\n" . $fingerprint, $key);
  $guardPath = $dataDir . '/form-guard.json';
  $reserved = likiya_guard_reserve($guardPath, $ipHash, $idHash, $dupHash, $now);
  // Сбой файла счётчиков не должен закрывать форму: люди всё равно могут написать.
  if (!$reserved['ok'] && $reserved['problem'] !== 'store') {
    if ($reserved['problem'] === 'dup') {
      fail('Такая заявка уже отправлена. Если нужно что-то поправить, напишите на почту.', 409, 'dup');
    }
    if ($reserved['problem'] === 'email') {
      fail('С этого адреса уже пришло несколько заявок. Напишите на почту, если нужно что-то добавить.', 429, 'rate');
    }
    fail('Слишком много заявок подряд. Попробуйте позже.', 429, 'rate');
  }
  $didReserve = !empty($reserved['ok']);

  $html = '<html><head><meta charset="utf-8"></head><body style="font-family:Arial,sans-serif;color:#202020">'
        . '<h2 style="font-weight:400">Новая заявка с сайта</h2>'
        . '<table cellpadding="8" cellspacing="0" border="0" style="border-collapse:collapse">';
  foreach ($rows as $k => $v) {
    $html .= '<tr>'
          .  '<td style="border:1px solid #ececec;background:#f4f4f4;white-space:nowrap;vertical-align:top"><b>' . htmlspecialchars($k, ENT_QUOTES, 'UTF-8') . '</b></td>'
          .  '<td style="border:1px solid #ececec">' . nl2br(htmlspecialchars($v, ENT_QUOTES, 'UTF-8')) . '</td>'
          .  '</tr>';
  }
  $html .= '</table><p style="color:#6a6a6a;font-size:12px">Отправлено с формы lizandwriter.ru, '
        .  date('d.m.Y H:i', $now) . ' (время сервера). Кнопка «Ответить» пишет автору, если в заявке есть e-mail.</p>'
        .  '</body></html>';

  $headerLines = [
    'From: ' . mime(FROM_NAME) . ' <' . FROM_MAIL . '>',
    'MIME-Version: 1.0',
    'Content-Type: text/html; charset=UTF-8',
    'Content-Transfer-Encoding: base64',
  ];
  if ($replyEmail !== '' && filter_var($replyEmail, FILTER_VALIDATE_EMAIL)) {
    $headerLines[] = 'Reply-To: ' . (hdr($name) !== '' ? mime(hdr($name)) . ' <' . hdr($replyEmail) . '>' : hdr($replyEmail));
  }
  $headers = implode("\r\n", $headerLines);
  $subject = mime('Новая заявка с сайта — ' . $name);
  $body = chunk_split(base64_encode($html), 76, "\r\n");

  $sent = likiya_deliver(TO_EMAIL, $subject, $body, $headers, '-f' . FROM_MAIL, $name);
  if (!$sent) {
    if ($didReserve) likiya_guard_release($guardPath, $ipHash, $idHash, $dupHash, $now);
    fail('Письмо не ушло. Попробуйте ещё раз или напишите на почту.', 502);
  }

  @mkdir($dataDir, 0750, true);
  @file_put_contents(
    $dataDir . '/leads.jsonl',
    json_encode(['ts' => date('c', $now), 'ip' => $ip] + $rows, JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND | LOCK_EX
  );

  echo json_encode(['ok' => true]);
}

if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__) {
  likiya_handle_http();
}
