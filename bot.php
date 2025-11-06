<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use DateTime;
use DateTimeZone;
use Telegram\Bot\Api;
use Telegram\Bot\Keyboard\ForceReply;
use Telegram\Bot\Keyboard\Keyboard;
use Telegram\Bot\Objects\Update;
use Throwable;

const BOT_TOKEN = '8225353587:AAFDEsuXloUGiifIAv4F10_5Gw8adq-uobA';
const DATA_FILE = __DIR__ . '/bot_data.json';
const STATE_FILE = __DIR__ . '/user_states.json';
const TEMPMAIL_API_BASE = 'https://tempmail.plus/api';
const TEMPMAIL_DOMAINS = [
    'mailto.plus',
    'fexpost.com',
    'fexbox.org',
    'mailbox.in.ua',
    'rover.info',
    'chitthi.in',
    'fextemp.com',
    'any.pink',
    'merepost.com',
];
const TEMPMAIL_USER_AGENT = 'TempMailTelegramBot/1.0 (+https://tempmail.plus)';
const DEFAULT_MAIL_LIMIT = 5;

$telegram = new Api(BOT_TOKEN);
$data = load_data();
$user_states = load_states();
$users = &$data['users'];

if (PHP_SAPI === 'cli') {
    echo "Temp mail bot bootstrap complete" . PHP_EOL;
    return;
}

try {
    $update = $telegram->getWebhookUpdate();
    if ($update instanceof Update) {
        handleUpdate($update);
    }
    http_response_code(200);
    echo 'OK';
} catch (Throwable $exception) {
    error_log('TempMail bot error: ' . $exception->getMessage());
    http_response_code(200);
    echo 'OK';
}

// -----------------------------------------------------------------------------
// Core update handling
// -----------------------------------------------------------------------------

function handleUpdate(Update $update): void
{
    global $telegram, $data, $users, $user_states;

    if ($message = $update->getMessage()) {
        $uid = (string) $message->getFrom()->getId();
        $chatId = $message->getChat()->getId();
        $user = &ensure_user_profile($users, $uid);
        $text = (string) ($message->getText() ?? '');

        if (process_state_step($uid, $chatId, $text)) {
            save_data($data);
            return;
        }

        switch (norm_text($text)) {
            case '/start':
            case 'start':
                greet_user($chatId, $user);
                break;
            case '🏠 main menu':
            case 'main menu':
                greet_user($chatId, $user);
                break;
            case '📬 current email':
                show_current_email($chatId, $user);
                break;
            case '🆕 new random email':
                $user = assign_random_email_to_user($uid);
                save_data($data);
                sendMessage(
                    $chatId,
                    "Generated a fresh temp address for you:\n" . $user['email'] . "\n\nUse '📥 Check Inbox' to see new mail.",
                    main_menu()
                );
                break;
            case '✍️ custom alias':
                start_custom_alias_flow($uid, $chatId);
                break;
            case '📥 check inbox':
                show_inbox($chatId, $user);
                save_data($data);
                break;
            default:
                sendMessage(
                    $chatId,
                    "I didn't catch that. Please use the menu buttons below.",
                    main_menu()
                );
                break;
        }
    } elseif ($callbackQuery = $update->getCallbackQuery()) {
        handle_callback_query($callbackQuery);
    }

    save_data($data);
    save_states($user_states);
}

// -----------------------------------------------------------------------------
// Message flows
// -----------------------------------------------------------------------------

function greet_user(int $chatId, array $user): void
{
    $email = $user['email'] ?? null;
    $message = [
        "👋 Welcome to your TempMail bot!",
    ];

    if ($email) {
        $message[] = '';
        $message[] = 'Your current address:';
        $message[] = $email;
    } else {
        $message[] = '';
        $message[] = "Tap '🆕 New Random Email' to generate your first address.";
    }

    $message[] = '';
    $message[] = "Use '📥 Check Inbox' to fetch your latest messages.";

    sendMessage($chatId, implode("\n", $message), main_menu());
}

function show_current_email(int $chatId, array $user): void
{
    $email = $user['email'] ?? null;
    if (!$email) {
        sendMessage(
            $chatId,
            "You don't have an active temp address yet. Tap '🆕 New Random Email' to create one.",
            main_menu()
        );
        return;
    }

    $updated = format_timestamp($user['last_updated_at'] ?? $user['created_at'] ?? null);

    $lines = [
        '📬 Current temp address:',
        $email,
    ];

    if ($updated) {
        $lines[] = '';
        $lines[] = 'Last changed: ' . $updated;
    }

    $lines[] = '';
    $lines[] = "Use '📥 Check Inbox' to read incoming mail.";

    sendMessage($chatId, implode("\n", $lines), main_menu());
}

