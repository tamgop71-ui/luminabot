<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storage.php';

$uri  = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');

if ($path === '/health' || $path === '/ping') {
    http_response_code(200);
    header('Content-Type: text/plain');
    exit('ok');
}

$rawInput = (string)file_get_contents('php://input');
if ($rawInput === '') {
    http_response_code(200);
    exit('LUMINA Bot v7 (Shop + Custom Order + 30m Queue Broadcast) is running.');
}

$data = json_decode($rawInput, true);
if (!is_array($data) || empty($data['type'])) {
    http_response_code(200);
    exit('ok');
}

// 1. Подтверждение сервера Callback API
if ($data['type'] === 'confirmation') {
    exit(VK_CONFIRMATION_TOKEN);
}

// 2. Проверка секретного ключа
if (VK_SECRET_KEY !== '' && (($data['secret'] ?? '') !== VK_SECRET_KEY)) {
    http_response_code(403);
    exit('invalid secret');
}

// ==========================================================
// КЛАВИАТУРЫ И КАРТОЧКИ МАГАЗИНА
// ==========================================================

function getCatalogKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['label' => '🌐 Форум', 'payload' => ['act' => 'service', 'key' => 'forum'], 'color' => 'primary'],
            ['label' => '💻 Сайт', 'payload' => ['act' => 'service', 'key' => 'site'], 'color' => 'primary'],
        ],
        [
            ['label' => '⚙️ Настройка форума', 'payload' => ['act' => 'service', 'key' => 'forum_setup'], 'color' => 'primary'],
            ['label' => '🧩 Плагины', 'payload' => ['act' => 'service', 'key' => 'plugins'], 'color' => 'primary'],
        ],
        [
            ['label' => '✍️ Описать свой заказ', 'payload' => ['act' => 'custom_order'], 'color' => 'positive'],
        ],
        [
            ['label' => '🎬 Сотрудничество / Медиа', 'payload' => ['act' => 'service', 'key' => 'media'], 'color' => 'secondary'],
        ],
    ]);
}

function getServiceKeyboard(string $serviceKey): string {
    $btnLabel = ($serviceKey === 'media') ? '🎬 Подать заявку в медиа' : '✅ Оформить заказ';
    return makeInlineKeyboard([
        [
            ['label' => $btnLabel, 'payload' => ['act' => 'order_start', 'key' => $serviceKey], 'color' => 'positive'],
        ],
        [
            ['label' => '⬅️ Назад к услугам', 'payload' => ['act' => 'catalog'], 'color' => 'secondary'],
        ],
    ]);
}

function getCustomDescriptionKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['label' => '⬅️ Назад к услугам', 'payload' => ['act' => 'catalog'], 'color' => 'negative'],
        ],
    ]);
}

function getReferralKeyboard(string $serviceKey): string {
    return makeInlineKeyboard([
        [
            ['label' => '⏭ Пропустить', 'payload' => ['act' => 'skip_ref', 'key' => $serviceKey], 'color' => 'secondary'],
            ['label' => '⬅️ Отмена', 'payload' => ['act' => 'catalog'], 'color' => 'negative'],
        ],
    ]);
}

function buildStaffOrderText(array $order): string {
    $statusMap = [
        'new'         => '🆕 Новая заявка',
        'in_progress' => '🛠 В работе',
        'done'        => '✅ Выполнен',
        'rejected'    => '❌ Отклонён',
    ];
    $stLabel = $statusMap[$order['status'] ?? 'new'] ?? '🆕 Новая заявка';

    $lines = [
        "✦ ── ЗАЯВКА #{$order['id']} • {$stLabel} ── ✦",
        "",
        "👤 Клиент: [id{$order['user_id']}|{$order['user_name']}]",
        "📦 Услуга: {$order['service_emoji']} {$order['service_title']}",
    ];

    if (!empty($order['custom_description'])) {
        $lines[] = "📝 Описание заказа:\n{$order['custom_description']}";
    }

    $lines[] = "📢 Откуда узнал / кто привёл: {$order['referral']}";
    $lines[] = "🕒 Создан: " . date('d.m.Y H:i', (int)$order['created_at']);

    if (!empty($order['worker_id'])) {
        $lines[] = "👨‍💻 Исполнитель: [id{$order['worker_id']}|{$order['worker_name']}]";
    }
    if (!empty($order['finished_at'])) {
        $lines[] = "🏁 Закрыт: " . date('d.m.Y H:i', (int)$order['finished_at']);
    }

    return implode("\n", $lines);
}

function buildStaffOrderKeyboard(array $order): string {
    $oid    = (int)$order['id'];
    $uid    = (int)$order['user_id'];
    $status = (string)($order['status'] ?? 'new');

    $rows = [
        [
            ['type' => 'open_link', 'link' => "https://vk.com/id{$uid}", 'label' => '💬 Связаться с пользователем'],
        ],
    ];

    if ($status === 'new') {
        $rows[] = [
            ['label' => '🛠 Взять в работу', 'payload' => ['act' => 'staff_take', 'id' => $oid], 'color' => 'positive'],
            ['label' => '❌ Отклонить покупку', 'payload' => ['act' => 'staff_reject', 'id' => $oid], 'color' => 'negative'],
        ];
    } elseif ($status === 'in_progress') {
        $rows[] = [
            ['label' => '✅ Завершить работу', 'payload' => ['act' => 'staff_done', 'id' => $oid], 'color' => 'positive'],
            ['label' => '❌ Отклонить покупку', 'payload' => ['act' => 'staff_reject', 'id' => $oid], 'color' => 'negative'],
        ];
    }

    return makeInlineKeyboard($rows);
}

