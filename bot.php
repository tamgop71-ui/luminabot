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
    exit('LUMINA Bot v10 (Reviews System + Staff Templates + 24/7 Sub + Nudge + Auto-Ref) is running.');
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
// КЛАВИАТУРЫ И КАРТОЧКИ МАГАЗИНА, ОТЗЫВОВ И КАБИНЕТА МЕДИА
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
            ['label' => '🛡 Тех. поддержка 24/7 (290₽/мес)', 'payload' => ['act' => 'service', 'key' => 'support_sub'], 'color' => 'positive'],
        ],
        [
            ['label' => '✍️ Описать свой заказ', 'payload' => ['act' => 'custom_order'], 'color' => 'positive'],
        ],
        [
            ['label' => '⭐ Отзывы клиентов', 'payload' => ['act' => 'reviews_view'], 'color' => 'secondary'],
            ['label' => '🎬 Сотрудничество', 'payload' => ['act' => 'service', 'key' => 'media'], 'color' => 'secondary'],
        ],
    ]);
}

function getServiceKeyboard(string $serviceKey): string {
    if ($serviceKey === 'media') {
        return makeInlineKeyboard([
            [
                ['label' => '🔗 Получить мою реф-ссылку', 'payload' => ['act' => 'partner_cabinet'], 'color' => 'positive'],
            ],
            [
                ['label' => '🎬 Подать заявку в медиа', 'payload' => ['act' => 'order_start', 'key' => 'media'], 'color' => 'primary'],
            ],
            [
                ['label' => '⬅️ Назад к услугам', 'payload' => ['act' => 'catalog'], 'color' => 'secondary'],
            ],
        ]);
    }

    $btnLabel = ($serviceKey === 'support_sub') ? '🛡 Подключить поддержку 24/7' : '✅ Оформить заказ';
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

function buildOrderRatingKeyboard(int $orderId, bool $offerSupportSub = true): string {
    $rows = [
        [
            ['label' => '⭐ 5 — Супер!', 'payload' => ['act' => 'rev_rate', 'id' => $orderId, 'stars' => 5], 'color' => 'positive'],
            ['label' => '⭐ 4 — Хорошо', 'payload' => ['act' => 'rev_rate', 'id' => $orderId, 'stars' => 4], 'color' => 'primary'],
        ],
        [
            ['label' => '⭐ 3', 'payload' => ['act' => 'rev_rate', 'id' => $orderId, 'stars' => 3], 'color' => 'secondary'],
            ['label' => '⭐ 2', 'payload' => ['act' => 'rev_rate', 'id' => $orderId, 'stars' => 2], 'color' => 'secondary'],
            ['label' => '⭐ 1', 'payload' => ['act' => 'rev_rate', 'id' => $orderId, 'stars' => 1], 'color' => 'negative'],
        ],
    ];
    if ($offerSupportSub) {
        $rows[] = [
            ['label' => '🛡 Подключить поддержку 24/7 (290₽/мес)', 'payload' => ['act' => 'service', 'key' => 'support_sub'], 'color' => 'positive'],
        ];
    }
    $rows[] = [
        ['label' => '🛒 Вернуться в магазин', 'payload' => ['act' => 'catalog'], 'color' => 'secondary'],
    ];
    return makeInlineKeyboard($rows);
}

function buildReviewTagsKeyboard(int $orderId, int $stars): string {
    $rows = [];
    foreach (REVIEW_QUICK_TAGS as $tKey => $tLabel) {
        $rows[] = [
            ['label' => $tLabel, 'payload' => ['act' => 'rev_tag', 'id' => $orderId, 'stars' => $stars, 'tag' => $tKey], 'color' => 'primary'],
        ];
    }
    $rows[] = [
        ['label' => '⬅️ Изменить оценку', 'payload' => ['act' => 'rev_back', 'id' => $orderId], 'color' => 'secondary'],
    ];
    return makeInlineKeyboard($rows);
}

function buildStaffReviewText(array $rev): string {
    $st = (string)($rev['status'] ?? 'pending');
    $stMap = [
        'pending'              => '⏳ На модерации',
        'approved'             => '✅ Опубликован',
        'rejected'             => '❌ Скрыт',
        'negative_intercepted' => '🚨 Перехвачен (низкая оценка)',
    ];
    $stLabel = $stMap[$st] ?? $st;
    $starsStr = formatStarsVisual((int)($rev['stars'] ?? 5));

    $lines = [
        "✦ ── ОТЗЫВ #R{$rev['id']} • {$stLabel} ── ✦",
        "",
        "📦 Заказ: #{$rev['order_id']} ({$rev['service_emoji']} {$rev['service_title']})",
        "👤 Клиент: [id{$rev['user_id']}|{$rev['user_name']}]",
        "🌟 Оценка: {$starsStr}",
        "💬 Текст отзыва:\n«{$rev['text']}»",
        "🕒 Оставлен: " . date('d.m.Y H:i', (int)$rev['created_at']),
    ];

    if (!empty($rev['pub_note'])) {
        $lines[] = "📢 Публикация: {$rev['pub_note']}";
    }
    if (!empty($rev['bonus_code'])) {
        $lines[] = "🎁 Выдан бонус клиенту: {$rev['bonus_code']} (-{$rev['bonus_percent']}%)";
    }

    return implode("\n", $lines);
}

function buildStaffReviewKeyboard(array $rev): string {
    $rid = (int)$rev['id'];
    $uid = (int)$rev['user_id'];
    $st  = (string)($rev['status'] ?? 'pending');

    $rows = [
        [
            ['type' => 'open_link', 'link' => "https://vk.com/id{$uid}", 'label' => '💬 Связаться с клиентом'],
        ],
    ];

    if ($st === 'pending') {
        $rows[] = [
            ['label' => '✅ Опубликовать', 'payload' => ['act' => 'rev_approve', 'id' => $rid], 'color' => 'positive'],
            ['label' => '❌ Скрыть', 'payload' => ['act' => 'rev_reject', 'id' => $rid], 'color' => 'negative'],
        ];
    }

    return makeInlineKeyboard($rows);
}

function showReviewsShowcase(int $peerId, ?int $cmid = null): void {
    $db = loadDb();
    $summary = getReviewsSummary($db);
    $count = (int)$summary['count'];
    $avg   = number_format((float)$summary['avg'], 2, '.', '');
    $bonusPct = (int)($db['review_bonus_percent'] ?? DEFAULT_REVIEW_BONUS_PERCENT);

    $lines = [
        "✦ ── ОТЗЫВЫ КЛИЕНТОВ LUMINA ── ✦",
        "",
    ];

    if ($count === 0) {
        $lines[] = "⭐ Подтверждённых отзывов в боте пока нет — станьте первым и получите скидку {$bonusPct}% на следующий заказ!";
        $lines[] = "💬 Все отзывы также доступны в обсуждении нашего сообщества ВКонтакте 👇";
    } else {
        $lines[] = "🌟 Общий рейтинг: {$avg} / 5.0 (подтверждённых заказов: {$count})";
        $lines[] = "🎁 За отзыв после заказа дарим скидку {$bonusPct}% на следующую покупку!";
        $lines[] = "━━━━━━━━━━━━━━━━━━";

        foreach ($summary['latest'] as $r) {
            $dt = date('d.m.Y', (int)($r['created_at'] ?? time()));
            $st = (int)($r['stars'] ?? 5);
            $lines[] = "⭐ {$st}/5 • {$r['service_emoji']} {$r['service_title']} (Заказ #{$r['order_id']}, {$dt})";
            $lines[] = "«{$r['text']}» — {$r['user_name']}";
            $lines[] = "";
        }
    }

    $kb = makeInlineKeyboard([
        [
            ['type' => 'open_link', 'link' => REVIEWS_URL, 'label' => '💬 Все отзывы ВКонтакте'],
        ],
        [
            ['label' => '🛒 Перейти к услугам', 'payload' => ['act' => 'catalog'], 'color' => 'positive'],
        ],
    ]);

    $text = trim(implode("\n", $lines));
    if ($cmid !== null && $cmid > 0 && editMessage($peerId, $cmid, $text, $kb)) {
        return;
    }
    sendNewMessage($peerId, $text, $kb);
}

function submitCustomerReview(int $userId, int $orderId, int $stars, string $reviewText, ?int $userCmid = null): void {
    $db = loadDb();
    $order = $db['orders'][(string)$orderId] ?? null;
    if (!is_array($order) || (int)($order['user_id'] ?? 0) !== $userId) {
        clearUserSession($userId);
        showCatalogUi($userId, $userCmid);
        return;
    }

    if (!empty($order['review_submitted'])) {
        clearUserSession($userId);
        $alreadyText = "✅ Вы уже оставили отзыв по заказу #{$orderId}. Спасибо за обратную связь!";
        $kb = makeInlineKeyboard([
            [['label' => '⭐ Смотреть отзывы', 'payload' => ['act' => 'reviews_view'], 'color' => 'primary']],
            [['label' => '🛒 Вернуться в магазин', 'payload' => ['act' => 'catalog'], 'color' => 'secondary']],
        ]);
        if ($userCmid !== null && $userCmid > 0 && editMessage($userId, $userCmid, $alreadyText, $kb)) {
            return;
        }
        sendNewMessage($userId, $alreadyText, $kb);
        return;
    }

    $starsClean = max(1, min(5, $stars));
    $textClean  = trim($reviewText) !== '' ? trim($reviewText) : 'Отличная работа!';
    $isNegative = ($starsClean <= 3);
    $revStatus  = $isNegative ? 'negative_intercepted' : 'pending';

    $rev = null;
    updateDb(function (array &$st) use ($order, $orderId, $userId, $starsClean, $textClean, $revStatus, &$rev): void {
        $rid = (int)($st['next_review_id'] ?? 1);
        $st['next_review_id'] = $rid + 1;
        $rev = [
            'id'            => $rid,
            'order_id'      => $orderId,
            'user_id'       => $userId,
            'user_name'     => (string)($order['user_name'] ?? getVkUserName($userId)),
            'service_key'   => (string)($order['service_key'] ?? ''),
            'service_title' => (string)($order['service_title'] ?? 'Услуга'),
            'service_emoji' => (string)($order['service_emoji'] ?? '📦'),
            'stars'         => $starsClean,
            'text'          => $textClean,
            'status'        => $revStatus,
            'created_at'    => time(),
            'published_at'  => 0,
            'pub_note'      => '',
            'bonus_code'    => '',
            'bonus_percent' => 0,
        ];
        $st['reviews'][(string)$rid] = $rev;
        if (isset($st['orders'][(string)$orderId])) {
            $st['orders'][(string)$orderId]['review_submitted'] = true;
            $st['orders'][(string)$orderId]['review_id'] = $rid;
        }
        unset($st['sessions'][(string)$userId]);
    });

    $staffPeerId = getTargetOrderChatPeerId($db);
    $staffText   = buildStaffReviewText($rev);
    $staffKb     = buildStaffReviewKeyboard($rev);

    if ($staffPeerId > 0) {
        sendNewMessage($staffPeerId, $staffText, $staffKb);
    } else {
        foreach (BOT_OWNER_IDS as $ownId) {
            sendNewMessage($ownId, $staffText, $staffKb);
        }
    }

    if ($isNegative) {
        $clientReply = "🙏 Спасибо за честную обратную связь по заказу #{$orderId}!\n\n"
                     . "Нам очень важно, чтобы всё работало идеально. Мы уже передали ваше обращение старшему администратору — скоро свяжемся с вами в этом диалоге, чтобы разобраться и всё исправить.";
        $clientKb = makeInlineKeyboard([
            [['label' => '🛒 Вернуться в магазин', 'payload' => ['act' => 'catalog'], 'color' => 'primary']],
        ]);
    } else {
        $bonusPct = (int)($db['review_bonus_percent'] ?? DEFAULT_REVIEW_BONUS_PERCENT);
        $clientReply = "🎉 Спасибо за вашу оценку " . formatStarsVisual($starsClean) . " по заказу #{$orderId}!\n\n"
                     . "Ваш отзыв отправлен на проверку — сразу после публикации я пришлю вам персональный промокод на скидку {$bonusPct}% на следующий заказ 🎁";
        $clientKb = makeInlineKeyboard([
            [['label' => '⭐ Посмотреть отзывы', 'payload' => ['act' => 'reviews_view'], 'color' => 'primary']],
            [['label' => '🛒 Вернуться в магазин', 'payload' => ['act' => 'catalog'], 'color' => 'secondary']],
        ]);
    }

    if ($userCmid !== null && $userCmid > 0 && editMessage($userId, $userCmid, $clientReply, $clientKb)) {
        return;
    }
    sendNewMessage($userId, $clientReply, $clientKb);
}

function showPartnerCabinet(int $userId, ?int $cmid = null): void {
    $db = loadDb();
    $partner = findPartnerByVkId($userId, $db);

    if (!is_array($partner)) {
        $text = "✦ ── КАБИНЕТ МЕДИА-ПАРТНЁРА ── ✦\n\n"
              . "Получите персональную реф-ссылку вида:\n"
              . "https://vk.me/club" . VK_GROUP_ID . "?ref=ваш_ник\n\n"
              . "Как это работает:\n"
              . "• Клиент переходит по вашей ссылке — бот автоматически закрепляет его за вами.\n"
              . "• После закрытия каждого заказа вам автоматически начисляется +" . DEFAULT_PARTNER_REWARD_RUB . " руб. и +1 балл.\n"
              . "• За 3 балла можно бесплатно заказать настройку форума, роли или стиль!";

        $kb = makeInlineKeyboard([
            [
                ['label' => '🔗 Создать мою реф-ссылку', 'payload' => ['act' => 'partner_create'], 'color' => 'positive'],
            ],
            [
                ['label' => '🛒 Вернуться в магазин', 'payload' => ['act' => 'catalog'], 'color' => 'secondary'],
            ],
        ]);

        if ($cmid !== null && $cmid > 0 && editMessage($userId, $cmid, $text, $kb)) {
            return;
        }
        sendNewMessage($userId, $text, $kb);
        return;
    }

    $code = (string)$partner['code'];
    $link = buildPartnerRefUrl($code);
    $freePoints = (int)($partner['free_points'] ?? 0);
    $freeReady  = intdiv($freePoints, 3);
    $freeNext   = 3 - ($freePoints % 3);

    $text = "✦ ── КАБИНЕТ МЕДИА • {$code} ── ✦\n\n"
          . "🔗 Ваша реф-ссылка:\n{$link}\n\n"
          . "📊 Статистика:\n"
          . "• Переходов по ссылке: " . (int)($partner['clicks'] ?? 0) . "\n"
          . "• Оформлено заказов: " . (int)($partner['orders_total'] ?? 0) . "\n"
          . "• Закрытых заказов: " . (int)($partner['orders_done'] ?? 0) . "\n\n"
          . "💰 Баланс: " . (int)($partner['balance_rub'] ?? 0) . " руб. (ставка: " . (int)($partner['reward_rub'] ?? DEFAULT_PARTNER_REWARD_RUB) . " руб./заказ)\n"
          . "🎁 Баллы на бесплатную услугу: {$freePoints} (доступно бесплатных услуг: {$freeReady}, до следующей: {$freeNext})";

    $kb = makeInlineKeyboard([
        [
            ['label' => '🎬 Подать заявку в медиа', 'payload' => ['act' => 'order_start', 'key' => 'media'], 'color' => 'primary'],
        ],
        [
            ['label' => '🛒 Вернуться в магазин', 'payload' => ['act' => 'catalog'], 'color' => 'secondary'],
        ],
    ]);

    if ($cmid !== null && $cmid > 0 && editMessage($userId, $cmid, $text, $kb)) {
        return;
    }
    sendNewMessage($userId, $text, $kb);
}

// ==========================================================
// КАРТОЧКА ЗАКАЗА В БЕСЕДЕ ПЕРСОНАЛА + КНОПКИ-ШАБЛОНЫ
// ==========================================================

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

    if (!empty($order['applied_bonus_note'])) {
        $lines[] = "🎁 Бонус клиента: {$order['applied_bonus_note']}";
    }

    $lines[] = "📢 Источник / реферал: {$order['referral']}";
    if (!empty($order['ref_partner_code'])) {
        $lines[] = "🔗 Закреплённый медиа-партнёр: {$order['ref_partner_code']}";
    }
    if (!empty($order['partner_reward_note'])) {
        $lines[] = "💸 Бонус партнёру: {$order['partner_reward_note']}";
    }
    if (!empty($order['templates_sent']) && is_array($order['templates_sent'])) {
        $lines[] = "📨 Отправлено клиенту: " . implode(', ', $order['templates_sent']);
    }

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

    if (in_array($status, ['new', 'in_progress'], true)) {
        $rows[] = [
            ['label' => '🔑 Запросить FTP/БД', 'payload' => ['act' => 'tpl_ftp', 'id' => $oid], 'color' => 'primary'],
            ['label' => '💳 Отправить реквизиты', 'payload' => ['act' => 'tpl_pay', 'id' => $oid], 'color' => 'primary'],
        ];
        $rows[] = [
            ['label' => '❓ Уточнить ТЗ', 'payload' => ['act' => 'tpl_tz', 'id' => $oid], 'color' => 'secondary'],
        ];
    }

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

function getTemplateMessageForClient(string $tplAct, array $order, array $db): array {
    $oid = (int)$order['id'];
    $srvTitle = (string)$order['service_title'];

    if ($tplAct === 'tpl_ftp') {
        $txt = "🔑 Запрос данных доступа по заказу #{$oid} ({$srvTitle})\n"
             . "━━━━━━━━━━━━━━━━━━\n"
             . "Чтобы мы могли приступить к установке/настройке, отправьте ответным сообщением данные от вашего хостинга:\n\n"
             . "1️⃣ Домен сайта (например: forum-project.ru)\n"
             . "2️⃣ FTP-доступ:\n"
             . "  • Хост / IP и порт (например: ftp.hostgta.net:2345 или IP)\n"
             . "  • Логин и пароль от FTP\n"
             . "3️⃣ База данных MySQL (если нужна установка/настройка БД):\n"
             . "  • Хост (обычно localhost), имя БД, логин и пароль\n\n"
             . "💡 Где взять на хостинге:\n"
             . "• BeenHost / HG Panel → вкладки «FTP-пользователи» (порт 2345) и «MySQL»\n"
             . "• ISPmanager / REG.RU → «FTP-пользователи» и «Базы данных»\n"
             . "• Beget / Timeweb → разделы «FTP» и «MySQL» в панели управления\n\n"
             . "🔒 После завершения работы вы сможете сразу сменить пароли в панели хостинга.";
        return ['label' => '🔑 FTP/БД', 'text' => $txt];
    }

    if ($tplAct === 'tpl_pay') {
        $payDetails = trim((string)($db['payment_details'] ?? DEFAULT_PAYMENT_DETAILS));
        $txt = "💳 Оплата заказа #{$oid} ({$srvTitle})\n"
             . "━━━━━━━━━━━━━━━━━━\n"
             . $payDetails;
        return ['label' => '💳 Реквизиты', 'text' => $txt];
    }

    $txt = "❓ Уточнение деталей по заказу #{$oid} ({$srvTitle})\n"
         . "━━━━━━━━━━━━━━━━━━\n"
         . "Подскажите, пожалуйста, подробнее, что именно нужно сделать, чтобы мы сделали всё максимально чётко:\n\n"
         . "• Тематика проекта и название (например, CRMP / SA-MP / игровой портал);\n"
         . "• Предпочтения по цветам и стилю (тёмный, неон, минимализм и т.д.);\n"
         . "• Список нужных разделов, ролей (красок) или функций плагина;\n"
         . "• Ссылка на форум или примеры, если уже есть.\n\n"
         . "✍️ Просто напишите ответ прямо в этот диалог — сообщение автоматически передастся исполнителю!";
    return ['label' => '❓ Уточнение ТЗ', 'text' => $txt];
}

function showCatalogUi(int $peerId, ?int $cmid = null): void {
    recordShopVisit($peerId, '', true);

    $db = loadDb();
    $boundRef = getBoundUserRefCode($peerId, $db);
    $activeBonus = getActiveUserBonus($peerId, $db);

    $banners = '';
    if ($boundRef !== '') {
        $banners .= "\n🔗 Вы перешли по приглашению партнёра: {$boundRef}";
    }
    if (is_array($activeBonus)) {
        $banners .= "\n🎁 У вас активна скидка {$activeBonus['percent']}% за отзыв (промокод {$activeBonus['code']}) — применится автоматически!";
    }
    if ($banners !== '') {
        $banners .= "\n";
    }

    $text = "✦ ── МАГАЗИН УСЛУГ LUMINA ── ✦{$banners}\n"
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
    $descClean = trim($customDesc);
    $dbSnap = loadDb();

    $partnerCode = getBoundUserRefCode($userId, $dbSnap);
    if ($partnerCode === '' && $referral !== '' && $referral !== 'Не указано') {
        $maybeCode = sanitizeRefCode($referral);
        if ($maybeCode !== '' && isset($dbSnap['partners'][$maybeCode])) {
            $partnerCode = $maybeCode;
        }
    }

    if ($partnerCode !== '') {
        $pInfo = $dbSnap['partners'][$partnerCode] ?? null;
        $pOwner = (is_array($pInfo) && !empty($pInfo['owner_vk_id']))
            ? " ([id{$pInfo['owner_vk_id']}|" . ($pInfo['owner_name'] ?: $partnerCode) . "])"
            : "";
        $refClean = "🔗 Реф-ссылка: {$partnerCode}{$pOwner}";
    } else {
        $refClean = trim($referral) !== '' ? trim($referral) : 'Не указано';
    }

    $bonusNote = '';
    if ($serviceKey !== 'media') {
        $activeBonus = getActiveUserBonus($userId, $dbSnap);
        if (is_array($activeBonus)) {
            $bonusNote = "Скидка {$activeBonus['percent']}% (промокод {$activeBonus['code']})";
        }
    }

    $order = null;
    updateDb(function (array &$db) use ($userId, $userName, $serviceKey, $srv, $refClean, $descClean, $partnerCode, $bonusNote, &$order): void {
        $oid = (int)($db['next_order_id'] ?? 1);
        $db['next_order_id'] = $oid + 1;
        $order = [
            'id'                  => $oid,
            'user_id'             => $userId,
            'user_name'           => $userName,
            'service_key'         => $serviceKey,
            'service_title'       => $srv['title'],
            'service_emoji'       => $srv['emoji'],
            'custom_description'  => $descClean,
            'applied_bonus_note'  => $bonusNote,
            'referral'            => $refClean,
            'ref_partner_code'    => $partnerCode,
            'partner_reward_note' => '',
            'templates_sent'      => [],
            'review_submitted'    => false,
            'review_id'           => 0,
            'status'              => 'new',
            'created_at'          => time(),
            'worker_id'           => 0,
            'worker_name'         => '',
            'finished_at'         => 0,
            'staff_peer_id'       => 0,
            'staff_cmid'          => 0,
        ];
        $db['orders'][(string)$oid] = $order;
        unset($db['sessions'][(string)$userId]);

        if ($partnerCode !== '' && isset($db['partners'][$partnerCode])) {
            $db['partners'][$partnerCode]['orders_total'] = (int)($db['partners'][$partnerCode]['orders_total'] ?? 0) + 1;
        }
    });

    if ($bonusNote !== '' && is_array($order)) {
        consumeUserBonusForOrder($userId, (int)$order['id']);
    }

    markShopOrdered($userId);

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

    $descLine  = ($descClean !== '') ? "\n📝 Ваш заказ: {$descClean}" : "";
    $bonusLine = ($bonusNote !== '') ? "\n🎁 Применён бонус: {$bonusNote}" : "";
    $clientText = "✅ Заявка #{$order['id']} успешно отправлена!\n\n"
                . "📦 Услуга: {$srv['emoji']} {$srv['title']}{$descLine}{$bonusLine}\n"
                . "📢 Источник: {$refClean}\n\n"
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

    if ($act === 'reviews_view') {
        answerCallbackEvent($eventId, $userId, $peerId);
        showReviewsShowcase($peerId, $cmid);
        exit('ok');
    }

    if ($act === 'partner_cabinet') {
        answerCallbackEvent($eventId, $userId, $peerId);
        clearUserSession($userId);
        showPartnerCabinet($userId, $cmid);
        exit('ok');
    }

    if ($act === 'partner_create') {
        answerCallbackEvent($eventId, $userId, $peerId);
        setUserSession($userId, [
            'step'    => 'wait_partner_code',
            'ui_cmid' => $cmid,
        ]);
        $text = "🔗 Создание персональной реф-ссылки\n"
              . "━━━━━━━━━━━━━━━━━━\n"
              . "Введите желаемый ник или код на латинице (от 2 до 24 символов, без пробелов — например: ivan_crmp):\n\n"
              . "После ввода вы сразу получите готовую ссылку вида https://vk.me/club" . VK_GROUP_ID . "?ref=ваш_ник";
        $kb = makeInlineKeyboard([
            [['label' => '⬅️ Отмена', 'payload' => ['act' => 'partner_cabinet'], 'color' => 'negative']],
        ]);
        if (!editMessage($peerId, $cmid, $text, $kb)) {
            $sent = sendNewMessage($peerId, $text, $kb);
            if (!empty($sent['cmid'])) {
                setUserSession($userId, [
                    'step'    => 'wait_partner_code',
                    'ui_cmid' => (int)$sent['cmid'],
                ]);
            }
        }
        exit('ok');
    }

    if ($act === 'custom_order') {
        answerCallbackEvent($eventId, $userId, $peerId);
        recordShopVisit($userId, 'Индивидуальный заказ');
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
        recordShopVisit($userId, (string)$srv['title']);

        if ($key === 'media') {
            $cta = 'Получите свою реф-ссылку в 1 клик или оставьте заявку в команду медиа:';
        } elseif ($key === 'support_sub') {
            $cta = 'Нажмите «🛡 Подключить поддержку 24/7», чтобы оформить ежемесячное сопровождение:';
        } else {
            $cta = 'Нажмите «✅ Оформить заказ», чтобы оставить заявку:';
        }
        $text = "✦ ── {$srv['emoji']} {$srv['title']} ── ✦\n\n"
              . "{$srv['description']}\n\n"
              . $cta;
        if (!editMessage($peerId, $cmid, $text, getServiceKeyboard($key))) {
            sendNewMessage($peerId, $text, getServiceKeyboard($key));
        }
        exit('ok');
    }

    if ($act === 'order_start') {
        $key = (string)($payload['key'] ?? '');
        $services = SHOP_SERVICES;
        if (!isset($services[$key])) {
            answerCallbackEvent($eventId, $userId, $peerId);
            showCatalogUi($peerId, $cmid);
            exit('ok');
        }
        $srv = $services[$key];
        recordShopVisit($userId, (string)$srv['title']);

        $boundCode = getBoundUserRefCode($userId);
        if (($boundCode !== '' || $key === 'support_sub') && $key !== 'media') {
            $refArg = ($boundCode !== '') ? $boundCode : 'Подписка 24/7 из меню / после сдачи форума';
            answerCallbackEvent($eventId, $userId, $peerId, "Заявка «{$srv['title']}» отправлена!");
            finalizeAndSubmitOrder($userId, $key, $refArg, $cmid, '');
            exit('ok');
        }

        answerCallbackEvent($eventId, $userId, $peerId);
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

    // --- Шаг 1 отзыва: клиент нажал кнопку оценки 1..5 звёзд ---
    if ($act === 'rev_rate') {
        $oid   = (int)($payload['id'] ?? 0);
        $stars = max(1, min(5, (int)($payload['stars'] ?? 5)));
        $db = loadDb();
        $order = $db['orders'][(string)$oid] ?? null;

        if (!is_array($order) || (int)($order['user_id'] ?? 0) !== $userId) {
            answerCallbackEvent($eventId, $userId, $peerId, 'Заказ не найден');
            exit('ok');
        }
        if (!empty($order['review_submitted'])) {
            answerCallbackEvent($eventId, $userId, $peerId, 'Отзыв по этому заказу уже оставлен!');
            exit('ok');
        }

        answerCallbackEvent($eventId, $userId, $peerId, "Оценка: {$stars}/5");
        setUserSession($userId, [
            'step'     => 'wait_review_text',
            'order_id' => $oid,
            'stars'    => $stars,
            'ui_cmid'  => $cmid,
        ]);

        $promptLine = ($stars <= 3)
            ? "Подскажите, пожалуйста, что пошло не так или чего не хватило? Мы сразу разберёмся и всё исправим:"
            : "Напишите пару слов о работе ответным сообщением ИЛИ выберите готовый быстрый тег кнопкой ниже 👇";

        $txt = "⭐ Оценка по заказу #{$oid}: " . formatStarsVisual($stars) . "\n\n" . $promptLine;
        $kb  = buildReviewTagsKeyboard($oid, $stars);
        if (!editMessage($peerId, $cmid, $txt, $kb)) {
            $sent = sendNewMessage($peerId, $txt, $kb);
            if (!empty($sent['cmid'])) {
                setUserSession($userId, [
                    'step'     => 'wait_review_text',
                    'order_id' => $oid,
                    'stars'    => $stars,
                    'ui_cmid'  => (int)$sent['cmid'],
                ]);
            }
        }
        exit('ok');
    }

    if ($act === 'rev_back') {
        answerCallbackEvent($eventId, $userId, $peerId);
        $oid = (int)($payload['id'] ?? 0);
        clearUserSession($userId);
        $db = loadDb();
        $order = $db['orders'][(string)$oid] ?? null;
        if (is_array($order)) {
            $bonusPct = (int)($db['review_bonus_percent'] ?? DEFAULT_REVIEW_BONUS_PERCENT);
            $txt = "⭐ Оцените выполнение заказа #{$oid} ({$order['service_emoji']} {$order['service_title']}):\n\n"
                 . "Выберите оценку кнопкой ниже — за отзыв дарим промокод на скидку {$bonusPct}% на следующий заказ 🎁";
            $offerSub = ((string)($order['service_key'] ?? '') !== 'support_sub');
            editMessage($peerId, $cmid, $txt, buildOrderRatingKeyboard($oid, $offerSub));
        }
        exit('ok');
    }

    if ($act === 'rev_tag') {
        $oid    = (int)($payload['id'] ?? 0);
        $stars  = max(1, min(5, (int)($payload['stars'] ?? 5)));
        $tagKey = (string)($payload['tag'] ?? '');
        $tags   = REVIEW_QUICK_TAGS;
        $tagTxt = (string)($tags[$tagKey] ?? '⚡ Сделали быстро и чётко');

        answerCallbackEvent($eventId, $userId, $peerId, 'Спасибо за отзыв!');
        submitCustomerReview($userId, $oid, $stars, $tagTxt, $cmid);
        exit('ok');
    }

    // --- Модерация отзывов в беседе персонала: Опубликовать / Скрыть ---
    if (in_array($act, ['rev_approve', 'rev_reject'], true)) {
        $rid = (int)($payload['id'] ?? 0);
        $targetChat = getTargetOrderChatPeerId();

        if (!isOwner($userId) && ($targetChat <= 0 || $peerId !== $targetChat)) {
            answerCallbackEvent($eventId, $userId, $peerId, 'Недостаточно прав');
            exit('ok');
        }

        $db = loadDb();
        $rev = $db['reviews'][(string)$rid] ?? null;
        if (!is_array($rev)) {
            answerCallbackEvent($eventId, $userId, $peerId, 'Отзыв не найден');
            exit('ok');
        }

        if ((string)($rev['status'] ?? '') !== 'pending') {
            answerCallbackEvent($eventId, $userId, $peerId, 'Отзыв уже промодерирован');
            exit('ok');
        }

        if ($act === 'rev_reject') {
            $updatedRev = null;
            updateDb(function (array &$st) use ($rid, &$updatedRev): void {
                if (!isset($st['reviews'][(string)$rid])) return;
                $st['reviews'][(string)$rid]['status'] = 'rejected';
                $updatedRev = $st['reviews'][(string)$rid];
            });
            answerCallbackEvent($eventId, $userId, $peerId, "Отзыв #R{$rid} скрыт");
            if (is_array($updatedRev)) {
                editMessage($peerId, $cmid, buildStaffReviewText($updatedRev), buildStaffReviewKeyboard($updatedRev));
            }
            exit('ok');
        }

        $pub = publishReviewExternally($rev, $db);
        $clientVkId = (int)($rev['user_id'] ?? 0);
        $bonus = grantReviewBonusToUser($clientVkId, $rid);

        $updatedRev = null;
        updateDb(function (array &$st) use ($rid, $pub, $bonus, &$updatedRev): void {
            $k = (string)$rid;
            if (!isset($st['reviews'][$k])) return;
            $st['reviews'][$k]['status']        = 'approved';
            $st['reviews'][$k]['published_at']  = time();
            $st['reviews'][$k]['vk_comment_id'] = (int)($pub['comment_id'] ?? 0);
            $st['reviews'][$k]['pub_note']      = (string)($pub['note'] ?? '');
            $st['reviews'][$k]['bonus_code']    = (string)($bonus['code'] ?? '');
            $st['reviews'][$k]['bonus_percent'] = (int)($bonus['percent'] ?? DEFAULT_REVIEW_BONUS_PERCENT);
            $updatedRev = $st['reviews'][$k];
        });

        answerCallbackEvent($eventId, $userId, $peerId, "Отзыв #R{$rid} опубликован, бонус выдан!");
        if (is_array($updatedRev)) {
            editMessage($peerId, $cmid, buildStaffReviewText($updatedRev), buildStaffReviewKeyboard($updatedRev));
        }

        if ($clientVkId > 0) {
            $bonusKb = makeInlineKeyboard([
                [['label' => '🛒 Использовать скидку ' . $bonus['percent'] . '%', 'payload' => ['act' => 'catalog'], 'color' => 'positive']],
                [['label' => '⭐ Посмотреть отзывы', 'payload' => ['act' => 'reviews_view'], 'color' => 'secondary']],
            ]);
            sendNewMessage(
                $clientVkId,
                "🎁 Спасибо за ваш отзыв о LUMINA! Он опубликован в нашей витрине.\n\n"
                . "Ваш персональный бонус активирован:\n"
                . "🎟 Промокод: {$bonus['code']} — скидка {$bonus['percent']}% на следующий заказ (стиль, плагин, настройка или подписка 24/7).\n\n"
                . "Скидка применится автоматически при оформлении следующей заявки 👇",
                $bonusKb
            );
        }
        exit('ok');
    }

    // --- Кнопки-шаблоны персонала в карточке заказа ---
    if (in_array($act, ['tpl_ftp', 'tpl_pay', 'tpl_tz'], true)) {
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

        $tpl = getTemplateMessageForClient($act, $order, $db);
        $sendRes = sendNewMessage((int)$order['user_id'], $tpl['text']);
        if (!empty($sendRes['raw']['error'])) {
            $errMsg = (string)($sendRes['raw']['error']['error_msg'] ?? 'Ошибка отправки в ЛС');
            answerCallbackEvent($eventId, $userId, $peerId, "Ошибка: {$errMsg}");
            exit('ok');
        }

        $updated = null;
        updateDb(function (array &$st) use ($oid, $tpl, &$updated): void {
            $k = (string)$oid;
            if (!isset($st['orders'][$k])) return;
            $sentList = (array)($st['orders'][$k]['templates_sent'] ?? []);
            if (!in_array($tpl['label'], $sentList, true)) {
                $sentList[] = $tpl['label'];
            }
            $st['orders'][$k]['templates_sent'] = $sentList;
            $updated = $st['orders'][$k];
        });

        answerCallbackEvent($eventId, $userId, $peerId, "Отправлено клиенту: {$tpl['label']}");
        if (is_array($updated)) {
            editMessage($peerId, $cmid, buildStaffOrderText($updated), buildStaffOrderKeyboard($updated));
        }
        exit('ok');
    }

    // --- Действия управления статусом заказа в беседе ---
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
                $pCode = (string)($updated['ref_partner_code'] ?? '');
                if ($pCode !== '') {
                    $rw = rewardPartnerForCompletedOrder($pCode, $updated);
                    if (is_array($rw)) {
                        $note = "+{$rw['reward_rub']} руб. и +1 балл (баланс: {$rw['partner']['balance_rub']} руб.)";
                        $updated['partner_reward_note'] = $note;
                        updateDb(function (array &$st) use ($oid, $note): void {
                            if (isset($st['orders'][(string)$oid])) {
                                $st['orders'][(string)$oid]['partner_reward_note'] = $note;
                            }
                        });
                    }
                }

                $bonusPct = (int)($db['review_bonus_percent'] ?? DEFAULT_REVIEW_BONUS_PERCENT);

                $srvKey = (string)($updated['service_key'] ?? '');
                if ($srvKey === 'support_sub') {
                    $subInfo = activateSupportSubscription((int)$updated['user_id'], (string)$updated['user_name'], 30, 290);
                    $expDate = date('d.m.Y', (int)($subInfo['expires_at'] ?? (time() + 2592000)));
                    editMessage($peerId, $cmid, buildStaffOrderText($updated), buildStaffOrderKeyboard($updated));

                    sendNewMessage(
                        (int)$updated['user_id'],
                        "🛡 Подписка «Тех. поддержка форума 24/7» активирована до {$expDate}!\n\n"
                        . "Теперь по любым вопросам (бэкапы, установка плагинов, правка багов, обновление ролей под ивенты) просто пишите прямо в этот диалог — мы на связи 24/7!\n\n"
                        . "⭐ Оцените оформление в 1 нажатие ниже — за отзыв дарим скидку {$bonusPct}% на следующую покупку 🎁",
                        buildOrderRatingKeyboard($oid, false)
                    );
                    exit('ok');
                }

                editMessage($peerId, $cmid, buildStaffOrderText($updated), buildStaffOrderKeyboard($updated));

                sendNewMessage(
                    (int)$updated['user_id'],
                    "🎉 Ваш заказ #{$oid} ({$updated['service_emoji']} {$updated['service_title']}) полностью готов!\n\n"
                    . "Спасибо, что выбрали LUMINA! Оцените нашу работу в 1 клик ниже — за отзыв подарим промокод на скидку {$bonusPct}% на следующий заказ 🎁\n\n"
                    . "💡 Также вы можете подключить ежемесячную подписку «🛡 Тех. поддержка форума 24/7» (290 руб./мес): регулярные бэкапы, установка плагинов, правка багов и обновление ролей под сезонные ивенты.",
                    buildOrderRatingKeyboard($oid, true)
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

// 4.1. Системные события беседы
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

$incomingRef = trim((string)($msg['ref'] ?? ''));
$incomingRefSource = trim((string)($msg['ref_source'] ?? ''));
$justBoundRef = null;
if ($peerId < 2000000000 && $incomingRef !== '') {
    $justBoundRef = bindUserReferralCode($fromId, $incomingRef, $incomingRefSource);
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
if (isOwner($fromId) && $cleanText !== '' && preg_match('/^[!\/\.](setchat|статус|status|рассылка|broadcast|интервал|interval|чат|chat|чаты|chats|триггеры|triggers|триггер|trigger|кд|cd|текст|text|превью|preview|тихийчас|quiet|антиспам|antispam|заказы|orders|рефералы|refs|дожим|nudge|партнеры|partners|партнер|partner|реквизиты|pay|подписки|subs|отзывы|reviews|помощь|help)(?:\s+(.*))?$/isu', $cleanText, $m)) {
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
            sendNewMessage($peerId, "✅ Готово! Этот чат (peer_id: {$peerId}) установлен для приёма заявок и модерации отзывов.\n(Рекламная рассылка в этой рабочей беседе автоматически выключена).");
            exit('ok');

        case 'помощь':
        case 'help':
            sendNewMessage(
                $peerId,
                "⚙️ Команды управления ботом LUMINA:\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "📢 Рассылка (очередь 30 мин: Услуги ↔ Набор медиа):\n"
                . "• !рассылка all [текст] — отправить во ВСЕ чаты\n"
                . "• !рассылка сейчас / услуги / медиа | вкл / выкл | !интервал [мин]\n"
                . "• !текст [текст / сброс] | !текст медиа [текст / сброс] | !превью [медиа]\n"
                . "• !тихийчас 23-08 (или выкл) | !антиспам вкл/выкл | !чат вкл/выкл | !чаты\n"
                . "• !триггеры | !триггер +фраза / -фраза | !кд [сек]\n\n"
                . "⭐ Отзывы, дожим, подписки 24/7 и медиа (?ref=):\n"
                . "• !отзывы — витрина отзывов | !отзывы тема <id или URL> | !отзывы бонус <процент>\n"
                . "• !дожим вкл / выкл / время [мин] / список / тест\n"
                . "• !реквизиты [текст / сброс] — реквизиты для кнопки оплаты\n"
                . "• !подписки — активные подписки «Тех. поддержка 24/7»\n"
                . "• !партнеры | !партнер создать <код> <vk_id> [руб] | ставка | выплата\n\n"
                . "🛒 Заявки:\n"
                . "• /id | /setchat | !заказы | !рефералы | !статус"
            );
            exit('ok');

        case 'отзывы':
        case 'reviews':
            if ($args === '') {
                showReviewsShowcase($peerId);
                exit('ok');
            }
            if (preg_match('/^(?:тема|topic)\s+(.+)$/iu', $args, $tm)) {
                $rawTopic = trim($tm[1]);
                $topicNum = 0;
                if (preg_match('/topic-\d+_(\d+)/i', $rawTopic, $um)) {
                    $topicNum = (int)$um[1];
                } elseif (ctype_digit($rawTopic)) {
                    $topicNum = (int)$rawTopic;
                }
                if ($topicNum <= 0) {
                    sendNewMessage($peerId, "⚠️ Укажите ID темы обсуждения ВК или ссылку на неё.\nПример: !отзывы тема https://vk.com/topic-243796188_52345678");
                    exit('ok');
                }
                updateDb(function (array &$s) use ($topicNum): void {
                    $s['reviews_topic_id'] = $topicNum;
                });
                sendNewMessage($peerId, "✅ Тема обсуждений ВК (#{$topicNum}) привязана! Теперь при нажатии «✅ Опубликовать» отзыв будет автоматически отправляться в это обсуждение.");
                exit('ok');
            }
            if (preg_match('/^(?:бонус|bonus|скидка)\s+(\d+)$/iu', $args, $bm)) {
                $pct = (int)$bm[1];
                if ($pct < 5 || $pct > 90) {
                    sendNewMessage($peerId, "⚠️ Укажите процент скидки за отзыв от 5 до 90 (например: !отзывы бонус 15).");
                    exit('ok');
                }
                updateDb(function (array &$s) use ($pct): void {
                    $s['review_bonus_percent'] = $pct;
                });
                sendNewMessage($peerId, "🎁 Бонус за оставленный отзыв установлен: промокод на скидку {$pct}%.");
                exit('ok');
            }
            sendNewMessage($peerId, "⚠️ Использование:\n• !отзывы — открыть витрину отзывов\n• !отзывы тема <ссылка или ID темы ВК>\n• !отзывы бонус <процент>");
            exit('ok');

        case 'реквизиты':
        case 'pay':
            if ($args === '') {
                $cur = (string)(loadDb()['payment_details'] ?? DEFAULT_PAYMENT_DETAILS);
                sendNewMessage($peerId, "💳 Текущие реквизиты:\n━━━━━━━━━━━━━━━━━━\n{$cur}\n\nИзменить: !реквизиты [новый текст]");
                exit('ok');
            }
            $newPay = (mb_strtolower($args) === 'сброс') ? DEFAULT_PAYMENT_DETAILS : $args;
            updateDb(function (array &$s) use ($newPay): void {
                $s['payment_details'] = $newPay;
            });
            sendNewMessage($peerId, "✅ Реквизиты обновлены!");
            exit('ok');

        case 'подписки':
        case 'subs':
            $s = loadDb();
            $subs = $s['subscriptions'] ?? [];
            if (empty($subs)) {
                sendNewMessage($peerId, "🛡 Активных подписок «Тех. поддержка форума 24/7» пока нет.");
                exit('ok');
            }
            $now = time();
            $lines = ["🛡 Подписки «Тех. поддержка форума 24/7» (" . count($subs) . "):"];
            foreach ($subs as $sub) {
                $exp = (int)($sub['expires_at'] ?? 0);
                $stIcon = ($exp > $now) ? '🟢' : '🔴';
                $daysLeft = max(0, (int)ceil(($exp - $now) / 86400));
                $lines[] = "{$stIcon} [id{$sub['user_id']}|{$sub['user_name']}] — до " . date('d.m.Y', $exp) . " (осталось {$daysLeft} дн.)";
            }
            sendNewMessage($peerId, implode("\n", $lines));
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

            $nudgeOn = !empty($s['nudge_enabled']) ? '🟢 вкл' : '🔴 выкл';
            $nudgeMin = (int)round(((int)($s['nudge_delay_sec'] ?? DEFAULT_NUDGE_DELAY_SEC)) / 60);
            $pendingNudges = count(array_filter($s['shop_funnels'] ?? [], fn($f) => is_array($f) && empty($f['ordered']) && empty($f['nudged'])));

            $orders = array_values($s['orders'] ?? []);
            $newCnt = count(array_filter($orders, fn($o) => ($o['status'] ?? '') === 'new'));
            $wrkCnt = count(array_filter($orders, fn($o) => ($o['status'] ?? '') === 'in_progress'));
            $donCnt = count(array_filter($orders, fn($o) => ($o['status'] ?? '') === 'done'));
            $subsCnt = count(array_filter($s['subscriptions'] ?? [], fn($sb) => is_array($sb) && (int)($sb['expires_at'] ?? 0) > time()));
            $partnersCnt = count($s['partners'] ?? []);

            $revSum = getReviewsSummary($s);
            $pendingRevs = count(array_filter($s['reviews'] ?? [], fn($r) => is_array($r) && ($r['status'] ?? '') === 'pending'));
            $topicId = (int)($s['reviews_topic_id'] ?? REVIEWS_TOPIC_ID);
            $topicStr = $topicId > 0 ? "#{$topicId}" : 'не задана';

            $staffChat = getTargetOrderChatPeerId($s);
            $staffStr = $staffChat > 0 ? (string)$staffChat : 'не задан (/setchat)';

            sendNewMessage(
                $peerId,
                "📊 Статус бота LUMINA:\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "📢 Авто-рассылка: {$onOff}\n"
                . "🔄 Следующий пост: {$nextPostName}\n"
                . "⏱ Интервал: {$intMin} мин. (через ~{$nextMin} мин.) | 🌙 Тихие: {$quietStr}\n"
                . "💬 Активных бесед: {$activeChats} из {$totalChats} | ⚡ Триггеров: " . count($s['triggers']) . "\n"
                . "📈 Рассылок: " . (int)($s['stats']['broadcasts_sent'] ?? 0) . " | Триггеров: " . (int)($s['stats']['triggers_fired'] ?? 0) . "\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "⭐ Отзывы: {$revSum['count']} опубл. (ср. {$revSum['avg']}/5), на модерации: {$pendingRevs}, тема ВК: {$topicStr}\n"
                . "🎯 Авто-дожим: {$nudgeOn} (через {$nudgeMin} мин., в ожидании: {$pendingNudges}, отправлено: " . (int)($s['stats']['nudges_sent'] ?? 0) . ")\n"
                . "🛡 Подписок 24/7: {$subsCnt} | 🎬 Медиа: {$partnersCnt} (рефералов: " . count($s['user_refs'] ?? []) . ")\n"
                . "🛒 Заявки: 🆕 {$newCnt} | 🛠 {$wrkCnt} | ✅ {$donCnt}\n"
                . "📥 Чат заявок: {$staffStr}"
            );
            exit('ok');

        case 'дожим':
        case 'nudge':
            $sub = mb_strtolower($args);
            if (in_array($sub, ['вкл', 'on', '1'], true)) {
                updateDb(function (array &$s): void { $s['nudge_enabled'] = true; });
                sendNewMessage($peerId, "🟢 Мягкий авто-дожим ВКЛЮЧЁН.");
                exit('ok');
            }
            if (in_array($sub, ['выкл', 'off', '0'], true)) {
                updateDb(function (array &$s): void { $s['nudge_enabled'] = false; });
                sendNewMessage($peerId, "🔴 Мягкий авто-дожим ВЫКЛЮЧЕН.");
                exit('ok');
            }
            if (in_array($sub, ['тест', 'test', 'превью'], true)) {
                sendNewMessage($peerId, buildNudgeMessageText('Форум'), getNudgeKeyboard());
                exit('ok');
            }
            if (in_array($sub, ['список', 'list', 'очередь'], true)) {
                $s = loadDb();
                $delay = max(60, (int)($s['nudge_delay_sec'] ?? DEFAULT_NUDGE_DELAY_SEC));
                $now = time();
                $pending = [];
                foreach (($s['shop_funnels'] ?? []) as $f) {
                    if (!is_array($f) || !empty($f['ordered']) || !empty($f['nudged'])) continue;
                    $leftSec = max(0, ((int)($f['last_activity_at'] ?? 0) + $delay) - $now);
                    $leftMin = (int)ceil($leftSec / 60);
                    $srv = (string)($f['last_service_title'] ?? 'Каталог');
                    $pending[] = "• id{$f['user_id']} ({$srv}) — отправка через ~{$leftMin} мин.";
                }
                if (empty($pending)) {
                    sendNewMessage($peerId, "🎯 Очередь авто-дожима сейчас пуста.");
                } else {
                    sendNewMessage($peerId, "🎯 В очереди авто-дожима (" . count($pending) . "):\n" . implode("\n", $pending));
                }
                exit('ok');
            }
            if (preg_match('/^(?:время|time|мин)\s+(\d+)$/iu', $args, $nm)) {
                $mins = (int)$nm[1];
                if ($mins < 1 || $mins > 1440) {
                    sendNewMessage($peerId, "⚠️ Укажите задержку в минутах от 1 до 1440 (например: !дожим время 150).");
                    exit('ok');
                }
                updateDb(function (array &$s) use ($mins): void { $s['nudge_delay_sec'] = $mins * 60; });
                sendNewMessage($peerId, "⏱ Задержка авто-дожима установлена: {$mins} мин.");
                exit('ok');
            }
            sendNewMessage($peerId, "⚠️ Использование:\n• !дожим вкл / выкл\n• !дожим время [минуты] (от 1 мин.)\n• !дожим список | !дожим тест");
            exit('ok');

        case 'партнеры':
        case 'partners':
            $s = loadDb();
            $partners = $s['partners'] ?? [];
            if (empty($partners)) {
                sendNewMessage($peerId, "🎬 Медиа-партнёров пока нет. Выдайте партнёру ссылку https://vk.me/club" . VK_GROUP_ID . "?ref=ник или создайте через !партнер создать <код> <vk_id>");
                exit('ok');
            }
            $lines = ["🎬 Медиа-партнёры (" . count($partners) . "):"];
            foreach ($partners as $p) {
                $code = (string)$p['code'];
                $ownerTag = !empty($p['owner_vk_id']) ? "[id{$p['owner_vk_id']}|" . ($p['owner_name'] ?: 'владелец') . "]" : "не привязан";
                $lines[] = "• {$code} ({$ownerTag}) — кликов: " . (int)($p['clicks'] ?? 0)
                         . ", заказов: " . (int)($p['orders_done'] ?? 0) . "/" . (int)($p['orders_total'] ?? 0)
                         . ", баланс: " . (int)($p['balance_rub'] ?? 0) . "₽, баллов: " . (int)($p['free_points'] ?? 0);
            }
            sendNewMessage($peerId, implode("\n", $lines));
            exit('ok');

        case 'партнер':
        case 'partner':
            $parts = preg_split('/\s+/u', $args);
            $actSub = mb_strtolower((string)($parts[0] ?? ''));

            if (in_array($actSub, ['создать', 'add', 'привязать'], true)) {
                $code = sanitizeRefCode((string)($parts[1] ?? ''));
                $vkTarget = (int)preg_replace('/\D+/', '', (string)($parts[2] ?? '0'));
                $rate = isset($parts[3]) ? max(0, (int)$parts[3]) : DEFAULT_PARTNER_REWARD_RUB;
                if ($code === '' || $vkTarget <= 0) {
                    sendNewMessage($peerId, "⚠️ Формат: !партнер создать <код> <vk_id> [ставка_руб]\nПример: !партнер создать ivan_crmp 123456789 35");
                    exit('ok');
                }
                $uName = getVkUserName($vkTarget);
                updateDb(function (array &$s) use ($code, $vkTarget, $uName, $rate): void {
                    $cur = $s['partners'][$code] ?? [
                        'code'         => $code,
                        'clicks'       => 0,
                        'orders_total' => 0,
                        'orders_done'  => 0,
                        'balance_rub'  => 0,
                        'free_points'  => 0,
                        'created_at'   => time(),
                    ];
                    $cur['owner_vk_id'] = $vkTarget;
                    $cur['owner_name']  = $uName;
                    $cur['reward_rub']  = $rate;
                    $s['partners'][$code] = $cur;
                });
                $link = buildPartnerRefUrl($code);
                sendNewMessage($peerId, "✅ Партнёр {$code} привязан к [id{$vkTarget}|{$uName}] (ставка: {$rate}₽/заказ).\n🔗 Ссылка: {$link}");
                exit('ok');
            }

            if (in_array($actSub, ['ставка', 'rate'], true)) {
                $code = sanitizeRefCode((string)($parts[1] ?? ''));
                $rate = max(0, (int)($parts[2] ?? -1));
                if ($code === '' || !isset($parts[2])) {
                    sendNewMessage($peerId, "⚠️ Формат: !партнер ставка <код> <руб>");
                    exit('ok');
                }
                $s = loadDb();
                if (!isset($s['partners'][$code])) {
                    sendNewMessage($peerId, "⚠️ Партнёр «{$code}» не найден.");
                    exit('ok');
                }
                updateDb(function (array &$st) use ($code, $rate): void {
                    $st['partners'][$code]['reward_rub'] = $rate;
                });
                sendNewMessage($peerId, "✅ Ставка партнёра {$code} изменена на {$rate} руб. за закрытый заказ.");
                exit('ok');
            }

            if (in_array($actSub, ['выплата', 'payout', 'сброс'], true)) {
                $code = sanitizeRefCode((string)($parts[1] ?? ''));
                $amount = isset($parts[2]) ? max(0, (int)$parts[2]) : 0;
                $s = loadDb();
                if ($code === '' || !isset($s['partners'][$code])) {
                    sendNewMessage($peerId, "⚠️ Партнёр «{$code}» не найден.");
                    exit('ok');
                }
                $paid = 0;
                $newBal = 0;
                $ownerVk = 0;
                updateDb(function (array &$st) use ($code, $amount, &$paid, &$newBal, &$ownerVk): void {
                    $curBal = (int)($st['partners'][$code]['balance_rub'] ?? 0);
                    $paid = ($amount > 0) ? min($curBal, $amount) : $curBal;
                    $newBal = max(0, $curBal - $paid);
                    $st['partners'][$code]['balance_rub'] = $newBal;
                    $ownerVk = (int)($st['partners'][$code]['owner_vk_id'] ?? 0);
                });
                if ($ownerVk > 0 && $paid > 0) {
                    sendNewMessage($ownerVk, "💸 Выплата по партнёрской программе LUMINA ({$code}): списано {$paid} руб. Остаток на балансе: {$newBal} руб.");
                }
                sendNewMessage($peerId, "✅ Выплата для {$code} зафиксирована (-{$paid}₽). Остаток баланса: {$newBal}₽.");
                exit('ok');
            }

            sendNewMessage($peerId, "⚠️ Команды партнёров:\n• !партнеры\n• !партнер создать <код> <vk_id> [ставка_руб]\n• !партнер ставка <код> <руб>\n• !партнер выплата <код> [сумма]");
            exit('ok');

        case 'рассылка':
        case 'broadcast':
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
            sendNewMessage($peerId, "⚠️ Использование:\n• !рассылка all [текст]\n• !рассылка сейчас / услуги / медиа\n• !рассылка вкл / выкл");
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
                sendNewMessage($peerId, "☀️ Тихие часы выключены — рассылка и авто-дожим работают 24/7.");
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
                sendNewMessage($peerId, "🛡 Антиспам неактивных чатов ВКЛЮЧЁН.");
                exit('ok');
            }
            if (in_array($sub, ['выкл', 'off', '0'], true)) {
                updateDb(function (array &$s): void { $s['skip_inactive_chats'] = false; });
                sendNewMessage($peerId, "📢 Антиспам неактивных чатов ВЫКЛЮЧЕН.");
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
                $refTag = !empty($o['ref_partner_code']) ? " [ref:{$o['ref_partner_code']}]" : '';
                $lines[] = "{$ic} #{$o['id']} {$o['service_emoji']} {$o['service_title']}{$refTag} — [id{$o['user_id']}|{$o['user_name']}]";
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

// 4.5. ЛС СООБЩЕСТВА: Магазин, Отзывы, Кабинет медиа, Описать свой заказ и Авто-реф
$payloadCmd = '';
if (!empty($msg['payload'])) {
    $pl = json_decode((string)$msg['payload'], true);
    if (is_array($pl)) {
        $payloadCmd = (string)($pl['cmd'] ?? $pl['command'] ?? '');
    }
}

// Витрина отзывов (доступна любому клиенту по кнопке или слову «Отзывы»)
if (
    $payloadCmd === 'reviews'
    || preg_match('/^(?:⭐\s*)?(отзывы|reviews|!отзывы)$/iu', $cleanText)
) {
    clearUserSession($fromId);
    showReviewsShowcase($fromId);
    exit('ok');
}

// Кабинет медиа-партнёра
if (
    $payloadCmd === 'partner_cabinet'
    || preg_match('/^(?:🎬\s*)?(медиа|кабинет\s+медиа|партнерка|партнёрка|рефка|моя\s+ссылка|!реф)$/iu', $cleanText)
) {
    clearUserSession($fromId);
    showPartnerCabinet($fromId);
    exit('ok');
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

    if ($step === 'wait_review_text') {
        $oid   = (int)($sess['order_id'] ?? 0);
        $stars = max(1, min(5, (int)($sess['stars'] ?? 5)));
        submitCustomerReview($fromId, $oid, $stars, $cleanText, $uiCmid > 0 ? $uiCmid : null);
        exit('ok');
    }

    if ($step === 'wait_partner_code') {
        $desiredCode = sanitizeRefCode($cleanText);
        if ($desiredCode === '' || $desiredCode === 'media_post') {
            sendNewMessage($peerId, "⚠️ Некорректный код. Введите от 2 до 24 символов (буквы, цифры, _ или -), без пробелов:");
            exit('ok');
        }
        $dbSnap = loadDb();
        if (isset($dbSnap['partners'][$desiredCode]) && (int)($dbSnap['partners'][$desiredCode]['owner_vk_id'] ?? 0) > 0 && (int)$dbSnap['partners'][$desiredCode]['owner_vk_id'] !== $fromId) {
            sendNewMessage($peerId, "⚠️ Код «{$desiredCode}» уже занят другим партнёром. Придумайте другой:");
            exit('ok');
        }

        $uName = getVkUserName($fromId);
        updateDb(function (array &$st) use ($desiredCode, $fromId, $uName): void {
            $cur = $st['partners'][$desiredCode] ?? [
                'code'         => $desiredCode,
                'reward_rub'   => DEFAULT_PARTNER_REWARD_RUB,
                'clicks'       => 0,
                'orders_total' => 0,
                'orders_done'  => 0,
                'balance_rub'  => 0,
                'free_points'  => 0,
                'created_at'   => time(),
            ];
            $cur['owner_vk_id'] = $fromId;
            $cur['owner_name']  = $uName;
            $st['partners'][$desiredCode] = $cur;
            unset($st['sessions'][(string)$fromId]);
        });

        showPartnerCabinet($fromId, $uiCmid > 0 ? $uiCmid : null);
        exit('ok');
    }

    if ($step === 'wait_custom_desc') {
        $boundCode = getBoundUserRefCode($fromId);
        if ($boundCode !== '') {
            finalizeAndSubmitOrder($fromId, 'custom', $boundCode, $uiCmid > 0 ? $uiCmid : null, $cleanText);
            exit('ok');
        }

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

    if ($step === 'wait_referral') {
        $serviceKey = (string)($sess['service_key'] ?? '');
        $customDesc = (string)($sess['custom_desc'] ?? '');
        finalizeAndSubmitOrder($fromId, $serviceKey, $cleanText, $uiCmid > 0 ? $uiCmid : null, $customDesc);
        exit('ok');
    }
}

// Если пользователь впервые зашёл по ?ref= и прислал приветствие — сразу открываем магазин
if ($justBoundRef !== null) {
    sendNewMessage($peerId, "👋 Добро пожаловать в LUMINA!", getBottomMenuKeyboard());
    showCatalogUi($peerId);
    exit('ok');
}

// Если у клиента есть открытая заявка (new / in_progress) и он прислал данные/уточнение в ЛС — пересылаем в чат заявок!
$dbSnap = loadDb();
$activeOrder = findLatestActiveOrderForUser($fromId, $dbSnap);
if (is_array($activeOrder) && $cleanText !== '') {
    $staffPeerId = getTargetOrderChatPeerId($dbSnap);
    $relayText = "💬 Ответ клиента по заявке #{$activeOrder['id']} ({$activeOrder['service_emoji']} {$activeOrder['service_title']})\n"
               . "👤 [id{$fromId}|{$activeOrder['user_name']}]:\n\n"
               . $cleanText;

    if ($staffPeerId > 0) {
        $staffCmid = (int)($activeOrder['staff_cmid'] ?? 0);
        if ($staffCmid > 0) {
            replyToMessage($staffPeerId, $staffCmid, $relayText);
        } else {
            sendNewMessage($staffPeerId, $relayText);
        }
    } else {
        foreach (BOT_OWNER_IDS as $ownId) {
            sendNewMessage($ownId, $relayText);
        }
    }

    sendNewMessage($peerId, "📩 Сообщение передано исполнителю по заявке #{$activeOrder['id']}!");
    exit('ok');
}

// Если клиент просто написал в ЛС без открытой заявки — запускаем воронку дожима и подсказываем магазин
recordShopVisit($fromId, '', false);
sendNewMessage(
    $peerId,
    "Чтобы выбрать услугу, посмотреть отзывы или открыть кабинет медиа-партнёра, воспользуйтесь кнопками ниже 👇",
    getBottomMenuKeyboard()
);

exit('ok');
