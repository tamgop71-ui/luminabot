<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function dbFilePath(): string {
    return DATA_DIR . '/state.json';
}

function getDefaultDbState(): array {
    $chats = [];
    $envPeers = trim((string)(getenv('TARGET_PEERS') ?: ''));
    if ($envPeers !== '') {
        foreach (preg_split('/[\s,;]+/', $envPeers) as $raw) {
            if ($raw === '' || !ctype_digit($raw)) continue;
            $pid = (int)$raw;
            if ($pid > 0 && $pid < 2000000000) $pid += 2000000000;
            if ($pid > 2000000000 && $pid !== ORDER_CHAT_PEER_ID) {
                $chats[(string)$pid] = [
                    'enabled'      => true,
                    'added_at'     => time(),
                    'last_user_at' => time(),
                ];
            }
        }
    }

    return [
        // Магазин, заказы и подписки 24/7
        'order_chat_peer_id'     => ORDER_CHAT_PEER_ID,
        'next_order_id'          => 1,
        'sessions'               => [],
        'orders'                 => [],
        'subscriptions'          => [], // user_id => ['user_id', 'user_name', 'plan', 'price_rub', 'started_at', 'expires_at', 'reminded']
        'payment_details'        => DEFAULT_PAYMENT_DETAILS,

        // Партнёрская программа (?ref=) для медиа
        'partners'               => [],
        'user_refs'              => [],

        // Мягкий авто-дожим брошенных просмотров магазина
        'nudge_enabled'          => true,
        'nudge_delay_sec'        => DEFAULT_NUDGE_DELAY_SEC,
        'shop_funnels'           => [],

        // Авторассылка по очереди (0 = услуги, 1 = набор медиа) каждые 30 мин
        'broadcast_enabled'      => true,
        'broadcast_interval_sec' => DEFAULT_BROADCAST_INTERVAL_SEC,
        'broadcast_index'        => 0,
        'last_broadcast_at'      => 0,
        'skip_inactive_chats'    => false,
        'trigger_cooldown_sec'   => DEFAULT_TRIGGER_COOLDOWN_SEC,
        'quiet_hours'            => '',
        'promo_text'             => DEFAULT_PROMO_TEXT,
        'media_text'             => DEFAULT_MEDIA_TEXT,
        'triggers'               => DEFAULT_TRIGGERS,
        'chats'                  => $chats,
        'stats'                  => [
            'broadcasts_sent' => 0,
            'triggers_fired'  => 0,
            'nudges_sent'     => 0,
        ],
    ];
}

function loadDb(): array {
    $f = dbFilePath();
    if (!is_file($f)) {
        $def = getDefaultDbState();
        saveDb($def);
        return $def;
    }
    $raw = @file_get_contents($f);
    $dec = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($dec)) {
        return getDefaultDbState();
    }
    return array_merge(getDefaultDbState(), $dec);
}

function saveDb(array $state): void {
    $f = dbFilePath();
    $tmp = $f . '.' . getmypid() . '.tmp';
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, $f);
    }
}

function updateDb(callable $mutator): array {
    $lock = DATA_DIR . '/state.lock';
    $fp = @fopen($lock, 'c+');
    if ($fp) @flock($fp, LOCK_EX);

    $db = loadDb();
    $res = $mutator($db);
    if (is_array($res)) {
        $db = $res;
    }
    saveDb($db);

    if ($fp) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
    return $db;
}

function getTargetOrderChatPeerId(?array $db = null): int {
    $db = $db ?? loadDb();
    $saved = (int)($db['order_chat_peer_id'] ?? 0);
    if ($saved > 0) return $saved;
    return ORDER_CHAT_PEER_ID;
}

function getUserSession(int $vkId): ?array {
    $db = loadDb();
    $s = $db['sessions'][(string)$vkId] ?? null;
    if (!is_array($s)) return null;
    if ((time() - (int)($s['updated_at'] ?? 0)) > 7200) {
        clearUserSession($vkId);
        return null;
    }
    return $s;
}

function setUserSession(int $vkId, array $data): void {
    $data['updated_at'] = time();
    updateDb(function (array &$db) use ($vkId, $data): void {
        $db['sessions'][(string)$vkId] = $data;
    });
}