function showCatalogUi(int $peerId, ?int $cmid = null): void {
    $text = "✦ ── МАГАЗИН УСЛУГ LUMINA ── ✦\n\n"
          . "Выберите нужную категорию кнопкой ниже или нажмите «✍️ Описать свой заказ», если у вас индивидуальная задача:";

    if ($cmid !== null && $cmid > 0 && editMessage($peerId, $cmid, $text, getCatalogKeyboard())) {
        return;
    }
    sendNewMessage($peerId, $text, getCatalogKeyboard());
}

function finalizeAndSubmitOrder(int $userId, string $serviceKey, string $referral, ?int $userCmid = null, string $customDesc = ''): void {
    $services = SHOP_SERVICES;
    if (!isset($services[$serviceKey])) {
        clearUserSession($userId);
        showCatalogUi($userId, $userCmid);
        return;
    }

    $srv = $services[$serviceKey];
    $userName = getVkUserName($userId);
    $refClean = trim($referral) !== '' ? trim($referral) : 'Не указано';
    $descClean = trim($customDesc);

    $order = null;
    updateDb(function (array &$db) use ($userId, $userName, $serviceKey, $srv, $refClean, $descClean, &$order): void {
        $oid = (int)($db['next_order_id'] ?? 1);
        $db['next_order_id'] = $oid + 1;
        $order = [
            'id'                 => $oid,
            'user_id'            => $userId,
            'user_name'          => $userName,
            'service_key'        => $serviceKey,
            'service_title'      => $srv['title'],
            'service_emoji'      => $srv['emoji'],
            'custom_description' => $descClean,
            'referral'           => $refClean,
            'status'             => 'new',
            'created_at'         => time(),
            'worker_id'          => 0,
            'worker_name'        => '',
            'finished_at'        => 0,
            'staff_peer_id'      => 0,
            'staff_cmid'         => 0,
        ];
        $db['orders'][(string)$oid] = $order;
        unset($db['sessions'][(string)$userId]);
    });

    $staffPeerId = getTargetOrderChatPeerId();
    $staffText   = buildStaffOrderText($order);
    $staffKb     = buildStaffOrderKeyboard($order);

    if ($staffPeerId > 0) {
        $sent = sendNewMessage($staffPeerId, $staffText, $staffKb);
        if (!empty($sent['cmid'])) {
            $oidStr = (string)$order['id'];
            updateDb(function (array &$db) use ($oidStr, $staffPeerId, $sent): void {
                if (isset($db['orders'][$oidStr])) {
                    $db['orders'][$oidStr]['staff_peer_id'] = $staffPeerId;
                    $db['orders'][$oidStr]['staff_cmid']    = (int)$sent['cmid'];
                }
            });
        }
    } else {
        foreach (BOT_OWNER_IDS as $ownId) {
            sendNewMessage($ownId, $staffText . "\n\n⚠️ Беседа для заявок не привязана! Напишите /id или /setchat в нужной беседе.", $staffKb);
        }
    }

    $descLine = ($descClean !== '') ? "\n📝 Ваш заказ: {$descClean}" : "";
    $clientText = "✅ Заявка #{$order['id']} успешно отправлена!\n\n"
                . "📦 Услуга: {$srv['emoji']} {$srv['title']}{$descLine}\n"
                . "📢 Откуда узнали: {$refClean}\n\n"
                . "Мы уже передали вашу заявку команде LUMINA — скоро свяжемся с вами и уведомим здесь, как только возьмём её в работу!";

    $clientKb = makeInlineKeyboard([
        [
            ['label' => '🛒 Вернуться в магазин', 'payload' => ['act' => 'catalog'], 'color' => 'primary'],
        ],
    ]);

    if ($userCmid !== null && $userCmid > 0 && editMessage($userId, $userCmid, $clientText, $clientKb)) {
        return;
    }
    sendNewMessage($userId, $clientText, $clientKb);
}

