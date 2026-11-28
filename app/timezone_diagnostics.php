<?php
declare(strict_types=1);
/** Read-only diagnostics. No UPDATE/ALTER, no timestamp rewriting. */
function rs8_timezone_diagnostics(): array {
    $zoneName = (string)cfg('timezone', 'Asia/Manila');
    $zone = new DateTimeZone($zoneName);
    $offset = rs8_mysql_timezone_offset();
    $state = one('SELECT NOW() AS db_now, UTC_TIMESTAMP() AS utc_now, @@SESSION.time_zone AS session_zone, @@GLOBAL.time_zone AS global_zone');
    if (!$state) throw new RuntimeException('Unable to read MySQL session clock.');
    $phpNow = new DateTimeImmutable('now', $zone);
    $mysqlPht = new DateTimeImmutable((string)$state['db_now'], $zone);
    $mysqlUtc = new DateTimeImmutable((string)$state['utc_now'], new DateTimeZone('UTC'));
    $clocksMatch = abs($mysqlPht->getTimestamp() - $mysqlUtc->getTimestamp()) <= 2;
    $columns = all("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_DEFAULT, EXTRA
        FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND DATA_TYPE IN ('datetime','timestamp')
        ORDER BY TABLE_NAME, ORDINAL_POSITION");
    $samples = [];
    foreach ($columns as $c) {
        if ($c['COLUMN_NAME'] !== 'created_at' || $c['DATA_TYPE'] !== 'datetime') continue;
        // INFORMATION_SCHEMA provides DB identifiers, but validate before SQL interpolation.
        $table = (string)$c['TABLE_NAME'];
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $table)) continue;
        $last = scalar('SELECT MAX(`created_at`) FROM `' . $table . '`');
        $raw = $last !== null && $last !== false && $last !== '' ? (string)$last : null;
        $whatIfUtc = $raw === null ? null : (new DateTimeImmutable($raw, new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i:s');
        $samples[] = ['table' => $table, 'stored' => $raw, 'if_old_utc' => $whatIfUtc];
    }
    return [
        'zone' => $zoneName,
        'offset' => $offset,
        'php_now' => $phpNow->format('Y-m-d H:i:s'),
        'db_now' => (string)$state['db_now'],
        'utc_now' => (string)$state['utc_now'],
        'session_zone' => (string)$state['session_zone'],
        'global_zone' => (string)$state['global_zone'],
        'pass' => (string)$state['session_zone'] === $offset && $clocksMatch,
        'columns' => $columns,
        'samples' => $samples,
    ];
}