function clearUserSession(int $vkId): void {
    updateDb(function (array &$db) use ($vkId): void {
        unset($db['sessions'][(string)$vkId]);
    });
}

/**
 * Поиск последней незакрытой заявки клиента (для авто-пересылки его ответов в беседу персонала)
 */
function findLatestActiveOrderForUser(int $userId, ?array $db = null): ?array {
    $db = $db ?? loadDb();
    $latest = null;
    foreach (($db['orders'] ?? []) as $o) {
        if (!is_array($o)) continue;
        if ((int)($o['user_id'] ?? 0) !== $userId) continue;
        if (!in_array((string)($o['status'] ?? ''), ['new', 'in_progress'], true)) continue;
        if ($latest === null || (int)$o['id'] > (int)$latest['id']) {
            $latest = $o;
        }
    }
    return $latest;
}

// ==========================================================
// ЕЖЕМЕСЯЧНАЯ ПОДПИСКА «ТЕХ. ПОДДЕРЖКА ФОРУМА 24/7»
// ==========================================================

function activateSupportSubscription(int $userId, string $userName, int $days = 30, int $priceRub = 290): array {
    $sub = null;
    updateDb(function (array &$db) use ($userId, $userName, $days, $priceRub, &$sub): void {
        $k = (string)$userId;
        $now = time();
        $cur = $db['subscriptions'][$k] ?? null;
        $baseTs = (is_array($cur) && (int)($cur['expires_at'] ?? 0) > $now) ? (int)$cur['expires_at'] : $now;

        $sub = [
            'user_id'    => $userId,
            'user_name'  => $userName,
            'plan'       => 'Тех. поддержка форума 24/7',
            'price_rub'  => $priceRub,
            'started_at' => is_array($cur) ? (int)($cur['started_at'] ?? $now) : $now,
            'expires_at' => $baseTs + ($days * 86400),
            'reminded'   => false,
        ];
        $db['subscriptions'][$k] = $sub;
    });
    return $sub ?? [];
}

function processSubscriptionReminders(): void {
    $state = loadDb();
    $subs = $state['subscriptions'] ?? [];
    if (empty($subs)) return;
    if (isQuietHoursNow((string)($state['quiet_hours'] ?? ''))) return;

    $now = time();
    $toRemind = [];
    foreach ($subs as $k => $sub) {
        if (!is_array($sub) || !empty($sub['reminded'])) continue;
        $exp = (int)($sub['expires_at'] ?? 0);
        // Напоминаем за 3 дня (259200 сек) до окончания 30-дневного периода
        if ($exp > $now && ($exp - $now) <= 259200) {
            $toRemind[$k] = $sub;
        }
    }

    if (empty($toRemind)) return;

    foreach ($toRemind as $k => $sub) {
        $uid = (int)($sub['user_id'] ?? $k);
        $expStr = date('d.m.Y', (int)$sub['expires_at']);
        $kb = makeInlineKeyboard([
            [['label' => '🛡 Продлить подписку 24/7', 'payload' => ['act' => 'order_start', 'key' => 'support_sub'], 'color' => 'positive']],
        ]);
        sendNewMessage(
            $uid,
            "🛡 Напоминание о подписке «Тех. поддержка форума 24/7»\n\n"
            . "Срок действия вашего тарифа сопровождения подходит к концу ({$expStr}).\n"
            . "Чтобы резервные копии, установка плагинов и помощь 24/7 продолжались без пауз, продлите подписку в 1 клик 👇",
            $kb
        );
        updateDb(function (array &$db) use ($k): void {
            if (isset($db['subscriptions'][$k])) {
                $db['subscriptions'][$k]['reminded'] = true;
            }
        });
        usleep(120000);
    }
}

// ==========================================================
// ПАРТНЁРСКАЯ ПРОГРАММА (?ref=) ДЛЯ МЕДИА
// ==========================================================

