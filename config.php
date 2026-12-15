<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

define('VK_API_VERSION', '5.199');
define('VK_GROUP_TOKEN', trim((string)(getenv('VK_GROUP_TOKEN') ?: '')));
define('VK_CONFIRMATION_TOKEN', trim((string)(getenv('VK_CONFIRMATION_TOKEN') ?: '')));
define('VK_SECRET_KEY', trim((string)(getenv('VK_SECRET_KEY') ?: '')));

// ID беседы для заявок (узнаётся командой /id в нужной беседе, например 2000000001)
define('ORDER_CHAT_PEER_ID', (int)(getenv('ORDER_CHAT_PEER_ID') ?: 0));

// Ссылка на тему/раздел отзывов
define('REVIEWS_URL', trim((string)(getenv('REVIEWS_URL') ?: 'https://m.vk.ru/club243796188')));

// Владельцы бота
$envOwners = trim((string)(getenv('OWNER_VK_ID') ?: '831772755,749573883'));
$ownerIds = array_values(array_unique(array_filter(
    array_map('intval', preg_split('/[\s,;]+/', $envOwners)),
    fn($id) => $id > 0
)));
if (empty($ownerIds)) {
    $ownerIds = [831772755, 749573883];
}
define('BOT_OWNER_IDS', $ownerIds);

// Интервал авто-рассылки по умолчанию: 30 минут = 1800 секунд
define('DEFAULT_BROADCAST_INTERVAL_SEC', max(60, (int)(getenv('BROADCAST_INTERVAL_SEC') ?: 1800)));
// Анти-спам задержка на срабатывание триггера в одном чате (секунд)
define('DEFAULT_TRIGGER_COOLDOWN_SEC', max(5, (int)(getenv('TRIGGER_COOLDOWN_SEC') ?: 120)));

define('DATA_DIR', '/app/data');
if (!is_dir(DATA_DIR)) {
    @mkdir(DATA_DIR, 0777, true);
}

// Пост №1 в очереди рассылки (каждые 30 мин по очереди с постом №2)
define('DEFAULT_PROMO_TEXT', <<<'TXT'
Запусти современный форум уже сегодня вместе с LUMINA 🚀

Качественный внешний вид и удобный функционал — лицо любого проекта. Мы берем на себя всю техническую рутину и дизайн по максимально доступным ценам.

Что мы предлагаем:

💎 Создание форума под ключ — 100 руб. (установка, базовая настройка, готовность к работе)

🎨 Стиль на заказ — 150 руб. (современный дизайн под тематику твоего проекта)

⚙️ Плагин на заказ — 200 руб. (нужный функционал, которого нет в паблике)

Дополнительная помощь — 50 руб.:

— Настройка прав, разделов и категорий с нуля;

— Создание стильных красок (ролей) для администрации и игроков/пользователей;

— Помощь в доработке и настройке уже существующего форума.

Не трать время на сложные мануалы — доверь работу нам.

👉 Ждем тебя в ЛС сообщества для обсуждения заказа!

сообщество-
https://m.vk.ru/club243796188

ТГК:
https://t.me/luminaforum
TXT
);

// Пост №2 в очереди рассылки — Набор медиа в LUMINA
define('DEFAULT_MEDIA_TEXT', <<<'TXT'
🎬 LUMINA открывает набор медиа-партнёров! 🚀

Снимаешь ролики по CRMP / SA-MP, ведёшь YouTube, TikTok, Shorts, VK Клипы или активный паблик/беседу? Зарабатывай и прокачивай свой проект вместе с нами!

Что мы даём нашим медиа:

💸 Процент с каждого приведённого клиента (по твоему нику или промокоду)

💎 Бесплатное создание форума, стильных красок (ролей), дизайна или плагинов под твой проект

⚡ Приоритетную техническую поддержку и помощь с настройкой форума 24/7

🔥 Эксклюзивные бонусы и повышение процента для активных контент-мейкеров

Требования минимальные — желание снимать/рекомендовать нас и живая аудитория.

👉 Хочешь в команду? Пиши в ЛС сообщества или жми кнопку «🎬 Сотрудничество / Медиа» в магазине!

сообщество-
https://m.vk.ru/club243796188

ТГК:
https://t.me/luminaforum
TXT
);