function start_custom_alias_flow(string $uid, int $chatId): void
{
    global $user_states;

    $user_states[$uid] = ['type' => 'awaiting_alias'];
    save_states($user_states);

    $forceReply = ForceReply::make(['selective' => true]);
    sendMessage(
        $chatId,
        "Send the alias you want to use.\nAllowed characters: letters, numbers, '.', '-' and '_'.\nLength: 3-30 characters.\nType 'cancel' to abort.",
        $forceReply
    );
}

function show_inbox(int $chatId, array &$user): void
{
    $email = $user['email'] ?? null;
    if (!$email) {
        sendMessage(
            $chatId,
            "You don't have an active temp address yet. Generate one first.",
            main_menu()
        );
        return;
    }

    $response = perform_tempmail_get('/mails', [
        'email' => $email,
        'limit' => DEFAULT_MAIL_LIMIT,
    ]);

    if (!$response['ok']) {
        sendMessage(
            $chatId,
            '⚠️ Failed to load inbox: ' . $response['error'],
            main_menu()
        );
        return;
    }

    $result = $response['data'];
    $mailList = $result['mail_list'] ?? [];
    $totalCount = (int) ($result['count'] ?? 0);

    $user['last_mail_check'] = timestamp_now();
    $user['last_mail_id'] = $mailList[0]['mail_id'] ?? null;

    sendMessage(
        $chatId,
        sprintf(
            "Inbox for %s — showing up to %d message(s). Total on server: %d.",
            $email,
            DEFAULT_MAIL_LIMIT,
            $totalCount
        ),
        main_menu()
    );

    if (empty($mailList)) {
        sendMessage($chatId, 'No messages yet. Try again later.');
        return;
    }

    foreach ($mailList as $mail) {
        $summary = format_mail_summary($mail);
        $keyboard = Keyboard::make()->inline();
        $keyboard->row(
            Keyboard::inlineButton([
                'text' => '📄 View',
                'callback_data' => 'open|' . $mail['mail_id'],
            ])
        );

        sendMessage($chatId, $summary, $keyboard);
    }
}

// -----------------------------------------------------------------------------
// Callback handling
// -----------------------------------------------------------------------------

function handle_callback_query($callbackQuery): void
{
    global $telegram, $users, $user_states, $data;

    $chatId = $callbackQuery->getMessage()->getChat()->getId();
    $uid = (string) $callbackQuery->getFrom()->getId();
    $dataString = (string) $callbackQuery->getData();
    $user = &ensure_user_profile($users, $uid);

    if (str_starts_with($dataString, 'domain|')) {
        $selectedDomain = strtolower(substr($dataString, 7));
        $state = $user_states[$uid] ?? null;

        if (($state['type'] ?? null) !== 'choosing_domain') {
            answerCallbackQuery($callbackQuery->getId(), 'Please start the alias setup again.');
            return;
        }

        if (!is_valid_domain($selectedDomain)) {
            answerCallbackQuery($callbackQuery->getId(), 'Unsupported domain.');
            return;
        }

        $alias = (string) $state['alias'];
        unset($user_states[$uid]);
        save_states($user_states);

        $user = assign_email_profile($users, $uid, $alias, $selectedDomain);
        save_data($data);

        answerCallbackQuery($callbackQuery->getId(), 'Updated!');
        sendMessage(
            $chatId,
            sprintf("Your new temp address is:\n%s", $user['email']),
            main_menu()
        );
    } elseif ($dataString === 'cancel_domain') {
        unset($user_states[$uid]);
        save_states($user_states);
        answerCallbackQuery($callbackQuery->getId(), 'Cancelled.');
        sendMessage($chatId, 'Custom alias setup cancelled.', main_menu());
    } elseif (str_starts_with($dataString, 'open|')) {
        $mailId = substr($dataString, 5);
        if (!ctype_digit($mailId)) {
            answerCallbackQuery($callbackQuery->getId(), 'Invalid mail id.');
            return;
        }

        $email = $user['email'] ?? null;
        if (!$email) {
            answerCallbackQuery($callbackQuery->getId(), 'No active temp address.');
            sendMessage($chatId, "Generate an address first using '🆕 New Random Email'.", main_menu());
            return;
        }

        $response = perform_tempmail_get('/mails/' . $mailId, ['email' => $email]);

        if (!$response['ok']) {
            answerCallbackQuery($callbackQuery->getId(), 'Failed to load message.');
            sendMessage($chatId, '⚠️ Could not load that message: ' . $response['error']);
            return;
        }

        $mail = $response['data'];
        $body = extract_mail_body($mail);
        $messageText = format_mail_detail($mail, $body);

        answerCallbackQuery($callbackQuery->getId(), 'Opening message...');
        sendMessage($chatId, $messageText);
    } else {
        answerCallbackQuery($callbackQuery->getId(), 'Unsupported action.');
    }
}