// ==========================================================
// 3. ОБРАБОТКА CALLBACK-КНОПОК (message_event)
// ==========================================================
if ($data['type'] === 'message_event') {
    $obj        = $data['object'] ?? [];
    $peerId     = (int)($obj['peer_id'] ?? 0);
    $userId     = (int)($obj['user_id'] ?? 0);
    $eventId    = (string)($obj['event_id'] ?? '');
    $cmid       = (int)($obj['conversation_message_id'] ?? 0);
    $rawPayload = $obj['payload'] ?? [];
    $payload    = is_array($rawPayload) ? $rawPayload : (json_decode((string)$rawPayload, true) ?: []);
    $act        = (string)($payload['act'] ?? '');

    if ($peerId <= 0 || $userId <= 0) {
        exit('ok');
    }

    if ($act === 'catalog') {
        answerCallbackEvent($eventId, $userId, $peerId);
        clearUserSession($userId);
        showCatalogUi($peerId, $cmid);
        exit('ok');
    }

    if ($act === 'custom_order') {
        answerCallbackEvent($eventId, $userId, $peerId);
        setUserSession($userId, [
            'step'        => 'wait_custom_desc',
            'service_key' => 'custom',
            'custom_desc' => '',
            'ui_cmid'     => $cmid,
        ]);
        $text = "✍️ Описать свой заказ\n"
              . "━━━━━━━━━━━━━━━━━━\n"
              . "Напишите одним сообщением, что именно вам нужно сделать (например: форум под ключ с таким-то стилем, доработка плагина, сайт и т.д.):";
        if (!editMessage($peerId, $cmid, $text, getCustomDescriptionKeyboard())) {
            $sent = sendNewMessage($peerId, $text, getCustomDescriptionKeyboard());
            if (!empty($sent['cmid'])) {
                setUserSession($userId, [
                    'step'        => 'wait_custom_desc',
                    'service_key' => 'custom',
                    'custom_desc' => '',
                    'ui_cmid'     => (int)$sent['cmid'],
                ]);
            }
        }
        exit('ok');
    }

    if ($act === 'service') {
        answerCallbackEvent($eventId, $userId, $peerId);
        $key = (string)($payload['key'] ?? '');
        $services = SHOP_SERVICES;
        if (!isset($services[$key])) {
            showCatalogUi($peerId, $cmid);
            exit('ok');
        }
        $srv = $services[$key];
        $cta = ($key === 'media') ? 'Нажмите «🎬 Подать заявку в медиа», чтобы оставить заявку:' : 'Нажмите «✅ Оформить заказ», чтобы оставить заявку:';
        $text = "✦ ── {$srv['emoji']} {$srv['title']} ── ✦\n\n"
              . "{$srv['description']}\n\n"
              . $cta;
        if (!editMessage($peerId, $cmid, $text, getServiceKeyboard($key))) {
            sendNewMessage($peerId, $text, getServiceKeyboard($key));
        }
        exit('ok');
    }

    if ($act === 'order_start') {
        answerCallbackEvent($eventId, $userId, $peerId);
        $key = (string)($payload['key'] ?? '');
        $services = SHOP_SERVICES;
        if (!isset($services[$key])) {
            showCatalogUi($peerId, $cmid);
            exit('ok');
        }
        $srv = $services[$key];
        setUserSession($userId, [
            'step'        => 'wait_referral',
            'service_key' => $key,
            'custom_desc' => '',
            'ui_cmid'     => $cmid,
        ]);
        $askLine = ($key === 'media')
            ? "Укажите ссылку на ваш канал / профиль (YouTube, TikTok, ВК) и откуда узнали о нас:"
            : "Напишите ответным сообщением, откуда вы узнали о нашем магазине или кто вас привёл?\n(Или нажмите кнопку «⏭ Пропустить» ниже)";
        $text = "📝 Оформление заказа: {$srv['emoji']} {$srv['title']}\n\n" . $askLine;
        if (!editMessage($peerId, $cmid, $text, getReferralKeyboard($key))) {
            $sent = sendNewMessage($peerId, $text, getReferralKeyboard($key));
            if (!empty($sent['cmid'])) {
                setUserSession($userId, [
                    'step'        => 'wait_referral',
                    'service_key' => $key,
                    'custom_desc' => '',
                    'ui_cmid'     => (int)$sent['cmid'],
                ]);
            }
        }
        exit('ok');
    }

    if ($act === 'skip_ref') {
        answerCallbackEvent($eventId, $userId, $peerId, 'Заявка отправлена!');
        $sess = getUserSession($userId);
        $key = (string)($payload['key'] ?? ($sess['service_key'] ?? ''));
        $customDesc = (string)($sess['custom_desc'] ?? '');
        finalizeAndSubmitOrder($userId, $key, 'Не указано', $cmid, $customDesc);
        exit('ok');
    }

    // Действия персонала в беседе заявок
    if (in_array($act, ['staff_take', 'staff_done', 'staff_reject'], true)) {
        $oid = (int)($payload['id'] ?? 0);
        $targetChat = getTargetOrderChatPeerId();

        if (!isOwner($userId) && ($targetChat <= 0 || $peerId !== $targetChat)) {
            answerCallbackEvent($eventId, $userId, $peerId, 'Недостаточно прав');
            exit('ok');
        }

        $db = loadDb();
        $order = $db['orders'][(string)$oid] ?? null;
        if (!is_array($order)) {
            answerCallbackEvent($eventId, $userId, $peerId, 'Заявка не найдена');
            exit('ok');
        }

        $curStatus = (string)($order['status'] ?? 'new');
        $workerName = getVkUserName($userId);

        if ($act === 'staff_take') {
            if ($curStatus !== 'new') {
                answerCallbackEvent($eventId, $userId, $peerId, 'Заявка уже обработана');
                exit('ok');
            }
            $updated = null;
            updateDb(function (array &$st) use ($oid, $userId, $workerName, &$updated): void {
                $k = (string)$oid;
                if (!isset($st['orders'][$k])) return;
                $st['orders'][$k]['status']      = 'in_progress';
                $st['orders'][$k]['worker_id']   = $userId;
                $st['orders'][$k]['worker_name'] = $workerName;
                $updated = $st['orders'][$k];
            });
            answerCallbackEvent($eventId, $userId, $peerId, "Заказ #{$oid} взят в работу!");

            if (is_array($updated)) {
                editMessage($peerId, $cmid, buildStaffOrderText($updated), buildStaffOrderKeyboard($updated));
                sendNewMessage(
                    (int)$updated['user_id'],
                    "🛠 Ваш заказ #{$oid} ({$updated['service_emoji']} {$updated['service_title']}) принят в работу!\n\n"
                    . "Исполнитель скоро свяжется с вами для уточнения деталей. Как только работа будет завершена, я сразу пришлю уведомление."
                );
            }
            exit('ok');
        }

        if ($act === 'staff_done') {
            if ($curStatus !== 'in_progress') {
                answerCallbackEvent($eventId, $userId, $peerId, 'Заказ не находится в работе');
                exit('ok');
            }
            $updated = null;
            updateDb(function (array &$st) use ($oid, $userId, $workerName, &$updated): void {
                $k = (string)$oid;
                if (!isset($st['orders'][$k])) return;
                $st['orders'][$k]['status']      = 'done';
                $st['orders'][$k]['finished_at'] = time();
                if (empty($st['orders'][$k]['worker_id'])) {
                    $st['orders'][$k]['worker_id']   = $userId;
                    $st['orders'][$k]['worker_name'] = $workerName;
                }
                $updated = $st['orders'][$k];
            });
            answerCallbackEvent($eventId, $userId, $peerId, "Заказ #{$oid} завершён!");

            if (is_array($updated)) {
                editMessage($peerId, $cmid, buildStaffOrderText($updated), buildStaffOrderKeyboard($updated));

                $reviewKb = makeInlineKeyboard([
                    [
                        ['type' => 'open_link', 'link' => REVIEWS_URL, 'label' => '⭐ Оставить отзыв'],
                    ],
                    [
                        ['label' => '🛒 Сделать новый заказ', 'payload' => ['act' => 'catalog'], 'color' => 'primary'],
                    ],
                ]);
                sendNewMessage(
                    (int)$updated['user_id'],
                    "🎉 Ваш заказ #{$oid} ({$updated['service_emoji']} {$updated['service_title']}) полностью готов!\n\n"
                    . "Спасибо, что выбрали LUMINA! Будем очень благодарны, если вы оставите короткий отзыв о нашей работе по кнопке ниже 👇",
                    $reviewKb
                );
            }
            exit('ok');
        }

        if ($act === 'staff_reject') {
            if (in_array($curStatus, ['done', 'rejected'], true)) {
                answerCallbackEvent($eventId, $userId, $peerId, 'Заявка уже закрыта');
                exit('ok');
            }
            $updated = null;
            updateDb(function (array &$st) use ($oid, $userId, $workerName, &$updated): void {
                $k = (string)$oid;
                if (!isset($st['orders'][$k])) return;
                $st['orders'][$k]['status']      = 'rejected';
                $st['orders'][$k]['worker_id']   = $userId;
                $st['orders'][$k]['worker_name'] = $workerName;
                $st['orders'][$k]['finished_at'] = time();
                $updated = $st['orders'][$k];
            });
            answerCallbackEvent($eventId, $userId, $peerId, "Заказ #{$oid} отклонён");

            if (is_array($updated)) {
                editMessage($peerId, $cmid, buildStaffOrderText($updated), buildStaffOrderKeyboard($updated));
                $retryKb = makeInlineKeyboard([
                    [
                        ['label' => '🛒 Вернуться в магазин', 'payload' => ['act' => 'catalog'], 'color' => 'primary'],
                    ],
                ]);
                sendNewMessage(
                    (int)$updated['user_id'],
                    "❌ К сожалению, ваша заявка #{$oid} ({$updated['service_emoji']} {$updated['service_title']}) была отклонена.\n\n"
                    . "Если произошла ошибка или хотите уточнить детали — просто напишите в это сообщение, администратор ответит вам.",
                    $retryKb
                );
            }
            exit('ok');
        }
    }

    answerCallbackEvent($eventId, $userId, $peerId);
    exit('ok');
}

