<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

define('VK_API_VERSION', '5.199');
define('VK_GROUP_TOKEN', trim((string)(getenv('VK_GROUP_TOKEN') ?: '')));
define('VK_CONFIRMATION_TOKEN', trim((string)(getenv('VK_CONFIRMATION_TOKEN') ?: '')));
define('VK_SECRET_KEY', trim((string)(getenv('VK_SECRET_KEY') ?: '')));

// ID беседы для заявок (узнаётся командой /id в нужной беседе, например 2000000001)
define('ORDER_CHAT_PEER_ID', (int)(getenv('ORDER_CHAT_PEER_ID') ?: 0));

// Ссылка на тему/раздел отзывов (можно поменять в переменных BotHost)
define('REVIEWS_URL', trim((string)(getenv('REVIEWS_URL') ?: 'https://vk.com/club243796188')));

// Владельцы бота (могут использовать /setchat и управлять заказами в любом чате)
$envOwners = trim((string)(getenv('OWNER_VK_ID') ?: '831772755,749573883'));
$ownerIds = array_values(array_unique(array_filter(
    array_map('intval', preg_split('/[\s,;]+/', $envOwners)),
    fn($id) => $id > 0
)));
if (empty($ownerIds)) {
    $ownerIds = [831772755, 749573883];
}
define('BOT_OWNER_IDS', $ownerIds);

define('DATA_DIR', '/app/data');
if (!is_dir(DATA_DIR)) {
    @mkdir(DATA_DIR, 0777, true);
}

// Каталог услуг магазина
define('SHOP_SERVICES', [
    'forum' => [
        'title'       => 'Форум',
        'emoji'       => '🌐',
        'description' => 'Создание форума с 0 — установка движка, базовая настройка и полная готовность к запуску вашего проекта.',
    ],
    'site' => [
        'title'       => 'Сайт',
        'emoji'       => '💻',
        'description' => 'Разработка сайта с нуля под ваши запросы — современный дизайн, адаптивность и нужный функционал.',
    ],
    'forum_setup' => [
        'title'       => 'Настройка форума',
        'emoji'       => '⚙️',
        'description' => 'Сделать роли, помочь с настройкой, разделами, правами доступа и доработкой уже существующего форума.',
    ],
    'plugins' => [
        'title'       => 'Плагины',
        'emoji'       => '🧩',
        'description' => 'Помочь залить, найти нужный плагин или создать его с нуля под задачи вашего форума.',
    ],
]);

function isOwner(int $vkId): bool {
    return in_array($vkId, BOT_OWNER_IDS, true);
}

function makeInlineKeyboard(array $rows): string {
    $vkRows = [];
    foreach ($rows as $row) {
        $vkRow = [];
        foreach ($row as $btn) {
            $type = (string)($btn['type'] ?? 'callback');
            if ($type === 'open_link') {
                $link = trim((string)$btn['link']);
                if (!preg_match('#^https?://#i', $link)) {
                    $link = 'https://' . ltrim($link, '/');
                }
                $vkRow[] = [
                    'action' => [
                        'type'  => 'open_link',
                        'link'  => $link,
                        'label' => mb_substr((string)$btn['label'], 0, 40),
                    ],
                ];
            } else {
                $item = [
                    'action' => [
                        'type'    => ($type === 'text' ? 'text' : 'callback'),
                        'label'   => mb_substr((string)$btn['label'], 0, 40),
                        'payload' => json_encode($btn['payload'] ?? [], JSON_UNESCAPED_UNICODE),
                    ],
                ];
                if (!empty($btn['color'])) {
                    $item['color'] = (string)$btn['color'];
                }
                $vkRow[] = $item;
            }
        }
        if (!empty($vkRow)) {
            $vkRows[] = $vkRow;
        }
    }
    return json_encode(['inline' => true, 'buttons' => $vkRows], JSON_UNESCAPED_UNICODE);
}

/**
 * Постоянная нижняя клавиатура с кнопкой «Магазин» в ЛС сообщества
 */