function bindUserReferralCode(int $userId, string $rawRef, string $refSource = ''): ?string {
    $code = sanitizeRefCode($rawRef);
    if ($userId <= 0 || $code === '' || $code === 'media_post') {
        return null;
    }

    $boundCode = null;
    updateDb(function (array &$db) use ($userId, $code, $refSource, &$boundCode): void {
        $uKey = (string)$userId;
        if (!empty($db['user_refs'][$uKey]['code'])) {
            $boundCode = (string)$db['user_refs'][$uKey]['code'];
            return;
        }

        if (!empty($db['partners'][$code]) && (int)($db['partners'][$code]['owner_vk_id'] ?? 0) === $userId) {
            return;
        }

        if (!isset($db['partners'][$code])) {
            $db['partners'][$code] = [
                'code'         => $code,
                'owner_vk_id'  => 0,
                'owner_name'   => '',
                'reward_rub'   => DEFAULT_PARTNER_REWARD_RUB,
                'clicks'       => 0,
                'orders_total' => 0,
                'orders_done'  => 0,
                'balance_rub'  => 0,
                'free_points'  => 0,
                'created_at'   => time(),
            ];
        }

        $db['partners'][$code]['clicks'] = (int)($db['partners'][$code]['clicks'] ?? 0) + 1;
        $db['user_refs'][$uKey] = [
            'code'     => $code,
            'bound_at' => time(),
            'source'   => $refSource,
        ];
        $boundCode = $code;
    });

    if ($boundCode !== null) {
        file_put_contents('php://stderr', "[REF BOUND] user={$userId} code={$boundCode}" . PHP_EOL);
    }
    return $boundCode;
}

function getBoundUserRefCode(int $userId, ?array $db = null): string {
    $db = $db ?? loadDb();
    return (string)($db['user_refs'][(string)$userId]['code'] ?? '');
}

function findPartnerByVkId(int $vkId, ?array $db = null): ?array {
    $db = $db ?? loadDb();
    foreach (($db['partners'] ?? []) as $p) {
        if (is_array($p) && (int)($p['owner_vk_id'] ?? 0) === $vkId) {
            return $p;
        }
    }
    return null;
}

function rewardPartnerForCompletedOrder(string $partnerCode, array $order): ?array {
    $code = sanitizeRefCode($partnerCode);
    if ($code === '') return null;

    $result = null;
    updateDb(function (array &$db) use ($code, &$result): void {
        if (!isset($db['partners'][$code])) {
            $db['partners'][$code] = [
                'code'         => $code,
                'owner_vk_id'  => 0,
                'owner_name'   => '',
                'reward_rub'   => DEFAULT_PARTNER_REWARD_RUB,
                'clicks'       => 0,
                'orders_total' => 1,
                'orders_done'  => 0,
                'balance_rub'  => 0,
                'free_points'  => 0,
                'created_at'   => time(),
            ];
        }

        $rewardRub = max(0, (int)($db['partners'][$code]['reward_rub'] ?? DEFAULT_PARTNER_REWARD_RUB));
        $db['partners'][$code]['orders_done'] = (int)($db['partners'][$code]['orders_done'] ?? 0) + 1;
        $db['partners'][$code]['balance_rub'] = (int)($db['partners'][$code]['balance_rub'] ?? 0) + $rewardRub;
        $db['partners'][$code]['free_points'] = (int)($db['partners'][$code]['free_points'] ?? 0) + 1;

        $result = [
            'partner'    => $db['partners'][$code],
            'reward_rub' => $rewardRub,
        ];
    });

    if (is_array($result)) {
        $p = $result['partner'];
        $ownerVk = (int)($p['owner_vk_id'] ?? 0);
        if ($ownerVk > 0) {
            $freeLeft = max(0, 3 - ((int)$p['free_points'] % 3));
            $freeNote = ($freeLeft === 3 && (int)$p['free_points'] > 0)
                ? "🎁 Доступна 1 бесплатная услуга (настройка / роли / стиль)!"
                : "🎁 До бесплатной услуги осталось заказов: {$freeLeft}";

            sendNewMessage(
                $ownerVk,
                "💸 Бонус по вашей реф-ссылке ({$code})!\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "✅ Закрыт заказ #{$order['id']} ({$order['service_emoji']} {$order['service_title']})\n"
                . "➕ Начислено: +{$result['reward_rub']} руб. и +1 балл\n"
                . "💰 Текущий баланс: {$p['balance_rub']} руб. | Баллов: {$p['free_points']}\n"
                . "{$freeNote}"
            );
        }
    }

    return $result;
}