// ==========================================================
// 4. ОБРАБОТКА ВХОДЯЩИХ СООБЩЕНИЙ (message_new)
// ==========================================================
if ($data['type'] !== 'message_new') {
    exit('ok');
}

$msg    = $data['object']['message'] ?? [];
$peerId = (int)($msg['peer_id'] ?? 0);
$fromId = (int)($msg['from_id'] ?? 0);
$cmid   = (int)($msg['conversation_message_id'] ?? 0);
$text   = trim((string)($msg['text'] ?? ''));

if ($peerId <= 0) {
    exit('ok');
}

// 4.1. Системные события беседы (приглашение / исключение самого бота)
if (!empty($msg['action']['type'])) {
    $actType = (string)$msg['action']['type'];
    $actMemberId = (int)($msg['action']['member_id'] ?? 0);

    if ($actType === 'chat_invite_user' && $actMemberId < 0 && $peerId > 2000000000) {
        registerChatIfNew($peerId, false);
        sendNewMessage($peerId, "✅ Бот LUMINA подключён к беседе!\nРассылка (услуги и набор медиа по очереди каждые 30 мин) и триггеры активны.", getPromoKeyboard());
        exit('ok');
    }
    if ($actType === 'chat_kick_user' && $actMemberId < 0 && $peerId > 2000000000) {
        removeChatFromState($peerId);
        exit('ok');
    }
    exit('ok');
}

if ($fromId <= 0) {
    exit('ok');
}

if ($peerId > 2000000000) {
    registerChatIfNew($peerId, true);
}

$cleanText = (string)preg_replace('/^(?:\[club\d+\|[^\]]+\]|@club\d+)\s*,?\s*/iu', '', $text);

// 4.2. Команда /id
if (preg_match('/^[!\/\.]id$/iu', $cleanText)) {
    $chatType = ($peerId > 2000000000) ? 'Беседа' : 'Личные сообщения';
    $shortId  = ($peerId > 2000000000) ? ($peerId - 2000000000) : $peerId;
    $current  = getTargetOrderChatPeerId();
    $bindNote = ($current === $peerId)
        ? "✅ Этот чат уже привязан для получения заявок."
        : "💡 Чтобы бот слал заявки сюда:\n• Укажите в BotHost переменную ORDER_CHAT_PEER_ID={$peerId}\n• ИЛИ просто напишите здесь команду /setchat";

    sendNewMessage(
        $peerId,
        "🆔 Информация о чате\n"
        . "━━━━━━━━━━━━━━━━━━\n"
        . "📌 Тип: {$chatType}\n"
        . "🔢 ID чата (peer_id): {$peerId}\n"
        . "🏷 Короткий ID: {$shortId}\n\n"
        . $bindNote
    );
    exit('ok');
}

