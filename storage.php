<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function dbFilePath(): string {
    return DATA_DIR . '/orders_state.json';
}

function getDefaultDbState(): array {
    return [
        'order_chat_peer_id' => ORDER_CHAT_PEER_ID,
        'next_order_id'      => 1,
        'sessions'           => [],
        'orders'             => [],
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
    $lock = DATA_DIR . '/orders.lock';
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
