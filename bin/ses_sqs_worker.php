<?php
/**
 * Raptor CRM - AWS SES / SNS / SQS Event Queue Consumer (CLI)
 *
 * Polls an Amazon SQS queue containing SES Event Publishing messages
 * (via AWS CLI on EC2 IAM Role when configured) and processes every event through
 * SesEventService::processSqsMessageBody().
 *
 * Usage:
 *   php bin/ses_sqs_worker.php --queue-url=https://sqs.us-east-1.amazonaws.com/ACCOUNT/raptor-ses-events --once
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.\n");
}

require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/core/Database.php';
require_once __DIR__ . '/../app/core/Model.php';
require_once __DIR__ . '/../app/models/CampaignSuppression.php';
require_once __DIR__ . '/../app/models/CampaignDomain.php';
require_once __DIR__ . '/../app/services/EmailRouterService.php';
require_once __DIR__ . '/../app/services/WebhookProcessorService.php';
require_once __DIR__ . '/../app/services/SesEventService.php';

$options = getopt('', ['queue-url:', 'region:', 'once', 'help']);
if (isset($options['help'])) {
    echo "Raptor SES SQS Consumer\n";
    echo "  --queue-url=URL   SQS Queue URL (or set SES_SQS_QUEUE_URL env var)\n";
    echo "  --region=REGION   AWS Region (default: us-east-1)\n";
    echo "  --once            Poll once and exit cleanly\n";
    exit(0);
}

$queueUrl = trim((string)($options['queue-url'] ?? ($_ENV['SES_SQS_QUEUE_URL'] ?? getenv('SES_SQS_QUEUE_URL') ?: '')));
$region   = trim((string)($options['region'] ?? ($_ENV['AWS_REGION'] ?? 'us-east-1')));

if ($queueUrl === '' || !preg_match('/^https:\/\/sqs\.[a-z0-9-]+\.amazonaws\.com\/\d+\/[A-Za-z0-9._-]+$/', $queueUrl)) {
    echo "SQS queue URL not configured or invalid. Skipping SQS poll.\n";
    exit(0);
}

$cmd = sprintf(
    'aws sqs receive-message --queue-url %s --region %s --max-number-of-messages 10 --wait-time-seconds 5 --output json',
    escapeshellarg($queueUrl),
    escapeshellarg($region)
);
$rawOut = @shell_exec($cmd);
$data = is_string($rawOut) ? (json_decode($rawOut, true) ?: []) : [];
$messages = $data['Messages'] ?? [];

$processed = 0;
foreach ($messages as $msg) {
    $body = (string)($msg['Body'] ?? '');
    $receiptHandle = (string)($msg['ReceiptHandle'] ?? '');
    $res = SesEventService::processSqsMessageBody($body);
    if (!empty($res['success']) && $receiptHandle !== '') {
        $delCmd = sprintf(
            'aws sqs delete-message --queue-url %s --region %s --receipt-handle %s',
            escapeshellarg($queueUrl),
            escapeshellarg($region),
            escapeshellarg($receiptHandle)
        );
        @shell_exec($delCmd);
        $processed++;
    }
}

echo "[" . date('Y-m-d H:i:s') . "] SQS SES poll complete. Processed {$processed} message(s).\n";
exit(0);
