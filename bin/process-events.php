<?php
declare(strict_types=1);

/**
 * Reintenta webhooks fallidos/pendientes y limpia datos viejos. Ejecutar cada minuto por cron:
 *   * * * * * www-data /usr/bin/php /var/www/chat-whatsapp/bin/process-events.php >> /var/www/chat-whatsapp/storage/logs/cron.log 2>&1
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Db;
use Chat\Services\ChatService;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$lock = fopen(ROOT . '/storage/logs/process-events.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // ya hay otra ejecucion en curso
}

$n = (new ChatService())->retryPending();
if ($n > 0) {
    echo gmdate('c') . " reintentados: $n\n";
}

// Mantenimiento liviano (una vez por hora aproximadamente)
if ((int) gmdate('i') === 0) {
    Db::exec("DELETE FROM webhook_events WHERE status IN ('processed','ignored') AND created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY");
    Db::exec('DELETE FROM login_attempts WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
    Db::exec('DELETE FROM sessions WHERE updated_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
    Db::exec('DELETE FROM error_log WHERE created_at < UTC_TIMESTAMP() - INTERVAL 90 DAY');
    Db::exec('DELETE FROM gr_cache WHERE fetched_at < UTC_TIMESTAMP() - INTERVAL 1 DAY'); // cache de Gestion Real
}