// ==========================================================
// ИСПРАВЛЕННЫЙ МЯГКИЙ АВТО-ДОЖИМ (БРОШЕННЫЕ ПРОСМОТРЫ МАГАЗИНА)
// ==========================================================

/**
 * Фиксирует заход пользователя в магазин / просмотр услуги.
 * При новом открытии витрины сбрасывает nudged=false и ordered=false,
 * чтобы повторный визит (в том числе при тесте!) корректно ставился в очередь дожима.
 */
function recordShopVisit(int $userId, string $serviceTitle = '', bool $resetCycle = false): void {
    if ($userId <= 0 || $userId > 2000000000) return;

    updateDb(function (array &$db) use ($userId, $serviceTitle, $resetCycle): void {
        $k = (string)$userId;
        $now = time();
        $cur = $db['shop_funnels'][$k] ?? null;

        if (!is_array($cur) || $resetCycle) {
            $db['shop_funnels'][$k] = [
                'user_id'            => $userId,
                'opened_at'          => $now,
                'last_activity_at'   => $now,
                'last_service_title' => $serviceTitle !== '' ? $serviceTitle : (is_array($cur) ? (string)($cur['last_service_title'] ?? '') : ''),
                'ordered'            => false,
                'nudged'             => false,
            ];
            return;
        }

        // Если дожим уже был отправлен ранее, а пользователь вернулся в магазин — запускаем новый цикл
        if (!empty($cur['nudged'])) {
            $db['shop_funnels'][$k]['nudged'] = false;
        }

        $db['shop_funnels'][$k]['last_activity_at'] = $now;
        $db['shop_funnels'][$k]['ordered'] = false;
        if ($serviceTitle !== '') {
            $db['shop_funnels'][$k]['last_service_title'] = $serviceTitle;
        }
    });
}

function markShopOrdered(int $userId): void {
    if ($userId <= 0) return;
    updateDb(function (array &$db) use ($userId): void {
        $k = (string)$userId;
        if (isset($db['shop_funnels'][$k])) {
            $db['shop_funnels'][$k]['ordered'] = true;
            $db['shop_funnels'][$k]['last_activity_at'] = time();
        }
    });
}

function buildNudgeMessageText(string $lastService = ''): string {
    $catHint = ($lastService !== '')
        ? "Вы недавно заглядывали в раздел «{$lastService}» в нашем магазине LUMINA 👋\n\n"
        : "Вы недавно заглядывали в магазин LUMINA 👋\n\n";

    return $catHint
         . "Если остались вопросы или не уверены, что именно выбрать — просто напишите сюда! Подскажем оптимальный вариант под ваш движок (XenForo, IPS и др.) и заранее рассчитаем точную стоимость вашей задачи.\n\n"
         . "Можете описать задачу своими словами кнопкой ниже 👇";
}

function getNudgeKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['label' => '✍️ Описать задачу / узнать цену', 'payload' => ['act' => 'custom_order'], 'color' => 'positive'],
        ],
        [
            ['label' => '🛒 Открыть магазин', 'payload' => ['act' => 'catalog'], 'color' => 'primary'],
        ],
    ]);
}

