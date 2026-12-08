<?php
/**
 * Raptor CRM - Public Webhook Endpoints Controller
 * 
 * Ingests bounce, complaint, and delivery webhooks from Amazon SES,
 * Postmark, SendGrid, and Mailgun.
 * Public endpoint: does NOT require session authentication.
 */

class CampaignWebhooksController extends Controller {

    /**
     * Amazon SES / SNS Notification Handler
     */
    public function ses() {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'POST'));
        if ($method !== '' && $method !== 'POST') {
            http_response_code(405);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
            exit();
        }

        $raw = (string)file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            error_log('[CampaignWebhooksController::ses] Rejected invalid JSON payload (len=' . strlen($raw) . ')');
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
            exit();
        }

        try {
            if (!class_exists('SesEventService')) {
                require_once APPROOT . '/services/SesEventService.php';
            }

            $res = SesEventService::processSnsEnvelope($data, true);
            $code = (int)($res['http_code'] ?? (!empty($res['success']) ? 200 : 400));
            if (empty($res['success'])) {
                error_log('[CampaignWebhooksController::ses] HTTP ' . $code . ' error=' . ($res['error'] ?? 'Forbidden') . ' msgId=' . ($data['MessageId'] ?? 'none'));
            }
            http_response_code($code);
            header('Content-Type: application/json');
            echo json_encode($res);
            exit();
        } catch (Throwable $e) {
            error_log('[CampaignWebhooksController::ses] Unhandled exception: ' . $e->getMessage());
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Internal webhook processing failure']);
            exit();
        }
    }

    /**
     * Postmark Webhook Handler
     */
    public function postmark() {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?: [];
        $recordType = $data['RecordType'] ?? '';

        if ($recordType === 'Bounce') {
            $isHard = in_array((int)($data['TypeCode'] ?? 0), [1, 512, 1024], true);
            WebhookProcessorService::processBounce(
                $data['Email'] ?? '',
                $isHard ? 'hard' : 'soft',
                $data['Description'] ?? 'Postmark bounce',
                null,
                $data
            );
        } elseif ($recordType === 'SpamComplaint') {
            WebhookProcessorService::processComplaint(
                $data['Email'] ?? '',
                'spam_complaint',
                null,
                $data
            );
        } elseif ($recordType === 'Delivery') {
            WebhookProcessorService::processDelivery($data['Recipient'] ?? '', $data['MessageID'] ?? null);
        }

        http_response_code(200);
        echo 'Postmark Webhook Processed';
        exit();
    }

    /**
     * SendGrid Event Webhook Handler
     */
    public function sendgrid() {
        $raw = file_get_contents('php://input');
        $events = json_decode($raw, true) ?: [];

        if (is_array($events)) {
            foreach ($events as $e) {
                $event = $e['event'] ?? '';
                $email = $e['email'] ?? '';
                $campId = isset($e['camp_id']) ? (int)$e['camp_id'] : null;

                if ($event === 'bounce') {
                    WebhookProcessorService::processBounce($email, 'hard', $e['reason'] ?? 'SendGrid Bounce', $campId, $e);
                } elseif ($event === 'spamreport') {
                    WebhookProcessorService::processComplaint($email, 'spamreport', $campId, $e);
                } elseif ($event === 'delivered') {
                    WebhookProcessorService::processDelivery($email, $e['sg_message_id'] ?? null, $campId);
                }
            }
        }

        http_response_code(200);
        echo 'SendGrid Webhook Processed';
        exit();
    }

    /**
     * Mailgun Webhook Handler
     */
    public function mailgun() {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?: $_POST;

        $sig = $data['signature'] ?? [];
        if (!empty($sig['token']) && !empty($sig['timestamp']) && !empty($sig['signature'])) {
            if (!WebhookProcessorService::verifyMailgunSignature($sig['token'], (string)$sig['timestamp'], $sig['signature'])) {
                http_response_code(403);
                die('Invalid Mailgun signature');
            }
        }

        $eventData = $data['event-data'] ?? $data;
        $event = $eventData['event'] ?? '';
        $email = $eventData['recipient'] ?? '';

        if ($event === 'failed') {
            $severity = $eventData['severity'] ?? 'permanent';
            WebhookProcessorService::processBounce(
                $email,
                ($severity === 'permanent') ? 'hard' : 'soft',
                $eventData['delivery-status']['description'] ?? 'Mailgun failure',
                null,
                $eventData
            );
        } elseif ($event === 'complained') {
            WebhookProcessorService::processComplaint($email, 'complaint', null, $eventData);
        } elseif ($event === 'delivered') {
            WebhookProcessorService::processDelivery($email, $eventData['message']['headers']['message-id'] ?? null);
        }

        http_response_code(200);
        echo 'Mailgun Webhook Processed';
        exit();
    }
}

