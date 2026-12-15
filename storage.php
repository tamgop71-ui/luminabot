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
        // Магазин и заказы
        'order_chat_peer_id'     => ORDER_CHAT_PEER_ID,
        'next_order_id'          => 1,
        'sessions'               => [],
        'orders'                 => [],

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
        // Обновляем отметку активности участников (не чаще раза в 60 сек, чтобы не дёргать диск)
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

/**
 * Рассылка по беседам:
 * $mode:
 *  - 'auto'    : чередует Пост №1 (услуги) и Пост №2 (набор медиа) каждые 30 минут по активным беседам
 *  - 'services': принудительно отправляет Пост №1 (услуги) в активные беседы
 *  - 'media'   : принудительно отправляет Пост №2 (набор медиа) в активные беседы
 *  - 'all'     : отправляет во ВСЕ беседы (включая выключенные, кроме чата заявок). Если задан $customText — шлёт его!
 */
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

        // Рабочий чат заявок не засоряем рекламной рассылкой
        if ($staffPeerId > 0 && $pid === $staffPeerId) {
            continue;
        }

        // В режиме 'all' игнорируем флаг enabled=false и шлём во ВСЕ беседы!
        if ($mode !== 'all' && empty($info['enabled'])) {
            continue;
        }

        // Антиспам пустых бесед (только для автоматической фоновой рассылки)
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
