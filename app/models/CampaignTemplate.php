<?php
/**
 * Raptor CRM - Campaign Template Model & Sanitizer
 * 
 * Manages reusable, mobile-responsive email templates:
 * - Table-based, inline-CSS layout compatible with Gmail, Outlook, Apple Mail.
 * - Auto-generates plain-text alternative (multipart/alternative).
 * - Enforces security: sanitizes HTML, strips scripts/forms/iframes/base64 data URIs.
 * - Merge tag replacement with fallback values.
 */

class CampaignTemplate extends Model {

    public const MERGE_TAGS = [
        '{{first_name}}' => 'Recipient First Name (e.g. John)',
        '{{first_name|Friend}}' => 'First Name with fallback (e.g. "Friend" if empty)',
        '{{last_name}}' => 'Recipient Last Name',
        '{{name}}' => 'Full Name',
        '{{email}}' => 'Recipient Email Address',
        '{{company_name}}' => 'Recipient Company Name',
        '{{unsubscribe_url}}' => 'Mandatory One-Click Unsubscribe Link',
        '{{company_address}}' => 'Mandatory Sender Postal Address',
        '{{current_year}}' => 'Current Year (e.g. 2026)',
        '{{current_date}}' => 'Current Formatted Date'
    ];

    private function hasTemplateColumn(string $column): bool {
        static $cols = null;
        if ($cols === null) {
            $cols = [];
            try {
                $db = Database::getInstance()->getConnection();
                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $stmt = $db->query("PRAGMA table_info(campaign_templates)");
                    if ($stmt) {
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                            $cols[$row['name']] = true;
                        }
                    }
                } else {
                    $stmt = $db->query("SHOW COLUMNS FROM campaign_templates");
                    if ($stmt) {
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                            $cols[$row['Field']] = true;
                        }
                    }
                }
            } catch (Throwable $e) {}
        }
        return isset($cols[$column]);
    }

    public function getAllTemplates(): array {
        $this->query('SELECT t.*, u.name as creator_name 
                      FROM campaign_templates t
                      LEFT JOIN users u ON t.created_by = u.user_id
                      ORDER BY t.is_prebuilt DESC, t.name ASC');
        return $this->resultSet() ?: [];
    }

    public function getById(int $templateId) {
        $this->query('SELECT * FROM campaign_templates WHERE template_id = :id');
        $this->bind(':id', $templateId);
        return $this->single();
    }

    public function saveTemplate(array $data, ?int $userId = null): int {
        $name = trim($data['name'] ?? '');
        $category = trim($data['category'] ?? 'general');
        $subjectDefault = trim($data['subject_default'] ?? '');
        $rawHtml = $data['html_content'] ?? '';
        $rawPlain = $data['plain_text_content'] ?? '';

        if (empty($name)) {
            throw new InvalidArgumentException('Template name is required');
        }

        // Sanitize HTML and ensure deliverability hygiene
        $cleanHtml = self::sanitizeHtml($rawHtml);

        // Auto-generate plain-text part if left blank
        if (empty(trim($rawPlain))) {
            $rawPlain = self::htmlToPlainText($cleanHtml);
        }

        $communicationIntent = in_array($data['communication_intent'] ?? '', ['personal_style', 'promotional', 'operational'], true) ? $data['communication_intent'] : 'promotional';
        $contentHash = hash('sha256', (string)json_encode([
            'name' => $name,
            'category' => $category,
            'subject' => $subjectDefault,
            'html' => $cleanHtml,
            'plain' => $rawPlain,
            'intent' => $communicationIntent
        ]));

        $hasIntent = $this->hasTemplateColumn('communication_intent');
        $hasCHash = $this->hasTemplateColumn('content_sha256');

        $templateId = (int)($data['template_id'] ?? 0);
        if ($templateId > 0) {
            $sql = 'UPDATE campaign_templates 
                    SET name = :name, category = :cat, subject_default = :subj, 
                        html_content = :html, plain_text_content = :plain';
            if ($hasIntent) {
                $sql .= ', communication_intent = :intent';
            }
            if ($hasCHash) {
                $sql .= ', content_sha256 = :chash';
            }
            $sql .= ', updated_at = CURRENT_TIMESTAMP WHERE template_id = :id';

            $this->query($sql);
            $this->bind(':name', $name);
            $this->bind(':cat', $category);
            $this->bind(':subj', $subjectDefault ?: null);
            $this->bind(':html', $cleanHtml);
            $this->bind(':plain', $rawPlain);
            if ($hasIntent) {
                $this->bind(':intent', $communicationIntent);
            }
            if ($hasCHash) {
                $this->bind(':chash', $contentHash);
            }
            $this->bind(':id', $templateId);
            $this->execute();
            return $templateId;
        }

        $insCols = 'name, category, subject_default, html_content, plain_text_content';
        $insVals = ':name, :cat, :subj, :html, :plain';
        if ($hasIntent) {
            $insCols .= ', communication_intent';
            $insVals .= ', :intent';
        }
        if ($hasCHash) {
            $insCols .= ', content_sha256';
            $insVals .= ', :chash';
        }
        $insCols .= ', is_prebuilt, created_by';
        $insVals .= ', 0, :uid';

        $this->query("INSERT INTO campaign_templates ({$insCols}) VALUES ({$insVals})");
        $this->bind(':name', $name);
        $this->bind(':cat', $category);
        $this->bind(':subj', $subjectDefault ?: null);
        $this->bind(':html', $cleanHtml);
        $this->bind(':plain', $rawPlain);
        if ($hasIntent) {
            $this->bind(':intent', $communicationIntent);
        }
        if ($hasCHash) {
            $this->bind(':chash', $contentHash);
        }
        $this->bind(':uid', $userId);
        $this->execute();
        return (int)$this->lastInsertId();
    }

    public function deleteTemplate(int $templateId): bool {
        $this->query('DELETE FROM campaign_templates WHERE template_id = :id AND is_prebuilt = 0');
        $this->bind(':id', $templateId);
        return $this->execute();
    }

    /**
     * Merge Tag Replacement Engine
     * Replaces {{tag}} or {{tag|fallback}} with contact attributes and context.
     */
    public static function renderMergeTags(string $content, array $contact, array $context = []): string {
        $defaults = [
            'unsubscribe_url' => $context['unsubscribe_url'] ?? '#',
            'company_address' => $context['company_address'] ?? 'Axiora Global Solutions, Cyber City, Hyderabad, India',
            'current_year' => date('Y'),
            'current_date' => date('F j, Y'),
            'first_name' => $contact['first_name'] ?? '',
            'last_name' => $contact['last_name'] ?? '',
            'name' => trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? '')),
            'email' => $contact['email'] ?? '',
            'company_name' => $contact['company_name'] ?? ''
        ];

        // Include any custom fields passed in contact
        if (!empty($contact['custom_fields'])) {
            $cf = is_array($contact['custom_fields']) ? $contact['custom_fields'] : (json_decode($contact['custom_fields'], true) ?: []);
            foreach ($cf as $k => $v) {
                if (!isset($defaults[$k])) {
                    $defaults[$k] = $v;
                }
            }
        }

        // Replace tags with regex: {{key}} or {{key|fallback}}
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)(?:\|([^}]+))?\s*\}\}/', function($matches) use ($defaults) {
            $key = strtolower(trim($matches[1]));
            $fallback = isset($matches[2]) ? trim($matches[2]) : '';

            if (isset($defaults[$key]) && trim((string)$defaults[$key]) !== '') {
                return htmlspecialchars((string)$defaults[$key], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            return htmlspecialchars($fallback, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }, $content);
    }

    /**
     * Converts HTML to clean, readable plain-text alternative.
     * Ensures RFC multipart/alternative delivery for text-only clients.
     */
    public static function htmlToPlainText(string $html): string {
        // 1. Remove style and script blocks completely
        $text = preg_replace('/<style[^>]*>.*?<\/style>/is', '', $html);
        $text = preg_replace('/<script[^>]*>.*?<\/script>/is', '', $text);

        // 2. Convert links <a href="URL">TEXT</a> to TEXT (URL)
        $text = preg_replace_callback('/<a\s+[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', function($m) {
            $url = trim($m[1]);
            $anchor = trim(strip_tags($m[2]));
            if (empty($anchor) || $anchor === $url) {
                return $url;
            }
            return $anchor . ' (' . $url . ')';
        }, $text);

        // 3. Convert headers and paragraphs to line breaks
        $text = preg_replace('/<\/(h[1-6]|p|div|tr)>/i', "\n\n", $text);
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = preg_replace('/<li[^>]*>/i', "• ", $text);
        $text = preg_replace('/<\/li>/i', "\n", $text);

        // 4. Strip remaining HTML tags
        $text = strip_tags($text);

        // 5. Decode HTML entities
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // 6. Normalize whitespace
        $lines = explode("\n", $text);
        $trimmedLines = array_map('rtrim', $lines);
        $text = implode("\n", $trimmedLines);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    /**
     * Strict Deliverability HTML Sanitizer
     * - Disallows <script>, <iframe>, <form>, <input>, <embed>, <object>
     * - Strips base64 image data URIs (hurts deliverability; images must be HTTPS)
     * - Strips inline event handlers (onload, onclick)
     * - Enforces max ~100KB size limit
     */
    public static function sanitizeHtml(string $html): string {
        // Size safeguard: ~100KB limit (Gmail clips emails > 102KB)
        if (strlen($html) > 150 * 1024) {
            throw new InvalidArgumentException('Email template exceeds the 100 KB limit. Large emails are clipped by Gmail and trigger spam filters.');
        }

        // Remove dangerous tags
        $dangerousTags = ['script', 'iframe', 'form', 'input', 'button', 'embed', 'object', 'applet', 'meta'];
        foreach ($dangerousTags as $tag) {
            $html = preg_replace('#<' . $tag . '[^>]*>.*?</' . $tag . '>#is', '', $html);
            $html = preg_replace('#<' . $tag . '[^>]*>#is', '', $html);
        }

        // Remove inline event handlers (on*)
        $html = preg_replace('/\s*on[a-zA-Z]+\s*=\s*(".*?"|\'.*?\'|[^\s>]+)/is', '', $html);

        // Disallow base64 embedded images (data:image/...)
        if (preg_match('/src=["\']data:image\/[a-z]+;base64,/i', $html)) {
            throw new InvalidArgumentException('Deliverability Warning: Base64 embedded images are blocked by major webmail providers. Images must be hosted over HTTPS with alt attributes.');
        }

        return $html;
    }

    /**
     * Seed production-ready, mobile-responsive table templates
     */
    public function ensurePrebuiltTemplates(): void {
        $db = Database::getInstance()->getConnection();

        $templates = [
            [
                'name' => 'Corporate Clean Announcement',
                'category' => 'announcement',
                'intent' => 'promotional',
                'subject_default' => 'Important Corporate Update from Axiora',
                'html' => self::getPrebuiltTemplateAnnouncement()
            ],
            [
                'name' => 'Modern Product Newsletter',
                'category' => 'newsletter',
                'intent' => 'promotional',
                'subject_default' => 'Monthly Product Highlights & Release Notes',
                'html' => self::getPrebuiltTemplateNewsletter()
            ],
            [
                'name' => 'Welcome & Account Registration',
                'category' => 'operational',
                'intent' => 'operational',
                'subject_default' => 'Welcome to Axiora Global Solutions — Your Account Details',
                'html' => self::getPrebuiltTemplateWelcomeRegistration()
            ],
            [
                'name' => 'Password Reset & OTP Verification',
                'category' => 'operational',
                'intent' => 'operational',
                'subject_default' => 'Your Security Verification Code — Axiora Global Solutions',
                'html' => self::getPrebuiltTemplatePasswordResetOtp()
            ],
            [
                'name' => 'Order & Payment Confirmation',
                'category' => 'operational',
                'intent' => 'operational',
                'subject_default' => 'Payment Received — Invoice & Order Confirmation',
                'html' => self::getPrebuiltTemplateOrderPaymentConfirmation()
            ],
            [
                'name' => 'Admin & System Notification',
                'category' => 'operational',
                'intent' => 'operational',
                'subject_default' => 'System Notification: Operational Alert from Axiora CRM',
                'html' => self::getPrebuiltTemplateAdminNotification()
            ]
        ];

        $hasIntent = $this->hasTemplateColumn('communication_intent');
        $hasCHash = $this->hasTemplateColumn('content_sha256');

        foreach ($templates as $t) {
            // Strictly query only prebuilt system templates (is_prebuilt = 1)
            // Customer-created templates (is_prebuilt = 0) are never modified, converted or overwritten,
            // even if they share the exact same name.
            $chk = $db->prepare("SELECT template_id FROM campaign_templates WHERE name = :name AND is_prebuilt = 1 LIMIT 1");
            $chk->execute([':name' => $t['name']]);
            $existing = $chk->fetch(PDO::FETCH_ASSOC);

            $plain = self::htmlToPlainText($t['html']);
            $cHash = hash('sha256', (string)json_encode([
                'name' => $t['name'],
                'category' => $t['category'],
                'subject' => $t['subject_default'],
                'html' => $t['html'],
                'plain' => $plain,
                'intent' => $t['intent']
            ]));

            if ($existing) {
                // Update prebuilt to keep latest compliant responsive markup
                $upSql = "UPDATE campaign_templates SET 
                          category = :cat, 
                          subject_default = :subj, 
                          html_content = :html, 
                          plain_text_content = :plain, 
                          is_prebuilt = 1"
                       . ($hasIntent ? ", communication_intent = :intent" : "")
                       . ($hasCHash ? ", content_sha256 = :chash" : "")
                       . " WHERE template_id = :id";
                $params = [
                    ':cat' => $t['category'],
                    ':subj' => $t['subject_default'],
                    ':html' => $t['html'],
                    ':plain' => $plain,
                    ':id' => $existing['template_id']
                ];
                if ($hasIntent) $params[':intent'] = $t['intent'];
                if ($hasCHash) $params[':chash'] = $cHash;
                $db->prepare($upSql)->execute($params);
            } else {
                $insSql = "INSERT INTO campaign_templates 
                           (name, category, subject_default, html_content, plain_text_content, is_prebuilt"
                        . ($hasIntent ? ", communication_intent" : "")
                        . ($hasCHash ? ", content_sha256" : "")
                        . ") VALUES (:name, :cat, :subj, :html, :plain, 1"
                        . ($hasIntent ? ", :intent" : "")
                        . ($hasCHash ? ", :chash" : "")
                        . ")";
                $params = [
                    ':name' => $t['name'],
                    ':cat' => $t['category'],
                    ':subj' => $t['subject_default'],
                    ':html' => $t['html'],
                    ':plain' => $plain
                ];
                if ($hasIntent) $params[':intent'] = $t['intent'];
                if ($hasCHash) $params[':chash'] = $cHash;
                $db->prepare($insSql)->execute($params);
            }
        }

        // Also clean up any legacy prebuilt "Workshop Invite" template to eliminate URL display mismatch & spam triggers
        // Strictly scope to legacy is_prebuilt=1 rows so user/personal Workshop templates are never overwritten
        $stmtWorkshop = $db->query("SELECT template_id FROM campaign_templates WHERE name LIKE '%Workshop Invite%' AND is_prebuilt = 1 LIMIT 1");
        $wsRow = $stmtWorkshop ? $stmtWorkshop->fetch(PDO::FETCH_ASSOC) : null;
        if ($wsRow) {
            $cleanWsHtml = self::getPrebuiltTemplateCleanWorkshop();
            $cleanWsPlain = self::htmlToPlainText($cleanWsHtml);
            $cleanWsSubj = 'Invitation: Startup & Business Growth Session — Axiora Global Solutions';
            $db->prepare("UPDATE campaign_templates SET 
                          subject_default = :subj, 
                          html_content = :html, 
                          plain_text_content = :plain 
                          WHERE template_id = :id")
               ->execute([
                   ':subj' => $cleanWsSubj,
                   ':html' => $cleanWsHtml,
                   ':plain' => $cleanWsPlain,
                   ':id' => $wsRow['template_id']
               ]);
        }
    }

    public static function getPrebuiltTemplateAnnouncement(): string {
        return <<<'HTML'
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Corporate Announcement</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
  <table border="0" cellpadding="0" cellspacing="0" width="100%" style="table-layout: fixed; background-color: #f1f5f9; padding: 20px 0;">
    <tr>
      <td align="center">
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 820px; width: 100%; background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0;">
          <!-- Header -->
          <tr>
            <td style="padding: 30px; background-color: #2563eb; text-align: left;">
              <h2 style="color: #ffffff; margin: 0; font-size: 22px; font-weight: 700;">Axiora Global Solutions</h2>
            </td>
          </tr>
          <!-- Content Body -->
          <tr>
            <td style="padding: 35px 30px; color: #334155; font-size: 15px; line-height: 24px;">
              <h3 style="color: #0f172a; margin-top: 0; font-size: 20px;">Hello {{first_name|Valued Colleague}},</h3>
              <p style="margin: 0 0 16px;">We are writing to share an important corporate update regarding our services and upcoming operational enhancements.</p>
              <p style="margin: 0 0 24px;">Please review the details below. Our teams have finalized several high-impact workflow improvements designed to streamline collaboration.</p>
              
              <!-- Call to Action Button -->
              <table border="0" cellpadding="0" cellspacing="0" style="margin: 20px 0;">
                <tr>
                  <td align="center" style="border-radius: 6px; background-color: #2563eb;">
                    <a href="https://axiora.in" target="_blank" style="font-size: 14px; font-weight: bold; color: #ffffff; text-decoration: none; padding: 12px 24px; display: inline-block;">View Portal Update</a>
                  </td>
                </tr>
              </table>

              <p style="margin: 24px 0 0; color: #64748b; font-size: 14px;">Best regards,<br /><strong style="color: #1e293b;">The Axiora Operations Team</strong></p>
            </td>
          </tr>
          <!-- Footer with CAN-SPAM Compliance & Unsubscribe -->
          <tr>
            <td style="padding: 24px 30px; background-color: #f8fafc; border-top: 1px solid #e2e8f0; text-align: center; color: #94a3b8; font-size: 12px; line-height: 18px;">
              <p style="margin: 0 0 8px;">{{company_address}}</p>
              <p style="margin: 0;">You are receiving this communication because of your registered association. <a href="{{unsubscribe_url}}" style="color: #64748b; text-decoration: underline;">Unsubscribe</a> from these updates.</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    public static function getPrebuiltTemplateNewsletter(): string {
        return <<<'HTML'
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Monthly Newsletter</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f8fafc; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
  <table border="0" cellpadding="0" cellspacing="0" width="100%" style="table-layout: fixed; background-color: #f8fafc; padding: 20px 0;">
    <tr>
      <td align="center">
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 820px; width: 100%; background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0;">
          <tr>
            <td style="padding: 25px 30px; background-color: #0f172a; text-align: left;">
              <span style="color: #38bdf8; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px;">Monthly Briefing</span>
              <h2 style="color: #ffffff; margin: 5px 0 0; font-size: 20px;">Axiora Innovations & Product Insights</h2>
            </td>
          </tr>
          <tr>
            <td style="padding: 30px; color: #334155; font-size: 15px; line-height: 24px;">
              <p style="margin-top: 0;">Hi {{first_name|Friend}},</p>
              <p>Welcome to this edition of our newsletter. Here are the top features and system releases deployed over the past month:</p>
              
              <ul style="padding-left: 20px; color: #475569;">
                <li style="margin-bottom: 8px;"><strong>Automated Email Campaigns:</strong> High-deliverability queue architecture with RFC 8058 one-click unsubscribes.</li>
                <li style="margin-bottom: 8px;"><strong>Payroll Lifecycle Control:</strong> Dynamic proration and statutory compliance rules.</li>
                <li style="margin-bottom: 8px;"><strong>Audience Segmentation:</strong> Precise subscriber filtering without duplication.</li>
              </ul>

              <p style="margin: 20px 0 0;">Thank you for being part of our network!</p>
            </td>
          </tr>
          <tr>
            <td style="padding: 24px 30px; background-color: #f1f5f9; border-top: 1px solid #e2e8f0; text-align: center; color: #94a3b8; font-size: 12px; line-height: 18px;">
              <p style="margin: 0 0 6px;">{{company_address}}</p>
              <p style="margin: 0;"><a href="{{unsubscribe_url}}" style="color: #64748b; text-decoration: underline;">Unsubscribe from newsletter</a> &bull; &copy; {{current_year}} Axiora Global Solutions.</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    public static function getPrebuiltTemplateWelcomeRegistration(): string {
        return <<<'HTML'
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Welcome to Axiora Global Solutions</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
  <table border="0" cellpadding="0" cellspacing="0" width="100%" style="table-layout: fixed; background-color: #f1f5f9; padding: 20px 0;">
    <tr>
      <td align="center">
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 820px; width: 100%; background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0;">
          <tr>
            <td style="padding: 25px 30px; background-color: #0f172a; text-align: left;">
              <h2 style="color: #ffffff; margin: 0; font-size: 20px; font-weight: 700;">Axiora Global Solutions</h2>
            </td>
          </tr>
          <tr>
            <td style="padding: 35px 30px; color: #334155; font-size: 15px; line-height: 24px;">
              <h3 style="color: #0f172a; margin-top: 0; font-size: 20px;">Welcome to Raptor CRM, {{first_name|User}}!</h3>
              <p style="margin: 0 0 16px;">Your enterprise account has been registered. You now have access to Raptor CRM to collaborate, track workflows, and manage communications.</p>
              
              <table border="0" cellpadding="0" cellspacing="0" width="100%" style="margin: 20px 0; background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px;">
                <tr><td style="padding: 12px 16px; font-weight: bold; color: #475569; width: 35%; border-bottom: 1px solid #e2e8f0;">Login Portal:</td><td style="padding: 12px 16px; border-bottom: 1px solid #e2e8f0;"><a href="https://www.agsraptor.com/public/index.php?route=auth/login" style="color: #2563eb; text-decoration: none; font-weight: 600;">Sign in to Raptor Portal</a></td></tr>
                <tr><td style="padding: 12px 16px; font-weight: bold; color: #475569;">Registered Email:</td><td style="padding: 12px 16px; color: #0f172a;">{{email}}</td></tr>
              </table>

              <table border="0" cellpadding="0" cellspacing="0" style="margin: 24px 0;">
                <tr>
                  <td align="center" style="border-radius: 6px; background-color: #2563eb;">
                    <a href="https://www.agsraptor.com/public/index.php?route=auth/login" target="_blank" style="font-size: 14px; font-weight: bold; color: #ffffff; text-decoration: none; padding: 12px 24px; display: inline-block;">Access Your Account</a>
                  </td>
                </tr>
              </table>

              <p style="margin: 20px 0 0; font-size: 13px; color: #64748b;"><strong>Security Recommendation:</strong> For security purposes, please update your password upon first login and enable two-factor authentication.</p>
              <p style="margin: 20px 0 0; color: #64748b; font-size: 14px;">Best regards,<br /><strong style="color: #1e293b;">Axiora Enterprise Administration</strong></p>
            </td>
          </tr>
          <tr>
            <td style="padding: 20px 30px; background-color: #f8fafc; border-top: 1px solid #e2e8f0; text-align: center; color: #94a3b8; font-size: 12px; line-height: 18px;">
              <p style="margin: 0;">{{company_address}}</p>
              <p style="margin: 4px 0 0;">This is an automated operational notification regarding your Raptor CRM account.</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    public static function getPrebuiltTemplatePasswordResetOtp(): string {
        return <<<'HTML'
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Password Reset Verification Code</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
  <table border="0" cellpadding="0" cellspacing="0" width="100%" style="table-layout: fixed; background-color: #f1f5f9; padding: 20px 0;">
    <tr>
      <td align="center">
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 780px; width: 100%; background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0;">
          <tr>
            <td style="padding: 25px 30px; background-color: #0f172a; text-align: left;">
              <h2 style="color: #ffffff; margin: 0; font-size: 18px; font-weight: 700;">Axiora Security &amp; Identity</h2>
            </td>
          </tr>
          <tr>
            <td style="padding: 35px 30px; color: #334155; font-size: 15px; line-height: 24px;">
              <h3 style="color: #0f172a; margin-top: 0; font-size: 18px;">Password Reset Request</h3>
              <p style="margin: 0 0 16px;">Hello {{first_name|User}},</p>
              <p style="margin: 0 0 16px;">We received a verification request to reset the password for your Raptor account. Enter the 6-digit verification code below to proceed:</p>
              
              <table border="0" cellpadding="0" cellspacing="0" width="100%" style="margin: 24px 0;">
                <tr>
                  <td align="center" style="background-color: #f1f5f9; border-radius: 6px; padding: 20px; border: 1px dashed #cbd5e1;">
                    <span style="font-size: 32px; font-weight: 700; letter-spacing: 6px; color: #0f172a; font-family: monospace;">{{otp_code|123456}}</span>
                  </td>
                </tr>
              </table>

              <p style="margin: 0 0 12px; font-size: 13px; color: #64748b;">This code is valid for <strong>10 minutes</strong>. If you did not request this code, no action is required and your account remains secure.</p>
              <p style="margin: 20px 0 0; color: #64748b; font-size: 14px;">Best regards,<br /><strong style="color: #1e293b;">The Axiora Security Team</strong></p>
            </td>
          </tr>
          <tr>
            <td style="padding: 16px 30px; background-color: #f8fafc; border-top: 1px solid #e2e8f0; text-align: center; color: #94a3b8; font-size: 12px; line-height: 18px;">
              <p style="margin: 0;">{{company_address}}</p>
              <p style="margin: 4px 0 0;">Automated security notification &bull; Do not reply to this email.</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    public static function getPrebuiltTemplateOrderPaymentConfirmation(): string {
        return <<<'HTML'
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Payment & Order Confirmation</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
  <table border="0" cellpadding="0" cellspacing="0" width="100%" style="table-layout: fixed; background-color: #f1f5f9; padding: 20px 0;">
    <tr>
      <td align="center">
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 820px; width: 100%; background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0;">
          <tr>
            <td style="padding: 25px 30px; background-color: #0f172a; text-align: left;">
              <h2 style="color: #ffffff; margin: 0; font-size: 20px; font-weight: 700;">Axiora Global Solutions</h2>
            </td>
          </tr>
          <tr>
            <td style="padding: 35px 30px; color: #334155; font-size: 15px; line-height: 24px;">
              <h3 style="color: #0f172a; margin-top: 0; font-size: 20px;">Payment Confirmation</h3>
              <p style="margin: 0 0 16px;">Dear {{first_name|Valued Customer}},</p>
              <p style="margin: 0 0 16px;">Thank you for your business. We have successfully recorded your transaction. Summary details are provided below:</p>
              
              <table border="0" cellpadding="0" cellspacing="0" width="100%" style="margin: 20px 0; background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px;">
                <tr><td style="padding: 12px 16px; font-weight: bold; color: #475569; width: 40%; border-bottom: 1px solid #e2e8f0;">Transaction Reference:</td><td style="padding: 12px 16px; border-bottom: 1px solid #e2e8f0; font-family: monospace;">{{transaction_id|TXN-CONFIRMED}}</td></tr>
                <tr><td style="padding: 12px 16px; font-weight: bold; color: #475569; border-bottom: 1px solid #e2e8f0;">Amount Paid:</td><td style="padding: 12px 16px; border-bottom: 1px solid #e2e8f0; font-weight: bold; color: #16a34a;">{{amount_paid|Confirmed}}</td></tr>
                <tr><td style="padding: 12px 16px; font-weight: bold; color: #475569;">Payment Status:</td><td style="padding: 12px 16px; color: #16a34a; font-weight: bold;">Completed</td></tr>
              </table>

              <p style="margin: 20px 0 0; color: #64748b; font-size: 14px;">Best regards,<br /><strong style="color: #1e293b;">The Axiora Finance &amp; Billing Team</strong></p>
            </td>
          </tr>
          <tr>
            <td style="padding: 20px 30px; background-color: #f8fafc; border-top: 1px solid #e2e8f0; text-align: center; color: #94a3b8; font-size: 12px; line-height: 18px;">
              <p style="margin: 0;">{{company_address}}</p>
              <p style="margin: 4px 0 0;">Official payment transaction receipt &bull; Axiora Billing</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    public static function getPrebuiltTemplateAdminNotification(): string {
        return <<<'HTML'
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>System Notification</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
  <table border="0" cellpadding="0" cellspacing="0" width="100%" style="table-layout: fixed; background-color: #f1f5f9; padding: 20px 0;">
    <tr>
      <td align="center">
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 820px; width: 100%; background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0;">
          <tr>
            <td style="padding: 20px 30px; background-color: #1e293b; text-align: left;">
              <span style="color: #94a3b8; font-size: 12px; text-transform: uppercase; font-weight: bold;">Raptor CRM Operational Alert</span>
              <h2 style="color: #ffffff; margin: 4px 0 0; font-size: 18px;">Administrative System Notice</h2>
            </td>
          </tr>
          <tr>
            <td style="padding: 30px; color: #334155; font-size: 15px; line-height: 24px;">
              <p style="margin-top: 0;">Hello Administrator,</p>
              <p>An automated operational event or administrative trigger occurred in Raptor CRM that requires your awareness:</p>
              
              <div style="background-color: #f8fafc; border-left: 4px solid #2563eb; padding: 16px 20px; margin: 20px 0; border-radius: 0 4px 4px 0;">
                <p style="margin: 0; color: #0f172a; font-weight: 600;">System Event: Operational Notice</p>
                <p style="margin: 8px 0 0; color: #475569; font-size: 14px;">{{notification_message|Automated system event logged successfully.}}</p>
              </div>

              <p style="margin: 20px 0 0;"><a href="https://www.agsraptor.com/public/index.php" style="color: #2563eb; font-weight: bold; text-decoration: none;">Open Raptor Management Console &rarr;</a></p>
              <p style="margin: 24px 0 0; color: #64748b; font-size: 14px;">System Operations,<br /><strong style="color: #1e293b;">Raptor CRM Infrastructure</strong></p>
            </td>
          </tr>
          <tr>
            <td style="padding: 16px 30px; background-color: #f8fafc; border-top: 1px solid #e2e8f0; text-align: center; color: #94a3b8; font-size: 12px; line-height: 18px;">
              <p style="margin: 0;">{{company_address}}</p>
              <p style="margin: 4px 0 0;">Internal system alert &bull; Do not forward outside organization.</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    public static function getPrebuiltTemplateCleanWorkshop(): string {
        return <<<'HTML'
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Startup &amp; Business Workshop — From Idea Validation to Scale</title>
</head>
<body style="margin: 0; padding: 0; background-color: #ffffff; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1e293b;">
  <table border="0" cellpadding="0" cellspacing="0" width="100%" style="table-layout: fixed; background-color: #ffffff; padding: 24px 0;">
    <tr>
      <td align="center">
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="width: 100%; text-align: left; padding: 0 8px;">
          <tr>
            <td style="font-size: 15px; line-height: 24px; color: #334155;">
              <p style="margin-top: 0; font-size: 16px; color: #0f172a;">Hi {{first_name}},</p>
              <p>Every great business begins with a vision. Axiora Global Solutions invites you to our practical session: <strong>Startup &amp; Business Workshop — From Idea Validation to Scale</strong>.</p>
              
              <p style="font-weight: 600; color: #0f172a; margin: 20px 0 8px;">Key Learning Objectives:</p>
              <ul style="padding-left: 20px; color: #475569; margin: 0 0 20px;">
                <li style="margin-bottom: 6px;">Validate your business model and target market dynamics.</li>
                <li style="margin-bottom: 6px;">Structure capital allocation, operational planning, and forecasting.</li>
                <li style="margin-bottom: 6px;">Develop predictable customer acquisition channels.</li>
                <li style="margin-bottom: 6px;">Identify the 10 critical scaling stages for long-term viability.</li>
              </ul>

              <p style="margin: 24px 0;">
                <a href="https://forms.office.com/r/zGPmq1YAaJ" target="_blank" style="background-color: #2563eb; color: #ffffff; text-decoration: none; padding: 12px 24px; border-radius: 6px; font-weight: 600; display: inline-block; font-size: 14px;">Register for the Workshop Session</a>
              </p>

              <p style="margin-top: 24px; color: #334155;">
                Best regards,<br />
                <strong style="color: #0f172a;">Axiora Global Solutions Pvt. Ltd.</strong><br />
                <span style="font-size: 13px; color: #64748b;">Cyber City, Hyderabad, India</span>
              </p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    /**
     * Canonical definitions for the 4 Personal-Style Outreach Templates.
     */
    public static function getPersonalOutreachTemplates(): array {
        return [
            [
                'name' => 'College Webinar Proposal (Validate Before You Build)',
                'category' => 'personal',
                'intent' => 'personal_style',
                'subject_default' => '90% of Startups Fail — Help Your Students Validate Before They Build',
                'html' => self::getPersonalTemplateCollegeWebinar()
            ],
            [
                'name' => 'College B2B Collaboration Proposal (Axiora Pulse)',
                'category' => 'personal',
                'intent' => 'personal_style',
                'subject_default' => 'Strategic Collaboration Proposal | Transforming Student Ideas into Successful Startups – Axiora Pulse',
                'html' => self::getPersonalTemplateCollegeCollaboration()
            ],
            [
                'name' => 'Influencer & Creator Collaboration Proposal (Axiora Pulse)',
                'category' => 'personal',
                'intent' => 'personal_style',
                'subject_default' => 'Collaboration Proposal with Axiora Pulse | Create Impact & Build Recurring Revenue',
                'html' => self::getPersonalTemplateInfluencerCollaboration()
            ],
            [
                'name' => 'Workshop Registration Invitation (Startup & Business Workshop)',
                'category' => 'personal',
                'intent' => 'personal_style',
                'subject_default' => 'Personal Invitation: Startup & Business Session — From Idea Validation to Scale',
                'html' => self::getPersonalTemplateWorkshopInvite()
            ]
        ];
    }

    public static function getPersonalTemplateCollegeWebinar(): string {
        return <<<'HTML'
<!DOCTYPE html>
<html>
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Entrepreneurship Certification Webinar — Validate Before You Build</title>
  <style type="text/css">
    body, div, p, ul, ol, li, strong, span, a {
      font-family: 'Times New Roman', Times, serif !important;
      overflow-wrap: break-word;
      word-wrap: break-word;
    }
  </style>
</head>
<body style="margin: 0; padding: 0; width: 100% !important; background-color: #ffffff; font-family: 'Times New Roman', Times, serif; color: #1e293b; -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%;">
  <div style="width: 100%; max-width: 100%; box-sizing: border-box; margin: 0; padding: 12px 10px; font-family: 'Times New Roman', Times, serif; font-size: 16px; line-height: 1.65; color: #1e293b; white-space: normal; word-wrap: break-word; overflow-wrap: break-word;">
    <p style="margin-top: 0; font-family: 'Times New Roman', Times, serif;">Dear {{first_name|Sir/Madam}},</p>

    <p style="font-family: 'Times New Roman', Times, serif;">Greetings from <strong>Axiora Global Solutions Pvt. Ltd.</strong></p>

    <p style="font-family: 'Times New Roman', Times, serif;"><strong>Axiora Global Solutions</strong> is a 5-year-old AI and technology company focused on intelligent platforms, automation, SaaS, and innovation-led business solutions. Through our entrepreneurship initiatives, we aim to bridge the gap between student ideas and real-world execution.</p>

    <p style="font-family: 'Times New Roman', Times, serif;"><strong>90% of Startups &amp; Businesses Fail — Often Because They Build Before They Validate.</strong></p>

    <p style="font-family: 'Times New Roman', Times, serif;">Today, colleges are not only expected to create graduates — they are increasingly becoming launchpads for future founders, innovators, and entrepreneurs.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">To support this startup culture, we are pleased to invite your institution to our <strong>Online Entrepreneurship Certification Webinar:</strong><br />
    <strong>“Validate Before You Build”</strong></p>

    <p style="font-family: 'Times New Roman', Times, serif;">An entrepreneurship awareness and startup-readiness program designed to help students understand how to validate an idea, study the market, understand customers, plan an MVP, and make smarter decisions before investing time and money.</p>

    <p style="margin: 18px 0 8px; font-family: 'Times New Roman', Times, serif;"><strong>Why Does This Matters for Your Institution?</strong></p>
    <p style="margin-top: 0; font-family: 'Times New Roman', Times, serif;">By encouraging industry-led entrepreneurship programs, your college can:</p>
    <ul style="padding-left: 20px; margin: 0 0 16px; max-width: 100%; box-sizing: border-box; font-family: 'Times New Roman', Times, serif;">
      <li style="margin-bottom: 5px;">Strengthen its startup, innovation, and entrepreneurship culture</li>
      <li style="margin-bottom: 5px;">Enhance industry exposure through an AI/product-based technology company</li>
      <li style="margin-bottom: 5px;">Add value to E-Cells, Innovation Cells, Incubation Cells, and Student Development initiatives</li>
      <li style="margin-bottom: 5px;">Position the institution as one that actively promotes innovation, entrepreneurship, and future-ready learning</li>
      <li style="margin-bottom: 5px;">Encourage more students to explore entrepreneurship with the right awareness and guidance</li>
    </ul>

    <p style="margin: 18px 0 8px; font-family: 'Times New Roman', Times, serif;"><strong>What Students Will Gain</strong></p>
    <p style="margin-top: 0; font-family: 'Times New Roman', Times, serif;">Students will learn how to:</p>
    <ul style="padding-left: 20px; margin: 0 0 16px; max-width: 100%; box-sizing: border-box; font-family: 'Times New Roman', Times, serif;">
      <li style="margin-bottom: 5px;">Identify a real problem worth solving</li>
      <li style="margin-bottom: 5px;">Validate startup and business ideas before building</li>
      <li style="margin-bottom: 5px;">Understand customers, market demand, and willingness to pay</li>
      <li style="margin-bottom: 5px;">Learn MVP and business-model fundamentals</li>
      <li style="margin-bottom: 5px;">Use customer feedback and AI-powered insights for better decisions</li>
      <li style="margin-bottom: 5px;">Decide whether to <strong>Build, Validate More, Pivot, Reduce Scope, or Hold</strong></li>
    </ul>

    <p style="font-family: 'Times New Roman', Times, serif;">The webinar also includes a live demonstration of <strong>Axiora Pulse</strong> and <strong>Arya – the AI Mentor</strong>, giving students practical exposure to AI-powered idea validation and decision-making.</p>

    <p style="margin: 18px 0 8px; font-family: 'Times New Roman', Times, serif;"><strong>Who Can Attend?</strong></p>
    <p style="margin-top: 0; font-family: 'Times New Roman', Times, serif;">Open to all students and aspiring entrepreneurs — including MBA, BBA, Engineering, Commerce, and Management students, as well as:</p>
    <ul style="padding-left: 20px; margin: 0 0 16px; max-width: 100%; box-sizing: border-box; font-family: 'Times New Roman', Times, serif;">
      <li style="margin-bottom: 5px;">Students with a startup or business idea</li>
      <li style="margin-bottom: 5px;">Aspiring entrepreneurs and future founders</li>
      <li style="margin-bottom: 5px;">Students planning to begin their entrepreneurship journey</li>
      <li style="margin-bottom: 5px;">Members of E-Cells, Innovation Clubs, and Incubation Cells</li>
      <li style="margin-bottom: 5px;">Anyone interested in startups, business, innovation, or entrepreneurship</li>
    </ul>

    <p style="margin: 16px 0; font-family: 'Times New Roman', Times, serif;">
      <strong>Mode:</strong> Online / Offline<br />
      <strong>Duration:</strong> 30 – 60 Minutes<br />
      <strong>Participation:</strong> Complimentary (No Fee)<br />
      <strong>Certification:</strong> Entrepreneurship Certificate
    </p>

    <p style="font-family: 'Times New Roman', Times, serif;">For your reference, we have included details on our Axiora Global Solutions Corporate Brochure, Entrepreneurship Program Presentation, and Webinar Poster upon request.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">We kindly request you to share this initiative with your students and encourage maximum participation. We would also be pleased to conduct an exclusive online/offline session for your institution based on your preferred date and time.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">We look forward to your positive response and collaborating with your institution in building a stronger startup and entrepreneurship culture among students.</p>

    <p style="margin-top: 24px; font-family: 'Times New Roman', Times, serif;">
      Best regards,<br />
      <strong>Axiora Global Solutions Pvt. Ltd.</strong><br />
      <strong>Email:</strong> contacts@axioraglobalsolutions.com<br />
      <strong>Phone:</strong> +91 77310 89602
    </p>
  </div>
</body>
</html>
HTML;
    }

    public static function getPersonalTemplateCollegeCollaboration(): string {
        return <<<'HTML'
<!DOCTYPE html>
<html>
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Strategic Collaboration Proposal — Axiora Pulse</title>
</head>
<body style="margin: 0; padding: 0; background-color: #ffffff; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1e293b;">
  <div style="width: 100%; padding: 8px 4px; font-size: 15px; line-height: 1.65; color: #1e293b;">
    <p style="margin-top: 0;">Dear {{first_name|Sir/Madam}},</p>

    <p>Greetings from Axiora Global Solutions Pvt. Ltd.</p>

    <p>Every college and university nurtures innovative minds. But how many promising student ideas actually become successful businesses?</p>

    <p>While educational institutions invest in innovation, entrepreneurship programmes and incubation centres, many aspiring student entrepreneurs still face critical challenges — limited access to continuous mentorship, lack of execution clarity, insufficient market guidance and difficulty accessing essential business resources.</p>

    <p>The real challenge is not generating more startup ideas. It is converting promising ideas into sustainable businesses.</p>

    <p style="font-weight: 600; margin: 18px 0 8px;">Introducing Axiora Pulse</p>
    <p>Axiora Pulse is an AI-powered entrepreneurship platform designed to provide 24/7 personalised AI mentorship, business execution guidance and business resource support across all 10 critical stages — from Idea Validation to Scale.</p>

    <p style="font-weight: 600; margin: 18px 0 8px;">How Axiora Pulse Bridges the Gap:</p>
    <ul style="padding-left: 20px; margin: 0 0 16px;">
      <li style="margin-bottom: 6px;"><strong>24/7 AI Mentorship:</strong> Personalised guidance, strategic direction and decision-making support throughout the entrepreneurial journey.</li>
      <li style="margin-bottom: 6px;"><strong>Business Resource Support:</strong> Helping students access the right technical expertise, skilled talent, product development support, industry connections, market reach and essential resources to transform innovative ideas into market-ready startups.</li>
      <li style="margin-bottom: 6px;"><strong>End-to-End Startup Guidance:</strong> Structured support covering idea validation, market research, financial planning, MVP development, business setup, go-to-market, launch, profitability and scale.</li>
    </ul>

    <p style="font-weight: 600; margin: 18px 0 8px;">Strategic Benefits for Your Institution</p>
    <p style="margin-top: 0;">Integrating Axiora Pulse into your entrepreneurship and incubation ecosystem can help your institution:</p>
    <ul style="padding-left: 20px; margin: 0 0 16px;">
      <li style="margin-bottom: 6px;"><strong>Improve Startup Conversion:</strong> Enable more students to progress from innovative ideas to execution-ready startups.</li>
      <li style="margin-bottom: 6px;"><strong>Strengthen Incubation Capabilities:</strong> Extend structured mentorship and resource support beyond physical infrastructure and scheduled sessions.</li>
      <li style="margin-bottom: 6px;"><strong>Enhance Institutional Reputation:</strong> Build recognition as an institution that develops entrepreneurs, innovators and future business leaders.</li>
      <li style="margin-bottom: 6px;"><strong>Improve Measurable Outcomes:</strong> Track entrepreneurial participation, idea validation, startup readiness and business development progress.</li>
      <li style="margin-bottom: 6px;"><strong>Create Long-Term Institutional Value:</strong> Strengthen avenues for startup success stories, alumni entrepreneurship, industry collaborations and innovation-driven institutional leadership.</li>
    </ul>

    <p style="font-weight: 600; margin: 18px 0 8px;">Building the Next Generation of Entrepreneurs</p>
    <p>Tomorrow's successful startups, industry leaders and globally recognised businesses can emerge from any institution that provides the right entrepreneurial ecosystem today.</p>

    <p>The student idea supported today could become tomorrow's successful enterprise — creating employment, driving innovation and building a lasting institutional legacy.</p>

    <p>Axiora Pulse aims to bridge the gap between academic innovation and real-world business execution.</p>

    <p>We would welcome the privilege to present a live product demonstration and explore a suitable institutional partnership or pilot programme to strengthen your entrepreneurship ecosystem.</p>

    <p>Kindly share a convenient date and time for a product demonstration with your incubation, innovation or institutional leadership team.</p>

    <p>We look forward to exploring a meaningful, long-term collaboration.</p>

    <p style="margin-top: 24px;">
      Best regards,<br />
      <strong>Axiora Global Solutions Pvt. Ltd.</strong><br />
      Email: contacts@axioraglobalsolutions.com<br />
      Phone: +91 77310 89602
    </p>
  </div>
</body>
</html>
HTML;
    }

    public static function getPersonalTemplateInfluencerCollaboration(): string {
        return <<<'HTML'
<!DOCTYPE html>
<html>
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Collaboration Proposal with Axiora Pulse</title>
  <style type="text/css">
    body, div, p, ul, ol, li, strong, span, a {
      font-family: 'Times New Roman', Times, serif !important;
      overflow-wrap: break-word;
      word-wrap: break-word;
    }
  </style>
</head>
<body style="margin: 0; padding: 0; width: 100% !important; background-color: #ffffff; font-family: 'Times New Roman', Times, serif; color: #1e293b; -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%;">
  <div style="width: 100%; max-width: 100%; box-sizing: border-box; margin: 0; padding: 12px 10px; font-family: 'Times New Roman', Times, serif; font-size: 16px; line-height: 1.65; color: #1e293b; white-space: normal; word-wrap: break-word; overflow-wrap: break-word;">
    <p style="margin-top: 0; font-family: 'Times New Roman', Times, serif;">Dear {{first_name|Sir/Madam}},</p>

    <p style="font-family: 'Times New Roman', Times, serif;">Greetings from <strong>Axiora Global Solutions Pvt. Ltd.</strong></p>

    <p style="font-family: 'Times New Roman', Times, serif;">We are building <strong>Axiora Pulse</strong> with a larger mission — to help aspiring entrepreneurs, startup founders and business owners move forward with the right clarity, guidance, resources and direction.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">Many businesses struggle not because of a lack of ambition, but because of wrong decisions, poor validation, cash burn, limited mentorship, lack of essential business resources and weak execution.</p>

    <p style="font-family: 'Times New Roman', Times, serif;"><strong>That is where Axiora Pulse comes in.</strong></p>

    <p style="font-family: 'Times New Roman', Times, serif;">Through <strong>Arya</strong>, our <strong>24/7 AI Mentor</strong>, and integrated <strong>Business Resource Support</strong>, Axiora Pulse aims to support entrepreneurs across all <strong>10 critical business stages — from Idea Validation to Scale</strong> — providing personalised mentorship, practical execution guidance and access to essential business expertise and resources.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">This is more than a product. It is a mission to help create more entrepreneurs, stronger businesses, employment avenues and greater economic contribution.</p>

    <p style="font-family: 'Times New Roman', Times, serif;"><strong>We invite you to become part of this mission.</strong></p>

    <p style="margin: 18px 0 8px; font-family: 'Times New Roman', Times, serif;"><strong>As an Axiora Pulse Partner, you can:</strong></p>
    <ul style="padding-left: 20px; margin: 0 0 16px; max-width: 100%; box-sizing: border-box; font-family: 'Times New Roman', Times, serif;">
      <li style="margin-bottom: 5px;">Add meaningful value to your followers and community.</li>
      <li style="margin-bottom: 5px;">Help aspiring founders access AI mentorship, business guidance and essential resources.</li>
      <li style="margin-bottom: 5px;">Offer your audience dedicated partner benefits.</li>
      <li style="margin-bottom: 5px;">Earn recurring partner revenue from eligible referred customers.</li>
      <li style="margin-bottom: 5px;">Track referrals, conversions and earnings through our partnership model.</li>
      <li style="margin-bottom: 5px;">Build a long-term association beyond one-time promotions.</li>
    </ul>

    <p style="font-family: 'Times New Roman', Times, serif;">Your influence can help someone move from:<br />
    <strong>“I want to start”</strong> &rarr; <strong>“I know what to do”</strong> &rarr; <strong>“I have the right support”</strong> &rarr; <strong>“I am building and scaling.”</strong></p>

    <p style="font-family: 'Times New Roman', Times, serif;">Your audience gains guidance and resources. You create <strong>impact and recurring revenue</strong>. Together, we help build tomorrow's entrepreneurs.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">If this vision connects with you, please reply with your contact number and convenient time.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">We would be pleased to arrange a brief call and product demonstration to discuss the collaboration model, partner benefits and revenue partnership.</p>

    <p style="margin-top: 24px; font-family: 'Times New Roman', Times, serif;">
      Best regards,<br />
      <strong>Axiora Global Solutions Pvt. Ltd.</strong><br />
      <strong>Email:</strong> contacts@axioraglobalsolutions.com<br />
      <strong>Phone:</strong> +91 77310 89602
    </p>
  </div>
</body>
</html>
HTML;
    }

    public static function getPersonalTemplateWorkshopInvite(): string {
        return <<<'HTML'
<!DOCTYPE html>
<html>
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Startup &amp; Business Session — From Idea Validation to Scale</title>
  <style type="text/css">
    body, div, p, ul, ol, li, strong, span, a {
      font-family: 'Times New Roman', Times, serif !important;
      overflow-wrap: break-word;
      word-wrap: break-word;
    }
  </style>
</head>
<body style="margin: 0; padding: 0; width: 100% !important; background-color: #ffffff; font-family: 'Times New Roman', Times, serif; color: #1e293b; -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%;">
  <div style="width: 100%; max-width: 100%; box-sizing: border-box; margin: 0; padding: 12px 10px; font-family: 'Times New Roman', Times, serif; font-size: 16px; line-height: 1.65; color: #1e293b; white-space: normal; word-wrap: break-word; overflow-wrap: break-word;">
    <p style="margin-top: 0; font-family: 'Times New Roman', Times, serif;">Hi {{first_name|there}},</p>

    <p style="font-family: 'Times New Roman', Times, serif;">Every great business begins with a strong vision, yet without structured direction even promising ideas can struggle to gain real traction.</p>

    <p style="margin: 16px 0 8px; font-family: 'Times New Roman', Times, serif;"><strong>If you are currently working through any of these questions:</strong></p>
    <ul style="padding-left: 20px; margin: 0 0 16px; max-width: 100%; box-sizing: border-box; font-family: 'Times New Roman', Times, serif;">
      <li style="margin-bottom: 5px;">Looking to start a venture and mapping out the right first steps</li>
      <li style="margin-bottom: 5px;">Testing whether a business concept has genuine market demand</li>
      <li style="margin-bottom: 5px;">Carefully planning capital before committing major investments</li>
      <li style="margin-bottom: 5px;">Operating an early business and seeking predictable customer growth</li>
      <li style="margin-bottom: 5px;">Looking for structured mentorship on what stage to focus on next</li>
    </ul>

    <p style="font-family: 'Times New Roman', Times, serif;">Our team at <strong>Axiora Global Solutions</strong> is hosting an interactive session: <strong>Startup &amp; Business Session — From Idea Validation to Scale</strong>.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">Every venture moves through <strong>10 distinct stages</strong>. During this practical walkthrough, we will share frameworks to help you:</p>
    <p style="margin: 14px 0 8px; font-family: 'Times New Roman', Times, serif;"><strong>What You Will Learn:</strong></p>
    <ol style="padding-left: 20px; margin: 0 0 18px; max-width: 100%; box-sizing: border-box; font-family: 'Times New Roman', Times, serif;">
      <li style="margin-bottom: 5px;">Validate your concept and customer problem before heavy build-out.</li>
      <li style="margin-bottom: 5px;">Evaluate your target audience, real demand, and market positioning.</li>
      <li style="margin-bottom: 5px;">Structure your financial runway, capital budget, and business model.</li>
      <li style="margin-bottom: 5px;">Translate ideas into a clear, actionable execution roadmap.</li>
      <li style="margin-bottom: 5px;">Build repeatable channels for customer acquisition and revenue growth.</li>
      <li style="margin-bottom: 5px;">Identify your current business stage and prioritize your immediate next steps.</li>
    </ol>

    <p style="font-family: 'Times New Roman', Times, serif;">Whether you are a student, working professional, aspiring entrepreneur, startup founder, or business owner, the discussion provides a realistic roadmap for more confident decision-making.</p>

    <p style="font-family: 'Times New Roman', Times, serif;"><strong>Session Access:</strong> If you plan to attend, you can confirm your seat here: <a href="https://forms.office.com/r/zGPmq1YAaJ" target="_blank" style="color: #1e40af; text-decoration: underline; font-family: 'Times New Roman', Times, serif; word-break: break-word; overflow-wrap: break-word;"><strong>Confirm Workshop Attendance</strong></a>.</p>

    <p style="font-family: 'Times New Roman', Times, serif;">Feel free to share this note with colleagues or fellow founders who might find it helpful. If you have any questions about the agenda or timing, just reply directly to this email.</p>

    <p style="margin-top: 24px; font-family: 'Times New Roman', Times, serif;">
      Best regards,<br />
      <strong>Axiora Global Solutions Pvt. Ltd.</strong><br />
      <strong>Email:</strong> contacts@axioraglobalsolutions.com<br />
      <strong>Phone:</strong> +91 77310 89602
    </p>
  </div>
</body>
</html>
HTML;
    }

    /**
     * Workshop personal outreach variant including both the attendance confirmation link
     * and the Founders WhatsApp Community link in clean, responsive Times New Roman formatting.
     */
    public static function getPersonalTemplateWorkshopInviteWithBothLinks(): string {
        $base = self::getPersonalTemplateWorkshopInvite();
        $singleAnchor = '<p style="font-family: \'Times New Roman\', Times, serif;"><strong>Session Access:</strong> If you plan to attend, you can confirm your seat here: <a href="https://forms.office.com/r/zGPmq1YAaJ" target="_blank" style="color: #1e40af; text-decoration: underline; font-family: \'Times New Roman\', Times, serif; word-break: break-word; overflow-wrap: break-word;"><strong>Confirm Workshop Attendance</strong></a>.</p>';
        $bothAnchors  = $singleAnchor . "\n\n    " . '<p style="font-family: \'Times New Roman\', Times, serif;"><strong>Founders WhatsApp Community:</strong> You are also welcome to <a href="https://chat.whatsapp.com/LXAaBAkSmNy15ri3bRgNhM" target="_blank" style="color: #1e40af; text-decoration: underline; font-family: \'Times New Roman\', Times, serif; word-break: break-word; overflow-wrap: break-word;"><strong>join our WhatsApp group</strong></a> for session updates and entrepreneurship notes.</p>';
        return str_replace($singleAnchor, $bothAnchors, $base);
    }
}
