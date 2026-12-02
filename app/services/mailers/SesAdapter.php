<?php
/**
 * Raptor CRM - Amazon SES Provider Adapter
 * 
 * Dispatches marketing and transactional broadcasts via Amazon Simple Email Service (SES)
 * using the high-performance SES SMTP gateway with TLS/STARTTLS authentication,
 * dedicated SES Configuration Sets, and anti-spam deliverability headers.
 */

if (!interface_exists('MailerAdapterInterface')) {
    require_once __DIR__ . '/MailerAdapterInterface.php';
}

class SesAdapter implements MailerAdapterInterface {

    private array $config;

    /** @var array<string, bool> Process-level cache of SES Configuration Sets reported as non-existent */
    private static array $missingConfigSets = [];

    /** @var callable|null Optional test/custom SMTP transport override: fn(array $smtpConfig, array $message): MailerSendResult */
    private $transportCallback = null;

    public function __construct(array $config = [], ?callable $transportCallback = null) {
        $region = $config['region'] ?? ($_ENV['AWS_REGION'] ?? 'us-east-1');
        $defaultHost = "email-smtp.{$region}.amazonaws.com";
        $this->transportCallback = $transportCallback;

        $this->config = array_merge([
            'region'            => $region,
            'access_key'        => $_ENV['AWS_ACCESS_KEY_ID'] ?? '',
            'secret_key'        => $_ENV['AWS_SECRET_ACCESS_KEY'] ?? '',
            'configuration_set' => $config['configuration_set'] ?? ($_ENV['SES_CONFIGURATION_SET'] ?? null),
            'smtp_host'         => $config['smtp_host'] ?? ($_ENV['SES_SMTP_HOST'] ?? $defaultHost),
            'smtp_user'         => $config['smtp_user'] ?? ($_ENV['SES_SMTP_USER'] ?? ($_ENV['AWS_ACCESS_KEY_ID'] ?? '')),
            'smtp_pass'         => $config['smtp_pass'] ?? ($_ENV['SES_SMTP_PASS'] ?? ($_ENV['AWS_SECRET_ACCESS_KEY'] ?? '')),
            'smtp_port'         => (int)($config['smtp_port'] ?? ($_ENV['SES_SMTP_PORT'] ?? 587)),
            'encryption'        => $config['encryption'] ?? 'tls',
            'timeout'           => (int)($config['timeout'] ?? 15)
        ], $config);
    }

    public function getName(): string {
        return 'ses';
    }

    public function getConfig(): array {
        return $this->config;
    }

    public static function isConfigSetMissingError(string $errorMessage): bool {
        return stripos($errorMessage, 'configuration set') !== false
            && stripos($errorMessage, 'does not exist') !== false;
    }

    public static function clearMissingConfigSetCache(): void {
        self::$missingConfigSets = [];
        try {
            if (class_exists('Database')) {
                $db = Database::getInstance()->getConnection();
                $db->prepare("DELETE FROM settings WHERE setting_key = 'mail.ses.unprovisioned_config_sets'")->execute();
            }
        } catch (Throwable $e) {}
    }

    private static function isKnownMissingConfigSet(string $configSet): bool {
        $key = strtolower(trim($configSet));
        if ($key === '') {
            return true;
        }
        if (!empty(self::$missingConfigSets[$key])) {
            return true;
        }
        try {
            if (class_exists('Database')) {
                $db = Database::getInstance()->getConnection();
                $raw = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'mail.ses.unprovisioned_config_sets' LIMIT 1")->fetchColumn();
                if ($raw) {
                    $list = json_decode((string)$raw, true);
                    if (is_array($list)) {
                        foreach ($list as $item) {
                            self::$missingConfigSets[strtolower(trim((string)$item))] = true;
                        }
                    }
                }
            }
        } catch (Throwable $e) {}
        return !empty(self::$missingConfigSets[$key]);
    }

    private static function markConfigSetMissing(string $configSet): void {
        $key = strtolower(trim($configSet));
        if ($key === '') {
            return;
        }
        self::$missingConfigSets[$key] = true;
        try {
            if (class_exists('Database')) {
                $db = Database::getInstance()->getConnection();
                $raw = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'mail.ses.unprovisioned_config_sets' LIMIT 1")->fetchColumn();
                $list = $raw ? (json_decode((string)$raw, true) ?: []) : [];
                if (!in_array($key, $list, true)) {
                    $list[] = $key;
                    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                    $encoded = json_encode(array_values($list));
                    if ($driver === 'sqlite') {
                        $stmt = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('mail.ses.unprovisioned_config_sets', :val) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value");
                    } else {
                        $stmt = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('mail.ses.unprovisioned_config_sets', :val) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                    }
                    $stmt->execute([':val' => $encoded]);
                }
            }
        } catch (Throwable $e) {}
    }

    public function send(array $message): MailerSendResult {
        // Build dedicated SMTP configuration for Amazon SES
        $smtpConfig = [
            'host'       => $this->config['smtp_host'],
            'port'       => $this->config['smtp_port'],
            'username'   => $this->config['smtp_user'],
            'password'   => $this->config['smtp_pass'],
            'encryption' => $this->config['encryption'] ?? 'tls',
            'timeout'    => $this->config['timeout'] ?? 15
        ];

        $message['headers'] = is_array($message['headers'] ?? null) ? $message['headers'] : [];

        // Attach Amazon SES Configuration Set header only if not explicitly known-unprovisioned in AWS SES
        $configSet = trim((string)($message['headers']['X-SES-CONFIGURATION-SET'] ?? ($this->config['configuration_set'] ?? '')));
        if ($configSet !== '' && !self::isKnownMissingConfigSet($configSet)) {
            $message['headers']['X-SES-CONFIGURATION-SET'] = $configSet;
            if (empty($message['headers']['X-SES-MESSAGE-TAGS']) && !empty($message['headers']['X-Campaign-ID'])) {
                $message['headers']['X-SES-MESSAGE-TAGS'] = 'campaign_id=' . $message['headers']['X-Campaign-ID'];
            }
        } else {
            unset($message['headers']['X-SES-CONFIGURATION-SET'], $message['headers']['X-SES-MESSAGE-TAGS']);
            $configSet = '';
        }

        $dispatch = function (array $payload) use ($smtpConfig): MailerSendResult {
            if ($this->transportCallback !== null) {
                return ($this->transportCallback)($smtpConfig, $payload);
            }
            if (!class_exists('SmtpAdapter')) {
                $smtpFile = defined('APPROOT') ? (APPROOT . '/services/mailers/SmtpAdapter.php') : (__DIR__ . '/SmtpAdapter.php');
                if (file_exists($smtpFile)) {
                    require_once $smtpFile;
                }
            }
            $smtp = new SmtpAdapter($smtpConfig);
            return $smtp->send($payload);
        };

        $result = $dispatch($message);

        // Graceful recovery: if the AWS SES Configuration Set has not been created yet in AWS Console
        // (SMTP 554 "Configuration Set does not exist"), strip the SES tracking headers and retry cleanly.
        if (!$result->isSuccess() && $configSet !== '' && self::isConfigSetMissingError((string)$result->getErrorMessage())) {
            self::markConfigSetMissing($configSet);
            unset($message['headers']['X-SES-CONFIGURATION-SET'], $message['headers']['X-SES-MESSAGE-TAGS']);
            return $dispatch($message);
        }

        return $result;
    }
}