// -----------------------------------------------------------------------------
// State machine helpers
// -----------------------------------------------------------------------------

function process_state_step(string $uid, int $chatId, ?string $text): bool
{
    global $user_states;

    if (!isset($user_states[$uid])) {
        return false;
    }

    $state = $user_states[$uid];
    $normalized = norm_text((string) $text);

    if (in_array($normalized, ['cancel', '/cancel', '❌ cancel'], true)) {
        unset($user_states[$uid]);
        save_states($user_states);
        sendMessage($chatId, 'Custom alias flow cancelled.', main_menu());
        return true;
    }

    if (($state['type'] ?? null) === 'awaiting_alias') {
        $alias = sanitize_alias_input((string) $text);
        if (!is_valid_alias($alias)) {
            sendMessage(
                $chatId,
                "Alias must be 3-30 characters using letters, numbers, '.', '-' or '_' only. Try again or type 'cancel'."
            );
            return true;
        }

        $user_states[$uid] = ['type' => 'choosing_domain', 'alias' => $alias];
        save_states($user_states);

        sendMessage(
            $chatId,
            sprintf('Great! Pick a domain for %s.', $alias),
            domain_selection_keyboard()
        );
        return true;
    }

    if (($state['type'] ?? null) === 'choosing_domain') {
        sendMessage(
            $chatId,
            'Please choose a domain using the buttons below.',
            domain_selection_keyboard()
        );
        return true;
    }

    // Unknown state fallback
    unset($user_states[$uid]);
    save_states($user_states);
    return false;
}

// -----------------------------------------------------------------------------
// API helpers
// -----------------------------------------------------------------------------

function perform_tempmail_get(string $path, array $query = []): array
{
    $url = TEMPMAIL_API_BASE . $path;
    if ($query) {
        $url .= '?' . http_build_query($query);
    }

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FAILONERROR => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => TEMPMAIL_USER_AGENT,
    ]);

    $body = curl_exec($curl);
    if ($body === false) {
        $error = curl_error($curl);
        curl_close($curl);
        return ['ok' => false, 'error' => $error ?: 'cURL error'];
    }

    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    $json = json_decode($body, true);
    if (!is_array($json)) {
        return ['ok' => false, 'error' => 'Invalid JSON from TempMail'];
    }

    if ($status < 200 || $status >= 300) {
        $errorText = $json['err']['message'] ?? ('HTTP ' . $status);
        return ['ok' => false, 'error' => $errorText];
    }

    if (($json['result'] ?? true) === false && isset($json['err']['message'])) {
        return ['ok' => false, 'error' => $json['err']['message']];
    }

    return ['ok' => true, 'data' => $json];
}

// -----------------------------------------------------------------------------
// Formatting helpers
// -----------------------------------------------------------------------------

function format_mail_summary(array $mail): string
{
    $fromName = trim((string) ($mail['from_name'] ?? ''));
    $fromMail = trim((string) ($mail['from_mail'] ?? ''));
    $subject = trim((string) ($mail['subject'] ?? '(No subject)'));
    $time = trim((string) ($mail['time'] ?? ''));
    $attachments = (int) ($mail['attachment_count'] ?? 0);

    $from = $fromName !== '' ? $fromName : ($fromMail !== '' ? $fromMail : 'Unknown sender');

    $lines = [
        '📨 Mail ID: ' . ($mail['mail_id'] ?? 'N/A'),
        'From: ' . $from,
        'Subject: ' . ($subject !== '' ? $subject : '(No subject)'),
    ];

    if ($time !== '') {
        $lines[] = 'Received: ' . $time . ' (server time)';
    }

    if ($attachments > 0) {
        $lines[] = 'Attachments: ' . $attachments;
    }

    $lines[] = "Tap '📄 View' to read.";

    return implode("\n", $lines);
}

