<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storage.php';

file_put_contents('php://stderr', "[LUMINA WORKER] Started (interval=" . DEFAULT_BROADCAST_INTERVAL_SEC . "s / 30 min queue: Services <-> Media)." . PHP_EOL);

while (true) {
    @file_put_contents('/tmp/worker_hb.txt', (string)time());

    try {
        $state = loadDb();
        if (!empty($state['broadcast_enabled']) && !empty($state['chats'])) {
            $interval = max(60, (int)($state['broadcast_interval_sec'] ?? DEFAULT_BROADCAST_INTERVAL_SEC));
            $lastSent = (int)($state['last_broadcast_at'] ?? 0);
            $quiet    = (string)($state['quiet_hours'] ?? '');
            $now      = time();

            if (!isQuietHoursNow($quiet)) {
                if ($lastSent === 0) {
                    if ((string)(getenv('BROADCAST_ON_START') ?: '1') === '1') {
                        runBroadcast(false, 'auto');
                    } else {
                        updateDb(function (array &$s) use ($now): void {
                            if ((int)($s['last_broadcast_at'] ?? 0) === 0) {
                                $s['last_broadcast_at'] = $now;
                            }
                        });
                    }
                } elseif (($now - $lastSent) >= $interval) {
                    runBroadcast(false, 'auto');
                }
            }
        }
    } catch (Throwable $e) {
        file_put_contents('php://stderr', "[LUMINA WORKER ERR] " . $e->getMessage() . PHP_EOL);
    }

    sleep(15);
}
