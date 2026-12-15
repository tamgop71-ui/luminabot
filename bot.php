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
    exit('LUMINA Orders Bot is running.');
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
// КЛАВИАТУРЫ И КАРТОЧКИ ИНТЕРФЕЙСА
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
    ]);
}

function getServiceKeyboard(string $serviceKey): string {
    return makeInlineKeyboard([
        [
            ['label' => '✅ Оформить заказ', 'payload' => ['act' => 'order_start', 'key' => $serviceKey], 'color' => 'positive'],
        ],
        [
            ['label' => '⬅️ Назад к услугам', 'payload' => ['act' => 'catalog'], 'color' => 'secondary'],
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
        "📢 Откуда узнал / кто привёл: {$order['referral']}",
        "🕒 Создан: " . date('d.m.Y H:i', (int)$order['created_at']),
    ];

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
    $text = "✦ ── МАГАЗИН УСЛУГ ── ✦\n\n"
          . "Выберите нужную категорию кнопкой ниже, чтобы посмотреть описание и оформить заказ:";

    if ($cmid !== null && $cmid > 0 && editMessage($peerId, $cmid, $text, getCatalogKeyboard())) {
        return;
    }
    sendNewMessage($peerId, $text, getCatalogKeyboard());
}

/**
 * Создание заказа и отправка карточки заявки в беседу персонала
 */
function finalizeAndSubmitOrder(int $userId, string $serviceKey, string $referral, ?int $userCmid = null): void {
    $services = SHOP_SERVICES;
    if (!isset($services[$serviceKey])) {
        clearUserSession($userId);
        showCatalogUi($userId, $userCmid);
        return;
    }

    $srv = $services[$serviceKey];
    $userName = getVkUserName($userId);
    $refClean = trim($referral) !== '' ? trim($referral) : 'Не указано';

    $order = null;
    updateDb(function (array &$db) use ($userId, $userName, $serviceKey, $srv, $refClean, &$order): void {
        $oid = (int)($db['next_order_id'] ?? 1);
        $db['next_order_id'] = $oid + 1;
        $order = [
            'id'            => $oid,
            'user_id'       => $userId,
            'user_name'     => $userName,
            'service_key'   => $serviceKey,
            'service_title' => $srv['title'],
            'service_emoji' => $srv['emoji'],
            'referral'      => $refClean,
            'status'        => 'new',
            'created_at'    => time(),
            'worker_id'     => 0,
            'worker_name'   => '',
            'finished_at'   => 0,
            'staff_peer_id' => 0,
            'staff_cmid'    => 0,
        ];
        $db['orders'][(string)$oid] = $order;
        unset($db['sessions'][(string)$userId]);
    });

    // Отправляем заявку в беседу (если настроена) или владельцам в ЛС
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
        // Если ORDER_CHAT_PEER_ID ещё не указан — дублируем владельцам в ЛС с подсказкой
        foreach (BOT_OWNER_IDS as $ownId) {
            sendNewMessage($ownId, $staffText . "\n\n⚠️ Беседа для заявок не привязана! Напишите /id или /setchat в нужной беседе.", $staffKb);
        }
    }

    // Отвечаем покупателю
    $clientText = "✅ Заявка #{$order['id']} успешно отправлена!\n\n"
                . "📦 Услуга: {$srv['emoji']} {$srv['title']}\n"
                . "📢 Откуда узнали: {$refClean}\n\n"
                . "Мы уже передали ваш заказ команде — скоро свяжемся с вами и уведомим здесь, как только возьмём его в работу!";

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

    // --- Действия покупателя в ЛС ---
    if ($act === 'catalog') {
        answerCallbackEvent($eventId, $userId, $peerId);
        clearUserSession($userId);
        showCatalogUi($peerId, $cmid);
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
        $text = "✦ ── {$srv['emoji']} {$srv['title']} ── ✦\n\n"
              . "{$srv['description']}\n\n"
              . "Нажмите «✅ Оформить заказ», чтобы оставить заявку:";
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
            'ui_cmid'     => $cmid,
        ]);
        $text = "📝 Оформление заказа: {$srv['emoji']} {$srv['title']}\n\n"
              . "Напишите ответным сообщением, откуда вы узнали о нашем магазине или кто вас привёл?\n"
              . "(Или нажмите кнопку «⏭ Пропустить» ниже)";
        if (!editMessage($peerId, $cmid, $text, getReferralKeyboard($key))) {
            $sent = sendNewMessage($peerId, $text, getReferralKeyboard($key));
            if (!empty($sent['cmid'])) {
                setUserSession($userId, [
                    'step'        => 'wait_referral',
                    'service_key' => $key,
                    'ui_cmid'     => (int)$sent['cmid'],
                ]);
            }
        }
        exit('ok');
    }

    if ($act === 'skip_ref') {
        answerCallbackEvent($eventId, $userId, $peerId, 'Заявка отправлена!');
        $key = (string)($payload['key'] ?? '');
        if ($key === '') {
            $sess = getUserSession($userId);
            $key = (string)($sess['service_key'] ?? '');
        }
        finalizeAndSubmitOrder($userId, $key, 'Не указано', $cmid);
        exit('ok');
    }

    // --- Действия персонала в беседе заказов ---
    if (in_array($act, ['staff_take', 'staff_done', 'staff_reject'], true)) {
        $oid = (int)($payload['id'] ?? 0);
        $targetChat = getTargetOrderChatPeerId();

        // Разрешаем нажимать кнопки владельцам бота или участникам привязанной беседы заказов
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
                    . "Спасибо, что выбрали наш магазин! Будем очень благодарны, если вы оставите короткий отзыв о нашей работе по кнопке ниже 👇",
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
$text   = trim((string)($msg['text'] ?? ''));

if ($peerId <= 0 || $fromId <= 0) {
    exit('ok');
}

// Убираем упоминание группы в начале сообщения (в беседах ВК часто шлёт [club123|Имя] /id)
$cleanText = (string)preg_replace('/^(?:\[club\d+\|[^\]]+\]|@club\d+)\s*,?\s*/iu', '', $text);
$lowerText = mb_strtolower($cleanText);

// --- Команда /id (работает и в беседе, и в ЛС) ---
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

// --- Бонус-команда /setchat (только для владельцев — привязывает текущую беседу без правки BotHost) ---
if (isOwner($fromId) && preg_match('/^[!\/\.]setchat$/iu', $cleanText)) {
    updateDb(function (array &$db) use ($peerId): void {
        $db['order_chat_peer_id'] = $peerId;
    });
    sendNewMessage($peerId, "✅ Готово! Этот чат (peer_id: {$peerId}) установлен для приёма всех новых заявок из магазина.");
    exit('ok');
}

// Дальше обрабатываем только ЛС сообщества (в беседах обычные сообщения игнорируем)
if ($peerId > 2000000000) {
    exit('ok');
}

// Проверяем payload кнопки «Магазин» / «Начать»
$payloadCmd = '';
if (!empty($msg['payload'])) {
    $pl = json_decode((string)$msg['payload'], true);
    if (is_array($pl)) {
        $payloadCmd = (string)($pl['cmd'] ?? $pl['command'] ?? '');
    }
}

// Кнопка «Магазин» или приветствие «Начать»
if (
    $payloadCmd === 'shop'
    || $payloadCmd === 'start'
    || preg_match('/^(?:🛒\s*)?(магазин|shop|каталог|услуги|начать|start|меню)$/iu', $cleanText)
) {
    clearUserSession($fromId);

    // Если нажали «Начать» — сначала прикрепляем постоянную нижнюю кнопку «🛒 Магазин»
    if ($payloadCmd === 'start' || preg_match('/^(начать|start)$/iu', $cleanText)) {
        sendNewMessage(
            $peerId,
            "👋 Добро пожаловать! Нажмите кнопку «🛒 Магазин» ниже или выберите услугу прямо сейчас:",
            getBottomMenuKeyboard()
        );
    }

    showCatalogUi($peerId);
    exit('ok');
}

// Если пользователь находится на шаге ввода «откуда узнал / кто привёл»
$sess = getUserSession($fromId);
if (is_array($sess) && ($sess['step'] ?? '') === 'wait_referral' && $cleanText !== '') {
    $serviceKey = (string)($sess['service_key'] ?? '');
    $uiCmid     = (int)($sess['ui_cmid'] ?? 0);
    finalizeAndSubmitOrder($fromId, $serviceKey, $cleanText, $uiCmid > 0 ? $uiCmid : null);
    exit('ok');
}

// Если пользователь написал что-то другое в ЛС — ненавязчиво даём кнопку «Магазин»
sendNewMessage(
    $peerId,
    "Чтобы выбрать услугу и оформить заказ, нажмите кнопку «🛒 Магазин» 👇",
    getBottomMenuKeyboard()
);

exit('ok');
