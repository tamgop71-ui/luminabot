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
                    'enabled'  => true,
                    'added_at' => time(),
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

        // Авторассылка (каждые 30 мин = 1800 сек) и триггеры
        'broadcast_enabled'      => true,
        'broadcast_interval_sec' => DEFAULT_BROADCAST_INTERVAL_SEC,
        'last_broadcast_at'      => 0,
        'trigger_cooldown_sec'   => DEFAULT_TRIGGER_COOLDOWN_SEC,
        'quiet_hours'            => '', // например "23-08" (пусто = 24/7)
        'promo_text'             => DEFAULT_PROMO_TEXT,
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
// БЕСЕДЫ, ТРИГГЕРЫ И РАССЫЛКА
// ==========================================================

function registerChatIfNew(int $peerId): void {
    if ($peerId <= 2000000000) return;
    $state = loadDb();
    $key = (string)$peerId;
    if (isset($state['chats'][$key])) return;

    // Если это рабочая беседа для приёма заявок — не включаем в ней рекламную рассылку автоматически
    $isStaffChat = (getTargetOrderChatPeerId($state) === $peerId);

    updateDb(function (array &$s) use ($key, $isStaffChat): void {
        if (!isset($s['chats'][$key])) {
            $s['chats'][$key] = [
                'enabled'  => !$isStaffChat,
                'added_at' => time(),
            ];
        }
    });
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

/**
 * Проверка ночного режима (например "23-08" по МСК)
 */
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
 * Рассылка промо-сообщения LUMINA во все активные беседы
 */
function runBroadcast(bool $manual = false): array {
    $state = loadDb();
    $chats = $state['chats'] ?? [];
    $promo = (string)($state['promo_text'] ?? DEFAULT_PROMO_TEXT);
    $kb    = getPromoKeyboard();

    $sent = 0;
    $failed = 0;
    $disabledPeers = [];

    foreach ($chats as $pidStr => $info) {
        if (empty($info['enabled'])) continue;
        $pid = (int)$pidStr;
        if ($pid <= 2000000000) continue;

        $res = sendNewMessage($pid, $promo, $kb);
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

    updateDb(function (array &$s) use ($sent, $disabledPeers): void {
        $s['last_broadcast_at'] = time();
        $s['stats']['broadcasts_sent'] = (int)($s['stats']['broadcasts_sent'] ?? 0) + $sent;
        foreach ($disabledPeers as $dp) {
            if (isset($s['chats'][$dp])) {
                $s['chats'][$dp]['enabled'] = false;
            }
        }
    });

    file_put_contents('php://stderr', "[BROADCAST] manual=" . ($manual ? '1' : '0') . " sent={$sent} failed={$failed}" . PHP_EOL);
    return ['sent' => $sent, 'failed' => $failed, 'disabled' => count($disabledPeers)];
}