// 4.3. Команды управления (для владельцев бота)
if (isOwner($fromId) && $cleanText !== '' && preg_match('/^[!\/\.](setchat|статус|status|рассылка|broadcast|интервал|interval|чат|chat|чаты|chats|триггеры|triggers|триггер|trigger|кд|cd|текст|text|превью|preview|тихийчас|quiet|антиспам|antispam|заказы|orders|рефералы|refs|помощь|help)(?:\s+(.*))?$/isu', $cleanText, $m)) {
    $cmd  = mb_strtolower($m[1]);
    $args = trim((string)($m[2] ?? ''));

    switch ($cmd) {
        case 'setchat':
            updateDb(function (array &$db) use ($peerId): void {
                $db['order_chat_peer_id'] = $peerId;
                if ($peerId > 2000000000) {
                    $db['chats'][(string)$peerId] = [
                        'enabled'      => false,
                        'added_at'     => (int)($db['chats'][(string)$peerId]['added_at'] ?? time()),
                        'last_user_at' => time(),
                    ];
                }
            });
            sendNewMessage($peerId, "✅ Готово! Этот чат (peer_id: {$peerId}) установлен для приёма заявок из магазина.\n(Рекламная рассылка в этой рабочей беседе автоматически выключена).");
            exit('ok');

        case 'помощь':
        case 'help':
            sendNewMessage(
                $peerId,
                "⚙️ Команды управления ботом LUMINA:\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "📢 Рассылка (очередь каждые 30 мин: Услуги ↔ Набор медиа):\n"
                . "• !рассылка all [текст] — отправить во ВСЕ чаты (свой текст или текущий пост)\n"
                . "• !рассылка сейчас / услуги / медиа — внеочередной запуск\n"
                . "• !рассылка вкл / выкл | !интервал [мин]\n"
                . "• !текст [новый / сброс] — изменить пост №1 (услуги)\n"
                . "• !текст медиа [новый / сброс] — изменить пост №2 (набор медиа)\n"
                . "• !превью | !превью медиа — посмотреть оба поста\n"
                . "• !тихийчас 23-08 (или выкл) | !антиспам вкл/выкл\n"
                . "• !чат вкл/выкл | !чаты | !триггеры | !триггер +/- | !кд [сек]\n\n"
                . "🛒 Заявки и аналитика:\n"
                . "• /id — ID беседы | /setchat — привязать беседу заявок\n"
                . "• !заказы — последние заявки | !рефералы — статистика источников\n"
                . "• !статус — общая сводка бота"
            );
            exit('ok');

        case 'статус':
        case 'status':
            $s = loadDb();
            $totalChats = count($s['chats']);
            $activeChats = count(array_filter($s['chats'], fn($c) => !empty($c['enabled'])));
            $intMin = (int)round(((int)$s['broadcast_interval_sec']) / 60);
            $lastTs = (int)($s['last_broadcast_at'] ?? 0);
            $nextIn = $lastTs > 0 ? max(0, ($lastTs + (int)$s['broadcast_interval_sec']) - time()) : 0;
            $nextMin = (int)ceil($nextIn / 60);
            $onOff = !empty($s['broadcast_enabled']) ? '🟢 ВКЛЮЧЕНА' : '🔴 ВЫКЛЮЧЕНА';
            $nextIdx = ((int)($s['broadcast_index'] ?? 0)) % 2;
            $nextPostName = ($nextIdx === 0) ? 'Пост №1 (Услуги LUMINA)' : 'Пост №2 (Набор медиа)';
            $quiet = trim((string)($s['quiet_hours'] ?? ''));
            $quietStr = $quiet !== '' ? $quiet . ' МСК' : 'выкл (24/7)';
            $antiSpamStr = !empty($s['skip_inactive_chats']) ? 'вкл' : 'выкл';

            $orders = array_values($s['orders'] ?? []);
            $newCnt = count(array_filter($orders, fn($o) => ($o['status'] ?? '') === 'new'));
            $wrkCnt = count(array_filter($orders, fn($o) => ($o['status'] ?? '') === 'in_progress'));
            $donCnt = count(array_filter($orders, fn($o) => ($o['status'] ?? '') === 'done'));
            $staffChat = getTargetOrderChatPeerId($s);
            $staffStr = $staffChat > 0 ? (string)$staffChat : 'не задан (/setchat)';

            sendNewMessage(
                $peerId,
                "📊 Статус бота LUMINA:\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "📢 Авто-рассылка: {$onOff}\n"
                . "🔄 Следующий в очереди: {$nextPostName}\n"
                . "⏱ Интервал: {$intMin} мин. (через ~{$nextMin} мин.)\n"
                . "🌙 Тихие часы: {$quietStr} | 🛡 Антиспам пустых: {$antiSpamStr}\n"
                . "💬 Активных бесед: {$activeChats} из {$totalChats}\n"
                . "⚡ Триггеров: " . count($s['triggers']) . " (КД: {$s['trigger_cooldown_sec']} сек.)\n"
                . "📈 Рассылок: " . (int)($s['stats']['broadcasts_sent'] ?? 0) . " | Триггеров: " . (int)($s['stats']['triggers_fired'] ?? 0) . "\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "🛒 Заявки: 🆕 {$newCnt} | 🛠 {$wrkCnt} | ✅ {$donCnt}\n"
                . "📥 Чат заявок: {$staffStr}"
            );
            exit('ok');

        case 'рассылка':
        case 'broadcast':
            // Поддержка "!рассылка all" и "!рассылка all <произвольный текст>"
            if (preg_match('/^(all|все)(?:\s+(.*))?$/isu', $args, $am)) {
                $customMsg = trim((string)($am[2] ?? ''));
                $res = runBroadcast(true, 'all', $customMsg);
                sendNewMessage(
                    $peerId,
                    "📣 Массовая рассылка по ВСЕМ чатам выполнена!\n"
                    . "📝 Контент: {$res['post_label']}\n"
                    . "📤 Отправлено: {$res['sent']} | Ошибок: {$res['failed']}"
                );
                exit('ok');
            }

            $sub = mb_strtolower($args);
            if (in_array($sub, ['сейчас', 'now', 'старт', 'go'], true)) {
                $res = runBroadcast(true, 'auto');
                sendNewMessage($peerId, "✅ Рассылка выполнена ({$res['post_label']})!\n📤 Отправлено: {$res['sent']} | Ошибок: {$res['failed']}");
                exit('ok');
            }
            if (in_array($sub, ['услуги', 'services', '1'], true)) {
                $res = runBroadcast(true, 'services');
                sendNewMessage($peerId, "✅ Отправлен {$res['post_label']}!\n📤 Отправлено: {$res['sent']} | Ошибок: {$res['failed']}");
                exit('ok');
            }
            if (in_array($sub, ['медиа', 'media', '2'], true)) {
                $res = runBroadcast(true, 'media');
                sendNewMessage($peerId, "✅ Отправлен {$res['post_label']}!\n📤 Отправлено: {$res['sent']} | Ошибок: {$res['failed']}");
                exit('ok');
            }
            if (in_array($sub, ['вкл', 'on', '1_on'], true)) {
                updateDb(function (array &$s): void { $s['broadcast_enabled'] = true; });
                sendNewMessage($peerId, "🟢 Авто-рассылка ВКЛЮЧЕНА.");
                exit('ok');
            }
            if (in_array($sub, ['выкл', 'off', '0'], true)) {
                updateDb(function (array &$s): void { $s['broadcast_enabled'] = false; });
                sendNewMessage($peerId, "🔴 Авто-рассылка ВЫКЛЮЧЕНА.");
                exit('ok');
            }
            sendNewMessage(
                $peerId,
                "⚠️ Использование:\n"
                . "• !рассылка all [текст] — отправить во все чаты\n"
                . "• !рассылка сейчас / услуги / медиа\n"
                . "• !рассылка вкл / выкл"
            );
            exit('ok');

        case 'интервал':
        case 'interval':
            $mins = (int)$args;
            if ($mins < 5 || $mins > 1440) {
                sendNewMessage($peerId, "⚠️ Укажите интервал в минутах от 5 до 1440. Пример: !интервал 30");
                exit('ok');
            }
            updateDb(function (array &$s) use ($mins): void {
                $s['broadcast_interval_sec'] = $mins * 60;
            });
            sendNewMessage($peerId, "⏱ Интервал авто-рассылки изменён на {$mins} мин.");
            exit('ok');

        case 'тихийчас':
        case 'quiet':
            $sub = mb_strtolower($args);
            if (in_array($sub, ['выкл', 'off', '0', 'сброс'], true)) {
                updateDb(function (array &$s): void { $s['quiet_hours'] = ''; });
                sendNewMessage($peerId, "☀️ Тихие часы выключены — рассылка работает 24/7.");
                exit('ok');
            }
            if (!preg_match('/^(\d{1,2})\s*-\s*(\d{1,2})$/', $args, $qm) || (int)$qm[1] > 23 || (int)$qm[2] > 23) {
                sendNewMessage($peerId, "⚠️ Формат: !тихийчас 23-08 (или !тихийчас выкл)");
                exit('ok');
            }
            $cleanRange = ((int)$qm[1]) . '-' . ((int)$qm[2]);
            updateDb(function (array &$s) use ($cleanRange): void { $s['quiet_hours'] = $cleanRange; });
            sendNewMessage($peerId, "🌙 Тихие часы установлены: {$cleanRange} по МСК.");
            exit('ok');

        case 'антиспам':
        case 'antispam':
            $sub = mb_strtolower($args);
            if (in_array($sub, ['вкл', 'on', '1'], true)) {
                updateDb(function (array &$s): void { $s['skip_inactive_chats'] = true; });
                sendNewMessage($peerId, "🛡 Антиспам неактивных чатов ВКЛЮЧЁН (бот не шлёт авто-рассылку повторно в чат, где с прошлого поста не было новых сообщений).");
                exit('ok');
            }
            if (in_array($sub, ['выкл', 'off', '0'], true)) {
                updateDb(function (array &$s): void { $s['skip_inactive_chats'] = false; });
                sendNewMessage($peerId, "📢 Антиспам неактивных чатов ВЫКЛЮЧЕН (рассылка идёт во все активные беседы строго по таймеру).");
                exit('ok');
            }
            sendNewMessage($peerId, "⚠️ Использование: !антиспам вкл / выкл");
            exit('ok');

        case 'чат':
        case 'chat':
            if ($peerId <= 2000000000) {
                sendNewMessage($peerId, "ℹ️ Команда работает внутри беседы.");
                exit('ok');
            }
            $sub = mb_strtolower($args);
            if (in_array($sub, ['вкл', 'on', '1'], true)) {
                updateDb(function (array &$s) use ($peerId): void {
                    $s['chats'][(string)$peerId] = ['enabled' => true, 'added_at' => time(), 'last_user_at' => time()];
                });
                sendNewMessage($peerId, "🟢 Рассылка в этой беседе ВКЛЮЧЕНА.");
            } elseif (in_array($sub, ['выкл', 'off', '0'], true)) {
                updateDb(function (array &$s) use ($peerId): void {
                    $s['chats'][(string)$peerId] = ['enabled' => false, 'added_at' => time(), 'last_user_at' => time()];
                });
                sendNewMessage($peerId, "🔴 Рассылка в этой беседе ВЫКЛЮЧЕНА.");
            } else {
                sendNewMessage($peerId, "⚠️ Использование: !чат вкл / выкл");
            }
            exit('ok');

        case 'чаты':
        case 'chats':
            $s = loadDb();
            if (empty($s['chats'])) {
                sendNewMessage($peerId, "💬 Бот ещё не добавлен ни в одну беседу.");
                exit('ok');
            }
            $staffChat = getTargetOrderChatPeerId($s);
            $lines = ["💬 Беседы бота (" . count($s['chats']) . "):"];
            foreach ($s['chats'] as $pidStr => $c) {
                $pidNum = (int)$pidStr;
                $st = !empty($c['enabled']) ? '🟢' : '🔴';
                $title = getChatTitle($pidNum);
                $tag = ($pidNum === $staffChat) ? ' [чат заявок]' : '';
                $lines[] = "{$st} {$title} ({$pidStr}){$tag}";
            }
            sendNewMessage($peerId, implode("\n", $lines));
            exit('ok');

        case 'триггеры':
        case 'triggers':
            $s = loadDb();
            $list = implode(', ', array_map(fn($t) => "«{$t}»", $s['triggers']));
            sendNewMessage($peerId, "⚡ Активные триггеры (" . count($s['triggers']) . "):\n{$list}\n\nДобавить: !триггер +фраза\nУдалить: !триггер -фраза");
            exit('ok');

        case 'триггер':
        case 'trigger':
            if (preg_match('/^\+\s*(.+)$/u', $args, $tm)) {
                $phrase = mb_strtolower(trim($tm[1]));
                if ($phrase !== '') {
                    updateDb(function (array &$s) use ($phrase): void {
                        if (!in_array($phrase, $s['triggers'], true)) {
                            $s['triggers'][] = $phrase;
                        }
                    });
                    sendNewMessage($peerId, "✅ Триггер «{$phrase}» добавлен.");
                    exit('ok');
                }
            } elseif (preg_match('/^-\s*(.+)$/u', $args, $tm)) {
                $phrase = mb_strtolower(trim($tm[1]));
                updateDb(function (array &$s) use ($phrase): void {
                    $s['triggers'] = array_values(array_filter(
                        $s['triggers'],
                        fn($t) => mb_strtolower((string)$t) !== $phrase
                    ));
                });
                sendNewMessage($peerId, "🗑 Триггер «{$phrase}» удалён.");
                exit('ok');
            }
            sendNewMessage($peerId, "⚠️ Формат:\n• !триггер +фраза\n• !триггер -фраза");
            exit('ok');

        case 'кд':
        case 'cd':
            $sec = (int)$args;
            if ($sec < 5 || $sec > 3600) {
                sendNewMessage($peerId, "⚠️ Укажите задержку в секундах от 5 до 3600. Пример: !кд 120");
                exit('ok');
            }
            updateDb(function (array &$s) use ($sec): void {
                $s['trigger_cooldown_sec'] = $sec;
            });
            sendNewMessage($peerId, "⏱ Задержка между ответами на триггеры установлена: {$sec} сек.");
            exit('ok');

        case 'текст':
        case 'text':
            if ($args === '') {
                sendNewMessage($peerId, "⚠️ Использование:\n• !текст [новый текст услуг / сброс]\n• !текст медиа [новый текст набора медиа / сброс]");
                exit('ok');
            }
            if (preg_match('/^(медиа|media|2)(?:\s+(.*))?$/isu', $args, $mm)) {
                $body = trim((string)($mm[2] ?? ''));
                if ($body === '') {
                    sendNewMessage($peerId, "⚠️ Укажите новый текст для набора медиа или напишите: !текст медиа сброс");
                    exit('ok');
                }
                $newMedia = (mb_strtolower($body) === 'сброс') ? DEFAULT_MEDIA_TEXT : $body;
                updateDb(function (array &$s) use ($newMedia): void {
                    $s['media_text'] = $newMedia;
                });
                sendNewMessage($peerId, "✅ Пост №2 (Набор медиа) обновлён!");
                exit('ok');
            }
            $newText = (mb_strtolower($args) === 'сброс') ? DEFAULT_PROMO_TEXT : $args;
            updateDb(function (array &$s) use ($newText): void {
                $s['promo_text'] = $newText;
            });
            sendNewMessage($peerId, "✅ Пост №1 (Услуги LUMINA) обновлён!");
            exit('ok');

        case 'превью':
        case 'preview':
            $s = loadDb();
            if (in_array(mb_strtolower($args), ['медиа', 'media', '2'], true)) {
                sendNewMessage($peerId, (string)($s['media_text'] ?? DEFAULT_MEDIA_TEXT), getMediaPromoKeyboard());
            } else {
                sendNewMessage($peerId, (string)($s['promo_text'] ?? DEFAULT_PROMO_TEXT), getPromoKeyboard());
            }
            exit('ok');

        case 'заказы':
        case 'orders':
            $s = loadDb();
            $orders = array_values($s['orders'] ?? []);
            if (empty($orders)) {
                sendNewMessage($peerId, "📦 Заявок пока нет.");
                exit('ok');
            }
            usort($orders, fn($a, $b) => (int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0));
            $last = array_slice($orders, 0, 10);
            $icons = ['new' => '🆕', 'in_progress' => '🛠', 'done' => '✅', 'rejected' => '❌'];
            $lines = ["📦 Последние заявки (" . count($orders) . " всего):"];
            foreach ($last as $o) {
                $ic = $icons[$o['status'] ?? 'new'] ?? '🆕';
                $lines[] = "{$ic} #{$o['id']} {$o['service_emoji']} {$o['service_title']} — [id{$o['user_id']}|{$o['user_name']}]";
            }
            sendNewMessage($peerId, implode("\n", $lines));
            exit('ok');

        case 'рефералы':
        case 'refs':
            $s = loadDb();
            $orders = array_values($s['orders'] ?? []);
            if (empty($orders)) {
                sendNewMessage($peerId, "📊 Статистика рефералов пока пуста.");
                exit('ok');
            }
            $counts = [];
            foreach ($orders as $o) {
                $ref = trim((string)($o['referral'] ?? 'Не указано'));
                if ($ref === '') $ref = 'Не указано';
                $counts[$ref] = ($counts[$ref] ?? 0) + 1;
            }
            arsort($counts);
            $top = array_slice($counts, 0, 15, true);
            $lines = ["📊 Откуда приходят клиенты (топ источников):"];
            foreach ($top as $src => $cnt) {
                $lines[] = "• {$src} — {$cnt} заяв.";
            }
            sendNewMessage($peerId, implode("\n", $lines));
            exit('ok');
    }
}