function processShopNudges(): int {
    $state = loadDb();
    if (empty($state['nudge_enabled'])) {
        return 0;
    }
    if (isQuietHoursNow((string)($state['quiet_hours'] ?? ''))) {
        return 0;
    }

    $delay = max(60, (int)($state['nudge_delay_sec'] ?? DEFAULT_NUDGE_DELAY_SEC));
    $now   = time();
    $due   = [];

    foreach (($state['shop_funnels'] ?? []) as $uKey => $f) {
        if (!is_array($f)) continue;
        if (!empty($f['ordered']) || !empty($f['nudged'])) continue;
        $lastAct = (int)($f['last_activity_at'] ?? 0);
        // Отправляем, если прошло >= delay секунд (и не старше 48 часов)
        if ($lastAct > 0 && ($now - $lastAct) >= $delay && ($now - $lastAct) <= 172800) {
            $due[$uKey] = $f;
        }
    }

    if (empty($due)) {
        return 0;
    }

    $sentCount = 0;
    $processedKeys = [];

    foreach ($due as $uKey => $f) {
        $uid = (int)($f['user_id'] ?? $uKey);
        if ($uid <= 0 || $uid > 2000000000) {
            $processedKeys[] = $uKey;
            continue;
        }
        $lastSrv = (string)($f['last_service_title'] ?? '');
        $res = sendNewMessage($uid, buildNudgeMessageText($lastSrv), getNudgeKeyboard());
        $raw = $res['raw'] ?? [];
        if (empty($raw['error'])) {
            $sentCount++;
            file_put_contents('php://stderr', "[NUDGE OK] Sent follow-up to uid={$uid} (service=\"{$lastSrv}\")" . PHP_EOL);
        } else {
            file_put_contents('php://stderr', "[NUDGE ERR] uid={$uid} code=" . ($raw['error']['error_code'] ?? 0) . " msg=" . ($raw['error']['error_msg'] ?? '') . PHP_EOL);
        }
        $processedKeys[] = $uKey;
        usleep(120000);
    }

    updateDb(function (array &$db) use ($processedKeys, $sentCount): void {
        foreach ($processedKeys as $pk) {
            if (isset($db['shop_funnels'][$pk])) {
                $db['shop_funnels'][$pk]['nudged'] = true;
                $db['shop_funnels'][$pk]['nudged_at'] = time();
            }
        }
        $db['stats']['nudges_sent'] = (int)($db['stats']['nudges_sent'] ?? 0) + $sentCount;
    });

    return $sentCount;
}

// ==========================================================
// БЕСЕДЫ, ТРИГГЕРЫ И ОЧЕРЕДЬ РАССЫЛКИ
// ==========================================================

function registerChatIfNew(int $peerId, bool $userSpoke = false): void {
    if ($peerId <= 2000000000) return;
    $state = loadDb();
    $key = (string)$peerId;

    if (!isset($state['chats'][$key])) {
        $isStaffChat = (getTargetOrderChatPeerId($state) === $peerId);
        updateDb(function (array &$s) use ($key, $isStaffChat): void {
            if (!isset($s['chats'][$key])) {
                $s['chats'][$key] = [
                    'enabled'      => !$isStaffChat,
                    'added_at'     => time(),
                    'last_user_at' => time(),
                ];
            }
        });
        return;
    }

    if ($userSpoke) {
        $lastAct = (int)($state['chats'][$key]['last_user_at'] ?? 0);
        if ((time() - $lastAct) > 60) {
            updateDb(function (array &$s) use ($key): void {
                if (isset($s['chats'][$key])) {
                    $s['chats'][$key]['last_user_at'] = time();
                }
            });
        }
    }
}

function removeChatFromState(int $peerId): void {
    if ($peerId <= 2000000000) return;
    $key = (string)$peerId;
    updateDb(function (array &$s) use ($key): void {
        unset($s['chats'][$key]);
    });
}

function normalizeTextForTrigger(string $text): string {
    $t = mb_strtolower($text);
    $t = str_replace('ё', 'е', $t);
    $t = (string)preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $t);
    $t = (string)preg_replace('/\s+/u', ' ', $t);
    return trim($t);
}

function matchTriggerPhrase(string $text, array $triggers): ?string {
    $norm = normalizeTextForTrigger($text);
    if ($norm === '') return null;
    $padded = ' ' . $norm . ' ';

    foreach ($triggers as $rawTrg) {
        $trg = normalizeTextForTrigger((string)$rawTrg);
        if ($trg === '') continue;

        if (!str_contains($trg, ' ')) {
            if (preg_match('/(?:^|\s)' . preg_quote($trg, '/') . '/u', $norm)) {
                return (string)$rawTrg;
            }
        } else {
            if (str_contains($padded, ' ' . $trg . ' ') || str_contains($norm, $trg)) {
                return (string)$rawTrg;
            }
        }
    }
    return null;
}

function isTriggerOnCooldown(int $peerId, int $cooldownSec): bool {
    $f = "/tmp/lumina_cd_{$peerId}.txt";
    if (!is_file($f)) return false;
    $last = (int)@file_get_contents($f);
    return (time() - $last) < $cooldownSec;
}

function markTriggerCooldown(int $peerId): void {
    @file_put_contents("/tmp/lumina_cd_{$peerId}.txt", (string)time());
}

