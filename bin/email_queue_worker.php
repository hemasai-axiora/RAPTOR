<?php
/**
 * Raptor CRM - High-Throughput Background Email Queue Worker (CLI)
 * 
 * Process queue items without blocking HTTP requests.
 * Suitable for Crontab (* * * * *) or Supervisor daemon execution.
 * 
 * Usage:
 *   php bin/email_queue_worker.php --once
 *   php bin/email_queue_worker.php --daemon --batch=50 --rate=10 --sleep=3
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.\n");
}

require_once __DIR__ . '/../app/config/config.php';
if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}
require_once __DIR__ . '/../app/core/Database.php';
require_once __DIR__ . '/../app/core/Model.php';

// Load Campaign models and services
require_once __DIR__ . '/../app/models/CampaignBroadcast.php';
require_once __DIR__ . '/../app/models/CampaignTemplate.php';
require_once __DIR__ . '/../app/models/CampaignSuppression.php';
require_once __DIR__ . '/../app/models/CampaignDomain.php';
require_once __DIR__ . '/../app/services/UnsubscribeService.php';
require_once __DIR__ . '/../app/services/WarmupScheduleService.php';
require_once __DIR__ . '/../app/services/TrackingService.php';
require_once __DIR__ . '/../app/services/EmailService.php';
require_once __DIR__ . '/../app/services/MarketingSchedulerService.php';
require_once __DIR__ . '/../app/services/EmailRouterService.php';
require_once __DIR__ . '/../app/services/WebhookProcessorService.php';
require_once __DIR__ . '/../app/services/SesEventService.php';
require_once __DIR__ . '/../app/services/EmailQueueService.php';

// Load Mailers
require_once __DIR__ . '/../app/services/mailers/MailerSendResult.php';
require_once __DIR__ . '/../app/services/mailers/MailerAdapterInterface.php';
require_once __DIR__ . '/../app/services/mailers/SmtpAdapter.php';
require_once __DIR__ . '/../app/services/mailers/SesAdapter.php';
require_once __DIR__ . '/../app/services/mailers/PostmarkAdapter.php';
require_once __DIR__ . '/../app/services/mailers/SendGridAdapter.php';
require_once __DIR__ . '/../app/services/mailers/MailgunAdapter.php';
require_once __DIR__ . '/../app/services/mailers/MockMailerAdapter.php';
require_once __DIR__ . '/../app/services/mailers/MailerFactory.php';

// Parse CLI arguments
$options = getopt('', ['once', 'daemon', 'batch:', 'rate:', 'sleep:', 'channel:', 'concurrency:', 'help']);

if (isset($options['help'])) {
    echo "Raptor CRM Queue Worker\n";
    echo "Options:\n";
    echo "  --once            Process single batch and exit (standard cron mode)\n";
    echo "  --daemon          Run continuously in loop (Supervisor mode)\n";
    echo "  --channel=NAME    Queue channel: all (default), transactional, marketing\n";
    echo "  --batch=N         Items per batch (default: 50)\n";
    echo "  --rate=N          Max emails dispatched per second (default: 5)\n";
    echo "  --concurrency=N   Max parallel domains dispatched per pass (default: 10)\n";
    echo "  --sleep=N         Sleep seconds between empty daemon iterations (default: 3)\n";
    exit(0);
}

$isOnce = isset($options['once']) || !isset($options['daemon']);
$channel = in_array($options['channel'] ?? 'all', ['all', 'transactional', 'marketing'], true) ? $options['channel'] : 'all';
$batchSize = isset($options['batch']) ? max(1, (int)$options['batch']) : 50;
$rateLimit = isset($options['rate']) ? max(1, (int)$options['rate']) : 5;
$concurrency = isset($options['concurrency']) ? max(1, (int)$options['concurrency']) : 10;
$sleepSec = isset($options['sleep']) ? max(1, (int)$options['sleep']) : 3;
$effectiveBatch = min($batchSize, max(1, $concurrency));

$workerId = 'worker_' . getmypid() . '_' . bin2hex(random_bytes(3));
$provider = MailerFactory::getAdapter()->getName();

echo "[" . date('Y-m-d H:i:s') . "] Starting Email Queue Worker [ID: {$workerId}] [Channel: {$channel}] [Provider: {$provider}]\n";
echo "Config: Batch Size: {$effectiveBatch}, Rate Limit: {$rateLimit}/sec, Mode: " . ($isOnce ? 'Once' : 'Daemon') . "\n";

do {
    try {
        if ($channel === 'all' || $channel === 'transactional') {
            $txStats = EmailQueueService::processTransactionalQueue($effectiveBatch, $workerId . '_tx');
            if ($txStats['processed'] > 0) {
                echo sprintf(
                    "[%s] Transactional Queue: Processed: %d, Sent: %d, Failed: %d\n",
                    date('Y-m-d H:i:s'),
                    $txStats['processed'],
                    $txStats['sent'],
                    $txStats['failed']
                );
            }
        }

        if ($channel === 'transactional') {
            if ($isOnce) {
                break;
            }
            sleep($sleepSec);
            continue;
        }

        $stats = EmailQueueService::processBatch($effectiveBatch, $rateLimit, $workerId);

        if ($stats['processed'] > 0 || !empty($stats['throttled'])) {
            $throttleMsg = !empty($stats['wait_seconds']) ? " (120s Pacing: {$stats['wait_seconds']}s remaining)" : "";
            echo sprintf(
                "[%s] Dispatch: Processed: %d, Sent: %d, Failed: %d, Suppressed: %d, Throttled: %d%s\n",
                date('Y-m-d H:i:s'),
                $stats['processed'],
                $stats['sent'],
                $stats['failed'],
                $stats['suppressed'],
                $stats['throttled'],
                $throttleMsg
            );
        }

        gc_collect_cycles();

        if ($isOnce) {
            // If cron landed just seconds before the 120s boundary (e.g. 1..20s remaining),
            // wait cleanly and dispatch on the exact 120s mark instead of waiting another 60s cron tick.
            if (empty($stats['sent']) && !empty($stats['throttled']) && !empty($stats['wait_seconds']) && (int)$stats['wait_seconds'] > 0 && (int)$stats['wait_seconds'] <= 20) {
                $w = (int)$stats['wait_seconds'] + 1;
                echo "[" . date('Y-m-d H:i:s') . "] Pacing boundary: waiting {$w}s for exact 120s slot...\n";
                sleep($w);
                $stats2 = EmailQueueService::processBatch($batchSize, $rateLimit, $workerId);
                if (!empty($stats2['processed']) || !empty($stats2['sent'])) {
                    echo sprintf(
                        "[%s] Dispatch (Boundary Aligned): Processed: %d, Sent: %d, Failed: %d, Suppressed: %d\n",
                        date('Y-m-d H:i:s'),
                        $stats2['processed'],
                        $stats2['sent'],
                        $stats2['failed'],
                        $stats2['suppressed']
                    );
                }
            }
            break;
        }

        // In daemon mode:
        // Wait for the next ready domain interval (adaptive across multi-domain pools, 120s max)
        if ($stats['sent'] > 0) {
            $sleepInterval = 120;
            if (class_exists('MarketingSchedulerService')) {
                $senderTel = MarketingSchedulerService::getSenderPoolTelemetry();
                $telemetry = (count($senderTel) > 1) ? array_values($senderTel) : MarketingSchedulerService::getDomainPacingTelemetry();
                if (count($telemetry) > 1) {
                    $minWait = 120;
                    foreach ($telemetry as $dt) {
                        $minWait = min($minWait, (int)($dt['seconds_until_next'] ?? 120));
                    }
                    $sleepInterval = max($sleepSec, min(120, $minWait));
                }
            }
            echo "[" . date('Y-m-d H:i:s') . "] Pacing: Waiting {$sleepInterval}s before next sender slot...\n";
            sleep($sleepInterval);
        } elseif (!empty($stats['wait_seconds']) && $stats['wait_seconds'] > 0) {
            // Wait remaining seconds of global interval
            $w = min(120, max(1, (int)$stats['wait_seconds']));
            echo "[" . date('Y-m-d H:i:s') . "] Pacing: Waiting {$w}s for global interval slot...\n";
            sleep($w);
        } elseif ($stats['processed'] === 0) {
            // Queue is empty: sleep poll interval
            sleep($sleepSec);
        }
    } catch (Throwable $e) {
        echo "[" . date('Y-m-d H:i:s') . "] WORKER ERROR: " . $e->getMessage() . "\n";
        if ($isOnce) {
            exit(1);
        }
        sleep($sleepSec);
    }
} while (true);

echo "[" . date('Y-m-d H:i:s') . "] Queue Worker finished successfully.\n";
exit(0);