function getBottomMenuKeyboard(): string {
    return json_encode([
        'one_time' => false,
        'inline'   => false,
        'buttons'  => [
            [
                [
                    'action' => [
                        'type'    => 'text',
                        'label'   => '🛒 Магазин',
                        'payload' => json_encode(['cmd' => 'shop'], JSON_UNESCAPED_UNICODE),
                    ],
                    'color' => 'positive',
                ],
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);
}

function vkApi(string $method, array $params = []): array {
    static $ch = null;
    static $lastUsed = 0;

    $params['access_token'] = VK_GROUP_TOKEN;
    $params['v'] = VK_API_VERSION;
    $url = 'https://api.vk.com/method/' . $method;

    $now = time();
    if ($ch === null || ($now - $lastUsed) > 45) {
        if ($ch !== null) curl_close($ch);
        $ch = curl_init();
    }
    $lastUsed = $now;

    curl_setopt_array($ch, [
        CURLOPT_URL               => $url,
        CURLOPT_POST              => true,
        CURLOPT_POSTFIELDS        => http_build_query($params),
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_CONNECTTIMEOUT    => 2,
        CURLOPT_TIMEOUT           => 8,
        CURLOPT_NOSIGNAL          => 1,
        CURLOPT_TCP_NODELAY       => 1,
        CURLOPT_DNS_CACHE_TIMEOUT => 3600,
        CURLOPT_IPRESOLVE         => CURL_IPRESOLVE_V4,
        CURLOPT_HTTP_VERSION      => CURL_HTTP_VERSION_2_0,
        CURLOPT_ENCODING          => '',
    ]);

    $res = curl_exec($ch);
    if ($res === false) {
        curl_close($ch);
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL               => $url,
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => http_build_query($params),
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_CONNECTTIMEOUT    => 3,
            CURLOPT_TIMEOUT           => 8,
            CURLOPT_NOSIGNAL          => 1,
            CURLOPT_IPRESOLVE         => CURL_IPRESOLVE_V4,
        ]);
        $res = curl_exec($ch);
    }

    if ($res === false) {
        return ['error' => ['error_code' => -1, 'error_msg' => 'Network error']];
    }
    return json_decode((string)$res, true) ?? [];
}

function answerCallbackEvent(string $eventId, int $userId, int $peerId, string $snackbarText = ''): void {
    $params = [
        'event_id' => $eventId,
        'user_id'  => $userId,
        'peer_id'  => $peerId,
    ];
    if ($snackbarText !== '') {
        $params['event_data'] = json_encode([
            'type' => 'show_snackbar',
            'text' => mb_substr($snackbarText, 0, 90),
        ], JSON_UNESCAPED_UNICODE);
    }
    vkApi('messages.sendMessageEventAnswer', $params);
}

function sendNewMessage(int $peerId, string $text, ?string $keyboard = null): array {
    $params = [
        'peer_ids'         => (string)$peerId,
        'message'          => $text,
        'random_id'        => random_int(1, PHP_INT_MAX),
        'dont_parse_links' => 1,
    ];
    if ($keyboard !== null) {
        $params['keyboard'] = $keyboard;
    }
    $res = vkApi('messages.send', $params);
    $cmid = (int)($res['response'][0]['conversation_message_id'] ?? 0);
    return ['cmid' => $cmid, 'raw' => $res];
}

function editMessage(int $peerId, int $cmid, string $text, ?string $keyboard = null): bool {
    if ($cmid <= 0) return false;
    $params = [
        'peer_id'                 => $peerId,
        'conversation_message_id' => $cmid,
        'message'                 => $text,
        'dont_parse_links'        => 1,
    ];
    if ($keyboard !== null) {
        $params['keyboard'] = $keyboard;
    }
    $res = vkApi('messages.edit', $params);
    return !isset($res['error']);
}

function getVkUserName(int $vkId): string {
    $res = vkApi('users.get', ['user_ids' => (string)$vkId]);
    $u = $res['response'][0] ?? null;
    if (is_array($u) && !empty($u['first_name'])) {
        return trim((string)$u['first_name'] . ' ' . (string)($u['last_name'] ?? ''));
    }
    return "id{$vkId}";
}
