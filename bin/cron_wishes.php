<?php
/**
 * Prepare automatic festival wishes and send the approved ones that are due. Runs every minute.
 * Usage: php bin/cron_wishes.php
 */
require_once dirname(__DIR__) . '/app/config/config.php';
if (is_file(dirname(__DIR__) . '/vendor/autoload.php')) { require_once dirname(__DIR__) . '/vendor/autoload.php'; }
spl_autoload_register(function (string $class): void {
    foreach (['core', 'models', 'services', 'services/mailers'] as $dir) {
        if (is_file($file = APPROOT . "/{$dir}/{$class}.php")) { require_once $file; return; }
    }
});

$r = (new WishSender())->tick(date('Y-m-d H:i:s'));
echo "Festival wishes: {$r['sent']} sent, {$r['failed']} failed, {$r['prepared']} prepared." . ($r['note'] !== '' ? " {$r['note']}" : '') . "\n";