// 4.4. Если сообщение пришло из БЕСЕДЫ — проверяем триггеры (кроме чата заявок)
if ($peerId > 2000000000) {
    $state = loadDb();
    if ($text !== '' && getTargetOrderChatPeerId($state) !== $peerId) {
        $matched = matchTriggerPhrase($text, (array)($state['triggers'] ?? DEFAULT_TRIGGERS));
        if ($matched !== null) {
            $cdSec = (int)($state['trigger_cooldown_sec'] ?? DEFAULT_TRIGGER_COOLDOWN_SEC);
            if (!isTriggerOnCooldown($peerId, $cdSec)) {
                markTriggerCooldown($peerId);
                $promo = (string)($state['promo_text'] ?? DEFAULT_PROMO_TEXT);
                replyToMessage($peerId, $cmid, $promo, getPromoKeyboard());
                updateDb(function (array &$s): void {
                    $s['stats']['triggers_fired'] = (int)($s['stats']['triggers_fired'] ?? 0) + 1;
                });
                file_put_contents('php://stderr', "[TRIGGER] peer={$peerId} from={$fromId} matched=\"{$matched}\"" . PHP_EOL);
            }
        }
    }
    exit('ok');
}

// 4.5. ЛС СООБЩЕСТВА: Магазин, «Описать свой заказ» и оформление заявки
$payloadCmd = '';
if (!empty($msg['payload'])) {
    $pl = json_decode((string)$msg['payload'], true);
    if (is_array($pl)) {
        $payloadCmd = (string)($pl['cmd'] ?? $pl['command'] ?? '');
    }
}