function extract_mail_body(array $mail): string
{
    $text = trim((string) ($mail['text'] ?? ''));

    if ($text === '' && isset($mail['html'])) {
        $html = (string) $mail['html'];
        $text = trim(strip_tags(html_entity_decode($html)));
    }

    if ($text === '') {
        $text = '(No body content)';
    }

    return truncate_text($text, 3500);
}

function format_mail_detail(array $mail, string $body): string
{
    $lines = [];
    $subject = trim((string) ($mail['subject'] ?? '(No subject)'));
    $from = trim((string) ($mail['from'] ?? $mail['from_mail'] ?? 'Unknown sender'));
    $to = trim((string) ($mail['to'] ?? ''));  
    $date = trim((string) ($mail['date'] ?? ''));

    $lines[] = 'Subject: ' . ($subject !== '' ? $subject : '(No subject)');
    $lines[] = 'From: ' . ($from !== '' ? $from : 'Unknown sender');
    if ($to !== '') {
        $lines[] = 'To: ' . $to;
    }
    if ($date !== '') {
        $lines[] = 'Date: ' . $date;
    }

    $attachments = $mail['attachments'] ?? [];
    if (is_array($attachments) && count($attachments) > 0) {
        $lines[] = 'Attachments: ' . count($attachments) . ' (download via https://tempmail.plus)';
    }

    $lines[] = str_repeat('-', 32);
    $lines[] = $body;

    return implode("\n", $lines);
}

function truncate_text(string $text, int $limit): string
{
    if (function_exists('mb_strlen')) {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }
        return mb_substr($text, 0, $limit - 20, 'UTF-8') . "\n...\n(message truncated)";
    }

    if (strlen($text) <= $limit) {
        return $text;
    }

    return substr($text, 0, $limit - 20) . "\n...\n(message truncated)";
}

// -----------------------------------------------------------------------------
// Utility helpers
// -----------------------------------------------------------------------------

function main_menu(): Keyboard
{
    return Keyboard::make([
        'keyboard' => [
            ['📬 Current Email', '📥 Check Inbox'],
            ['🆕 New Random Email', '✍️ Custom Alias'],
        ],
        'resize_keyboard' => true,
        'one_time_keyboard' => false,
    ]);
}

function domain_selection_keyboard(): Keyboard
{
    $keyboard = Keyboard::make()->inline();
    $row = [];

    foreach (TEMPMAIL_DOMAINS as $domain) {
        $row[] = Keyboard::inlineButton([
            'text' => '@' . $domain,
            'callback_data' => 'domain|' . $domain,
        ]);

        if (count($row) === 3) {
            $keyboard->row(...$row);
            $row = [];
        }
    }

    if (!empty($row)) {
        $keyboard->row(...$row);
    }

    $keyboard->row(Keyboard::inlineButton(['text' => '❌ Cancel', 'callback_data' => 'cancel_domain']));

    return $keyboard;
}

function norm_text($value): string
{
    if (!is_string($value)) {
        return '';
    }

    $trimmed = trim($value);
    $lower = function_exists('mb_strtolower')
        ? mb_strtolower($trimmed, 'UTF-8')
        : strtolower($trimmed);

    $parts = array_filter(explode(' ', $lower));
    return implode(' ', $parts);
}

function sanitize_alias_input(string $input): string
{
    $alias = strtolower(trim($input));
    $alias = preg_replace('/\s+/', '', $alias);
    return preg_replace('/[^a-z0-9._-]/', '', $alias) ?? '';
}

function is_valid_alias(string $alias): bool
{
    $length = strlen($alias);
    if ($length < 3 || $length > 30) {
        return false;
    }

    return (bool) preg_match('/^[a-z0-9._-]+$/', $alias);
}

function is_valid_domain(string $domain): bool
{
    return in_array($domain, TEMPMAIL_DOMAINS, true);
}

function get_random_domain(): string
{
    $domains = TEMPMAIL_DOMAINS;
    return $domains[random_int(0, count($domains) - 1)];
}

function generate_random_alias(int $length = 10): string
{
    $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $alias = '';
    $max = strlen($alphabet) - 1;

    for ($i = 0; $i < $length; $i++) {
        $alias .= $alphabet[random_int(0, $max)];
    }

    return $alias;
}

function timestamp_now(): string
{
    return gmdate('c');
}

function format_timestamp(?string $iso): ?string
{
    if (!$iso) {
        return null;
    }

    $dt = DateTime::createFromFormat(DateTime::ATOM, $iso);
    if (!$dt) {
        $dt = new DateTime($iso);
    }

    if ($dt) {
        $dt->setTimezone(new DateTimeZone('UTC'));
        return $dt->format('Y-m-d H:i:s T');
    }

    return null;
}