function isQuietHoursNow(string $range): bool {
    $range = trim($range);
    if (!preg_match('/^(\d{1,2})\s*-\s*(\d{1,2})$/', $range, $m)) {
        return false;
    }
    $startH = (int)$m[1];
    $endH   = (int)$m[2];
    if ($startH < 0 || $startH > 23 || $endH < 0 || $endH > 23 || $startH === $endH) {
        return false;
    }
    $curH = (int)date('G');
    if ($startH < $endH) {
        return ($curH >= $startH && $curH < $endH);
    }
    return ($curH >= $startH || $curH < $endH);
}

function runBroadcast(bool $manual = false, string $mode = 'auto', string $customText = ''): array {
    $state = loadDb();
    $chats = $state['chats'] ?? [];
    $staffPeerId = getTargetOrderChatPeerId($state);
    $lastBroadcastAt = (int)($state['last_broadcast_at'] ?? 0);
    $skipInactive = !empty($state['skip_inactive_chats']);

    $idx = ((int)($state['broadcast_index'] ?? 0)) % 2;
    $postLabel = '';
    $kb = null;
    $advanceQueue = false;

    if ($mode === 'all' && trim($customText) !== '') {
        $textToSend = trim($customText);
        $postLabel  = 'Свой текст (!рассылка all)';
        $kb         = getPromoKeyboard();
    } elseif ($mode === 'media' || ($mode === 'auto' && $idx === 1) || ($mode === 'all' && $idx === 1)) {
        $textToSend   = (string)($state['media_text'] ?? DEFAULT_MEDIA_TEXT);
        $postLabel    = 'Пост №2 (Набор медиа)';
        $kb           = getMediaPromoKeyboard();
        $advanceQueue = ($mode === 'auto' || ($mode === 'all' && trim($customText) === ''));
    } else {
        $textToSend   = (string)($state['promo_text'] ?? DEFAULT_PROMO_TEXT);
        $postLabel    = 'Пост №1 (Услуги LUMINA)';
        $kb           = getPromoKeyboard();
        $advanceQueue = ($mode === 'auto' || ($mode === 'all' && trim($customText) === ''));
    }

    $sent = 0;
    $failed = 0;
    $skipped = 0;
    $disabledPeers = [];

    foreach ($chats as $pidStr => $info) {
        $pid = (int)$pidStr;
        if ($pid <= 2000000000) continue;

        if ($staffPeerId > 0 && $pid === $staffPeerId) {
            continue;
        }

        if ($mode !== 'all' && empty($info['enabled'])) {
            continue;
        }

        if (!$manual && $mode === 'auto' && $skipInactive && $lastBroadcastAt > 0) {
            $lastUserAt = (int)($info['last_user_at'] ?? 0);
            if ($lastUserAt < $lastBroadcastAt) {
                $skipped++;
                continue;
            }
        }

        $res = sendNewMessage($pid, $textToSend, $kb);
        $raw = $res['raw'] ?? [];
        if (empty($raw['error'])) {
            $sent++;
        } else {
            $failed++;
            $code = (int)($raw['error']['error_code'] ?? 0);
            if (in_array($code, [7, 15, 917, 945], true)) {
                $disabledPeers[] = $pidStr;
            }
            file_put_contents('php://stderr', "[BROADCAST ERR] peer={$pid} code={$code} msg=" . ($raw['error']['error_msg'] ?? '') . PHP_EOL);
        }
        usleep(120000);
    }

    updateDb(function (array &$s) use ($sent, $disabledPeers, $advanceQueue, $idx): void {
        $s['last_broadcast_at'] = time();
        $s['stats']['broadcasts_sent'] = (int)($s['stats']['broadcasts_sent'] ?? 0) + $sent;
        if ($advanceQueue) {
            $s['broadcast_index'] = ($idx + 1) % 2;
        }
        foreach ($disabledPeers as $dp) {
            if (isset($s['chats'][$dp])) {
                $s['chats'][$dp]['enabled'] = false;
            }
        }
    });

    file_put_contents('php://stderr', "[BROADCAST] mode={$mode} post=\"{$postLabel}\" sent={$sent} skipped={$skipped} failed={$failed}" . PHP_EOL);
    return [
        'sent'       => $sent,
        'failed'     => $failed,
        'skipped'    => $skipped,
        'disabled'   => count($disabledPeers),
        'post_label' => $postLabel,
    ];
}