if (
    $payloadCmd === 'shop'
    || $payloadCmd === 'start'
    || preg_match('/^(?:🛒\s*)?(магазин|shop|каталог|услуги|начать|start|меню|привет)$/iu', $cleanText)
) {
    clearUserSession($fromId);

    if ($payloadCmd === 'start' || preg_match('/^(начать|start|привет)$/iu', $cleanText)) {
        sendNewMessage(
            $peerId,
            "👋 Добро пожаловать в LUMINA! Нажмите кнопку «🛒 Магазин» ниже или выберите нужную услугу прямо сейчас:",
            getBottomMenuKeyboard()
        );
    }

    showCatalogUi($peerId);
    exit('ok');
}

// Обработка текстовых шагов сессии в ЛС
$sess = getUserSession($fromId);
if (is_array($sess) && $cleanText !== '') {
    $step = (string)($sess['step'] ?? '');
    $uiCmid = (int)($sess['ui_cmid'] ?? 0);

    // Шаг 1 для «Описать свой заказ»: клиент написал текст заказа -> переходим к вопросу «откуда узнал»
    if ($step === 'wait_custom_desc') {
        setUserSession($fromId, [
            'step'        => 'wait_referral',
            'service_key' => 'custom',
            'custom_desc' => $cleanText,
            'ui_cmid'     => $uiCmid,
        ]);
        $nextText = "✅ Описание заказа принято!\n\n"
                  . "Теперь напишите, откуда вы узнали о нашем магазине или кто вас привёл?\n"
                  . "(Или нажмите кнопку «⏭ Пропустить» ниже)";
        if ($uiCmid > 0 && editMessage($peerId, $uiCmid, $nextText, getReferralKeyboard('custom'))) {
            exit('ok');
        }
        $sent = sendNewMessage($peerId, $nextText, getReferralKeyboard('custom'));
        if (!empty($sent['cmid'])) {
            setUserSession($fromId, [
                'step'        => 'wait_referral',
                'service_key' => 'custom',
                'custom_desc' => $cleanText,
                'ui_cmid'     => (int)$sent['cmid'],
            ]);
        }
        exit('ok');
    }

    // Шаг 2 (финальный): клиент указал источник / реферала -> создаём заявку
    if ($step === 'wait_referral') {
        $serviceKey = (string)($sess['service_key'] ?? '');
        $customDesc = (string)($sess['custom_desc'] ?? '');
        finalizeAndSubmitOrder($fromId, $serviceKey, $cleanText, $uiCmid > 0 ? $uiCmid : null, $customDesc);
        exit('ok');
    }
}

// Подсказка кнопки «Магазин» на произвольное сообщение в ЛС
sendNewMessage(
    $peerId,
    "Чтобы выбрать услугу, описать свой заказ или подать заявку в медиа, нажмите кнопку «🛒 Магазин» 👇",
    getBottomMenuKeyboard()
);

exit('ok');