function sendMessage(int $chatId, string $text, $replyMarkup = null): void
{
    global $telegram;

    $params = [
        'chat_id' => $chatId,
        'text' => $text,
    ];

    if ($replyMarkup) {
        $params['reply_markup'] = $replyMarkup;
    }

    $telegram->sendMessage($params);
}

function answerCallbackQuery(string $callbackId, string $text = null, bool $alert = false): void
{
    global $telegram;

    $params = ['callback_query_id' => $callbackId];
    if ($text !== null) {
        $params['text'] = $text;
    }
    if ($alert) {
        $params['show_alert'] = true;
    }

    $telegram->answerCallbackQuery($params);
}

// -----------------------------------------------------------------------------
// Data persistence helpers
// -----------------------------------------------------------------------------

function load_data(): array
{
    if (file_exists(DATA_FILE)) {
        $decoded = json_decode(file_get_contents(DATA_FILE), true);
        $data = is_array($decoded) ? $decoded : [];
    } else {
        $data = [];
    }

    if (!isset($data['users']) || !is_array($data['users'])) {
        $data['users'] = [];
    }

    return $data;
}

function save_data(array $data): void
{
    file_put_contents(DATA_FILE, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function load_states(): array
{
    if (file_exists(STATE_FILE)) {
        $decoded = json_decode(file_get_contents(STATE_FILE), true);
        return is_array($decoded) ? $decoded : [];
    }

    return [];
}

function save_states(array $states): void
{
    file_put_contents(STATE_FILE, json_encode($states, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function &ensure_user_profile(array &$users, string $uid): array
{
    if (!isset($users[$uid]) || !is_array($users[$uid])) {
        $users[$uid] = create_profile(generate_random_alias(), get_random_domain());
    } else {
        $users[$uid] = normalise_profile($users[$uid]);
    }

    return $users[$uid];
}

function create_profile(string $alias, string $domain): array
{
    $alias = sanitize_alias_input($alias);
    if (!is_valid_alias($alias)) {
        $alias = generate_random_alias();
    }

    if (!is_valid_domain($domain)) {
        $domain = TEMPMAIL_DOMAINS[0];
    }

    $now = timestamp_now();

    return [
        'alias' => $alias,
        'domain' => $domain,
        'email' => sprintf('%s@%s', $alias, $domain),
        'created_at' => $now,
        'last_updated_at' => $now,
        'last_mail_check' => null,
        'last_mail_id' => null,
    ];
}

function normalise_profile(array $profile): array
{
    $alias = sanitize_alias_input((string) ($profile['alias'] ?? ''));
    if (!is_valid_alias($alias)) {
        $alias = generate_random_alias();
    }

    $domain = strtolower(trim((string) ($profile['domain'] ?? '')));
    if (!is_valid_domain($domain)) {
        $domain = TEMPMAIL_DOMAINS[0];
    }

    $profile['alias'] = $alias;
    $profile['domain'] = $domain;
    $profile['email'] = sprintf('%s@%s', $alias, $domain);
    $profile['created_at'] = $profile['created_at'] ?? timestamp_now();
    $profile['last_updated_at'] = $profile['last_updated_at'] ?? $profile['created_at'];
    $profile['last_mail_check'] = $profile['last_mail_check'] ?? null;
    $profile['last_mail_id'] = $profile['last_mail_id'] ?? null;

    return $profile;
}

function assign_email_profile(array &$users, string $uid, string $alias, string $domain): array
{
    $now = timestamp_now();
    $profile = $users[$uid] ?? [];

    if (!isset($profile['created_at'])) {
        $profile['created_at'] = $now;
    }

    $alias = sanitize_alias_input($alias);
    if (!is_valid_alias($alias)) {
        $alias = generate_random_alias();
    }

    $domain = strtolower(trim($domain));
    if (!is_valid_domain($domain)) {
        $domain = TEMPMAIL_DOMAINS[0];
    }

    $profile['alias'] = $alias;
    $profile['domain'] = $domain;
    $profile['email'] = sprintf('%s@%s', $alias, $domain);
    $profile['last_updated_at'] = $now;
    $profile['last_mail_check'] = null;
    $profile['last_mail_id'] = null;

    $users[$uid] = $profile;
    return $users[$uid];
}

function assign_random_email_to_user(string $uid): array
{
    global $users;

    return assign_email_profile($users, $uid, generate_random_alias(), get_random_domain());
}