// Триггер-фразы в беседах (на них бот отвечает reply с промо-постом)
define('DEFAULT_TRIGGERS', [
    'сделать форум',
    'куплю форум',
    'купить форум',
    'разработать форум',
    'ищу форум',
    'нужен форум',
    'создать форум',
    'заказать форум',
    'сделает форум',
    'сделайте форум',
    'форум под ключ',
    'форум сделать',
    'настроить форум',
    'настройка форума',
    'помощь с форумом',
    'стиль форума',
    'стиль для форума',
    'стиль на форум',
    'дизайн форума',
    'краски для форума',
    'краски на форум',
    'разработчик форума',
    'плагин',
    'нужен плагин',
    'сделать плагин',
    'написать плагин',
    'куплю плагин',
    'ищу плагин',
    'xenforo',
    'ксенфоро',
]);

// Каталог услуг магазина в ЛС сообщества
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
    'custom' => [
        'title'       => 'Индивидуальный заказ',
        'emoji'       => '✍️',
        'description' => 'Опишите своими словами любую задачу (форум, сайт, стиль, плагин или комплексная работа) — мы изучим и свяжемся с вами.',
    ],
    'media' => [
        'title'       => 'Сотрудничество / Медиа',
        'emoji'       => '🎬',
        'description' => 'Набор медиа-партнёров LUMINA: процент с приведённых заказов, бесплатные услуги по форумам/стилям/плагинам и поддержка 24/7.',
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
 * Inline-кнопки под постом №1 (Услуги LUMINA)
 */
function getPromoKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['type' => 'open_link', 'link' => 'https://vk.me/club243796188', 'label' => '🛒 Заказать в ЛС'],
        ],
        [
            ['type' => 'open_link', 'link' => 'https://m.vk.ru/club243796188', 'label' => '💬 Сообщество ВК'],
            ['type' => 'open_link', 'link' => 'https://t.me/luminaforum', 'label' => '📢 Наш ТГК'],
        ],
    ]);
}

/**
 * Inline-кнопки под постом №2 (Набор медиа в LUMINA)
 */
function getMediaPromoKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['type' => 'open_link', 'link' => 'https://vk.me/club243796188', 'label' => '🎬 Подать заявку в медиа'],
        ],
        [
            ['type' => 'open_link', 'link' => 'https://m.vk.ru/club243796188', 'label' => '💬 Сообщество ВК'],
            ['type' => 'open_link', 'link' => 'https://t.me/luminaforum', 'label' => '📢 Наш ТГК'],
        ],
    ]);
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

function sendNewMessage(int $peerId, string $text, ?string $keyboard = null, array $extra = []): array {
    $params = [
        'peer_ids'         => (string)$peerId,
        'message'          => $text,
        'random_id'        => random_int(1, PHP_INT_MAX),
        'dont_parse_links' => 1,
    ];
    if ($keyboard !== null) {
        $params['keyboard'] = $keyboard;
    }
    foreach ($extra as $k => $v) {
        $params[$k] = $v;
    }
    $res = vkApi('messages.send', $params);
    $cmid = (int)($res['response'][0]['conversation_message_id'] ?? 0);
    return ['cmid' => $cmid, 'raw' => $res];
}

function replyToMessage(int $peerId, int $cmid, string $text, ?string $keyboard = null): array {
    $extra = [];
    if ($cmid > 0) {
        $extra['forward'] = json_encode([
            'peer_id'                  => $peerId,
            'conversation_message_ids' => [$cmid],
            'is_reply'                 => true,
        ], JSON_UNESCAPED_UNICODE);
    }
    return sendNewMessage($peerId, $text, $keyboard, $extra);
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

function getChatTitle(int $peerId): string {
    $res = vkApi('messages.getConversationsById', ['peer_ids' => (string)$peerId]);
    $title = trim((string)($res['response']['items'][0]['chat_settings']['title'] ?? ''));
    return $title !== '' ? $title : ('Беседа #' . ($peerId - 2000000000));
}
