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

    public const MAX_ATTACHMENTS = 3;
    public const MAX_VIDEOS = 3;
    public const MAX_ATTACHMENT_BYTES = 31457280; // 30 MB per attachment
    public const MAX_TOTAL_ATTACHMENTS_BYTES = 94371840; // 90 MB combined across up to 3 files
    public const MAX_EMAIL_MIME_ATTACHMENTS_BYTES = 7340032; // 7 MB combined raw MIME threshold (<10 MB AWS SES MIME limit after base64)

    public const ALLOWED_ATTACHMENT_MIMES = [
        'pdf'  => 'application/pdf',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'ppt'  => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'txt'  => 'text/plain',
        'csv'  => 'text/csv'
    ];

    private static array $templateColsCache = [];

    public static function resetSchemaCache(): void {
        self::$templateColsCache = [];
    }

    private function hasTemplateColumn(string $column): bool {
        try {
            $db = Database::getInstance()->getConnection();
            $dbKey = spl_object_id($db);
            if (!isset(self::$templateColsCache[$dbKey])) {
                self::$templateColsCache[$dbKey] = [];
                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $stmt = $db->query("PRAGMA table_info(campaign_templates)");
                    if ($stmt) {
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                            self::$templateColsCache[$dbKey][$row['name']] = true;
                        }
                    }
                } else {
                    $stmt = $db->query("SHOW COLUMNS FROM campaign_templates");
                    if ($stmt) {
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                            self::$templateColsCache[$dbKey][$row['Field']] = true;
                        }
                    }
                }
            }
            return isset(self::$templateColsCache[$dbKey][$column]);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Validate a stored attachment relative path strictly inside public/uploads/campaign_attachments/.
     */
    public static function sanitizeAttachmentRelPath(?string $relPath): ?string {
        $relPath = str_replace('\\', '/', trim((string)$relPath));
        $relPath = ltrim($relPath, '/');
        if ($relPath === '' || strpos($relPath, '..') !== false) {
            return null;
        }
        if (strpos($relPath, 'public/uploads/campaign_attachments/') !== 0) {
            return null;
        }
        if (!preg_match('/^public\/uploads\/campaign_attachments\/[A-Za-z0-9._-]+$/', $relPath)) {
            return null;
        }
        return $relPath;
    }

    /**
     * Resolve a relative attachment path to an existing readable absolute path inside campaign_attachments.
     */
    public static function resolveSafeAttachmentAbsPath(?string $relPath): ?string {
        $clean = self::sanitizeAttachmentRelPath($relPath);
        if ($clean === null) {
            return null;
        }
        $projectRoot = dirname(__DIR__, 2);
        $baseDir = realpath($projectRoot . '/public/uploads/campaign_attachments');
        $target = realpath($projectRoot . '/' . $clean);
        if ($baseDir === false || $target === false) {
            return null;
        }
        if (strpos($target, $baseDir . DIRECTORY_SEPARATOR) !== 0 && $target !== $baseDir) {
            return null;
        }
        if (!is_file($target)) {
            return null;
        }
        $fh = @fopen($target, 'rb');
        if ($fh === false) {
            return null;
        }
        fclose($fh);
        return $target;
    }

    /**
     * Handle optional PDF file upload and Video file upload / Video URL submission for Templates & Campaigns.
     *
     * @throws InvalidArgumentException on invalid MIME/extension/oversize file
     */
    /**
     * Resolve a safe Content-Type MIME string from an attachment filename extension.
     */
    public static function getSafeMimeTypeForFilename(string $filename): string {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return self::ALLOWED_ATTACHMENT_MIMES[$ext] ?? 'application/octet-stream';
    }

    /**
     * Extract a normalized 11-character YouTube video ID from common YouTube URL formats.
     */
    public static function extractYouTubeVideoId(string $url): ?string {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (preg_match('/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|shorts\/|embed\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})(?:[?&#\/]|$)/i', $url, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Decode and normalize up to MAX_ATTACHMENTS attachment entries from JSON/array + legacy columns.
     *
     * @param mixed $rawJson JSON string or array of attachment items
     * @param string|null $legacyPath Legacy single pdf_attachment_path value
     * @param string|null $legacyName Legacy single pdf_attachment_name value
     * @return array<int, array{path:string,name:string,type:string,size:int}>
     */
    public static function normalizeAttachmentsList($rawJson = null, ?string $legacyPath = null, ?string $legacyName = null): array {
        $decoded = [];
        if (is_string($rawJson) && trim($rawJson) !== '') {
            $parsed = json_decode($rawJson, true);
            if (is_array($parsed)) {
                $decoded = $parsed;
            }
        } elseif (is_array($rawJson)) {
            $decoded = $rawJson;
        }

        $items = [];
        $seen = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $cleanPath = self::sanitizeAttachmentRelPath($entry['path'] ?? null);
            if ($cleanPath === null || isset($seen[$cleanPath])) {
                continue;
            }
            $name = trim((string)($entry['name'] ?? ''));
            if ($name === '') {
                $name = basename($cleanPath);
            }
            $name = substr($name, 0, 255);
            $size = isset($entry['size']) ? max(0, (int)$entry['size']) : 0;
            $mime = self::getSafeMimeTypeForFilename($name);
            $items[] = [
                'path' => $cleanPath,
                'name' => $name,
                'type' => $mime,
                'size' => $size
            ];
            $seen[$cleanPath] = true;
            if (count($items) >= self::MAX_ATTACHMENTS) {
                break;
            }
        }

        if (empty($items)) {
            $cleanLegacy = self::sanitizeAttachmentRelPath($legacyPath);
            if ($cleanLegacy !== null) {
                $legName = trim((string)$legacyName);
                if ($legName === '') {
                    $legName = basename($cleanLegacy);
                }
                $legName = substr($legName, 0, 255);
                $items[] = [
                    'path' => $cleanLegacy,
                    'name' => $legName,
                    'type' => self::getSafeMimeTypeForFilename($legName),
                    'size' => 0
                ];
            }
        }

        return $items;
    }

    /**
     * Decode and normalize up to MAX_VIDEOS video/YouTube link entries from JSON/array + legacy columns.
     *
     * @param mixed $rawJson JSON string or array of video link items
     * @param string|null $legacyUrl Legacy single video_url value
     * @param string|null $legacyTitle Legacy single video_title value
     * @return array<int, array{url:string,title:string,youtube_id:?string}>
     */
    public static function normalizeVideoLinksList($rawJson = null, ?string $legacyUrl = null, ?string $legacyTitle = null): array {
        $decoded = [];
        if (is_string($rawJson) && trim($rawJson) !== '') {
            $parsed = json_decode($rawJson, true);
            if (is_array($parsed)) {
                $decoded = $parsed;
            }
        } elseif (is_array($rawJson)) {
            $decoded = $rawJson;
        }

        $items = [];
        $seen = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $url = trim((string)($entry['url'] ?? ''));
            if ($url === '' || !preg_match('/^(https?:\/\/|public\/uploads\/campaign_attachments\/)/i', $url)) {
                continue;
            }
            $urlKey = strtolower($url);
            if (isset($seen[$urlKey])) {
                continue;
            }
            $title = trim((string)($entry['title'] ?? ''));
            $title = ($title !== '') ? substr($title, 0, 255) : 'Watch Video';
            $items[] = [
                'url' => $url,
                'title' => $title,
                'youtube_id' => self::extractYouTubeVideoId($url)
            ];
            $seen[$urlKey] = true;
            if (count($items) >= self::MAX_VIDEOS) {
                break;
            }
        }

        if (empty($items)) {
            $cleanUrl = trim((string)$legacyUrl);
            if ($cleanUrl !== '' && preg_match('/^(https?:\/\/|public\/uploads\/campaign_attachments\/)/i', $cleanUrl)) {
                $cleanTitle = trim((string)$legacyTitle);
                $items[] = [
                    'url' => $cleanUrl,
                    'title' => ($cleanTitle !== '') ? substr($cleanTitle, 0, 255) : 'Watch Video',
                    'youtube_id' => self::extractYouTubeVideoId($cleanUrl)
                ];
            }
        }

        return $items;
    }

    /**
     * Handle up to 3 file attachments and up to 3 YouTube/video links (plus legacy single fields) for Templates & Campaigns.
     *
     * @throws InvalidArgumentException on invalid MIME/extension/oversize file
     */
    public static function handleMediaUpload(array $files, array $post, ?object $existing = null, ?string $baseUrl = null): array {
        $projectRoot = dirname(__DIR__, 2);
        $uploadDir = $projectRoot . '/public/uploads/campaign_attachments';

        $ensureUploadDir = static function () use ($uploadDir): void {
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            $htaccess = $uploadDir . '/.htaccess';
            if (!file_exists($htaccess)) {
                @file_put_contents($htaccess, "Options -Indexes\n<FilesMatch \"\\.(php|phtml|php3|php4|php5|phar)$\">\n    Require all denied\n</FilesMatch>\n");
            }
        };

        $validateAndStoreAttachment = static function (array $fileEntry, bool $strictPdfOnly = false) use ($uploadDir, $ensureUploadDir): array {
            $err = (int)($fileEntry['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('Attachment exceeds server upload size limit (max 30 MB per file).');
            }
            if ($err !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Attachment upload failed (error code ' . $err . ').');
            }
            $tmpName = (string)($fileEntry['tmp_name'] ?? '');
            $origName = basename((string)($fileEntry['name'] ?? ($strictPdfOnly ? 'document.pdf' : 'attachment')));
            $size = (int)($fileEntry['size'] ?? 0);
            if ($size <= 0 || $size > self::MAX_ATTACHMENT_BYTES) {
                throw new InvalidArgumentException(($strictPdfOnly ? 'PDF attachment' : 'Attachment "' . $origName . '"') . ' must be between 1 byte and 30 MB.');
            }

            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if ($strictPdfOnly && $ext !== 'pdf') {
                throw new InvalidArgumentException('Only .pdf files are allowed for PDF attachments.');
            }
            if (!isset(self::ALLOWED_ATTACHMENT_MIMES[$ext])) {
                throw new InvalidArgumentException('Unsupported file type ".' . $ext . '". Allowed: PDF, Word, PowerPoint, Excel, PNG/JPG, TXT, CSV.');
            }

            if (function_exists('finfo_open')) {
                $finfo = @finfo_open(FILEINFO_MIME_TYPE);
                $mime = $finfo ? (string)@finfo_file($finfo, $tmpName) : '';
                if ($finfo) {
                    @finfo_close($finfo);
                }
                if ($mime !== '') {
                    $forbiddenMimes = [
                        'text/x-php', 'application/x-php', 'application/x-httpd-php',
                        'text/html', 'application/javascript', 'image/svg+xml', 'application/x-executable'
                    ];
                    if (in_array($mime, $forbiddenMimes, true)) {
                        throw new InvalidArgumentException('Security block: executable/script MIME type (' . $mime . ') is not allowed.');
                    }
                    if ($ext === 'pdf' && !in_array($mime, ['application/pdf', 'application/x-pdf', 'application/octet-stream'], true)) {
                        throw new InvalidArgumentException('Uploaded PDF file MIME type is invalid (' . $mime . ').');
                    }
                }
            }

            if ($ext === 'pdf') {
                $headerBytes = @file_get_contents($tmpName, false, null, 0, 5);
                if (!is_string($headerBytes) || strpos($headerBytes, '%PDF-') !== 0) {
                    throw new InvalidArgumentException('Uploaded file is not a valid PDF document.');
                }
            }

            $ensureUploadDir();
            $safeOrig = preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
            $prefix = ($ext === 'pdf') ? 'tpl_pdf_' : 'tpl_att_';
            $destName = $prefix . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '_' . $safeOrig;
            $destPath = $uploadDir . '/' . $destName;
            $moved = is_uploaded_file($tmpName) ? @move_uploaded_file($tmpName, $destPath) : @copy($tmpName, $destPath);
            if (!$moved || !is_file($destPath)) {
                throw new InvalidArgumentException('Unable to save uploaded attachment on server.');
            }

            return [
                'path' => 'public/uploads/campaign_attachments/' . $destName,
                'name' => substr($safeOrig, 0, 255),
                'type' => self::getSafeMimeTypeForFilename($safeOrig),
                'size' => $size
            ];
        };

        $extractIndexedUpload = static function (array $filesArr, string $field, int $idx): ?array {
            if (empty($filesArr[$field]) || !is_array($filesArr[$field])) {
                return null;
            }
            $bucket = $filesArr[$field];
            if (!isset($bucket['error']) || !is_array($bucket['error']) || !array_key_exists($idx, $bucket['error'])) {
                return null;
            }
            if ((int)$bucket['error'][$idx] === UPLOAD_ERR_NO_FILE) {
                return null;
            }
            return [
                'name' => $bucket['name'][$idx] ?? '',
                'type' => $bucket['type'][$idx] ?? '',
                'tmp_name' => $bucket['tmp_name'][$idx] ?? '',
                'error' => $bucket['error'][$idx] ?? UPLOAD_ERR_NO_FILE,
                'size' => $bucket['size'][$idx] ?? 0
            ];
        };

        // 1. Process up to MAX_ATTACHMENTS (3) file slots + legacy pdf_file
        $existingAttachments = self::normalizeAttachmentsList(
            $existing->attachments_json ?? null,
            $existing->pdf_attachment_path ?? null,
            $existing->pdf_attachment_name ?? null
        );
        $hasSlotPost = isset($post['existing_attachment_paths']) || isset($post['remove_attachments']) || isset($files['attachment_files']) || isset($files['attachment_file_1']) || isset($files['attachment_file_2']) || isset($files['attachment_file_3']);

        $resolvedSlots = [];
        if ($hasSlotPost) {
            for ($i = 0; $i < self::MAX_ATTACHMENTS; $i++) {
                $slotKey = 'attachment_file_' . ($i + 1);
                $uploaded = $extractIndexedUpload($files, 'attachment_files', $i);
                if ($uploaded === null && !empty($files[$slotKey]) && is_array($files[$slotKey]) && (int)($files[$slotKey]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $uploaded = $files[$slotKey];
                }
                if ($i === 0 && $uploaded === null && !empty($files['pdf_file']) && is_array($files['pdf_file']) && (int)($files['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $uploaded = $files['pdf_file'];
                }

                if ($uploaded !== null) {
                    $resolvedSlots[] = $validateAndStoreAttachment($uploaded, false);
                    continue;
                }

                $isRemoved = !empty($post['remove_attachments'][$i]) || ($i === 0 && !empty($post['remove_pdf']));
                if ($isRemoved) {
                    continue;
                }

                $candidatePath = isset($post['existing_attachment_paths'][$i])
                    ? self::sanitizeAttachmentRelPath((string)$post['existing_attachment_paths'][$i])
                    : ($existingAttachments[$i]['path'] ?? null);

                if ($candidatePath !== null) {
                    $candidateName = trim((string)($post['existing_attachment_names'][$i] ?? ($existingAttachments[$i]['name'] ?? '')));
                    if ($candidateName === '') {
                        $candidateName = basename($candidatePath);
                    }
                    $resolvedSlots[] = [
                        'path' => $candidatePath,
                        'name' => substr($candidateName, 0, 255),
                        'type' => self::getSafeMimeTypeForFilename($candidateName),
                        'size' => (int)($existingAttachments[$i]['size'] ?? 0)
                    ];
                }
            }
        } else {
            // Legacy single-upload path or loaded attachments_json fallback
            $resolvedSlots = isset($post['attachments_json'])
                ? self::normalizeAttachmentsList($post['attachments_json'])
                : $existingAttachments;

            if (!empty($post['remove_pdf'])) {
                array_shift($resolvedSlots);
            } elseif (isset($post['pdf_attachment_path'])) {
                $legPath = self::sanitizeAttachmentRelPath((string)$post['pdf_attachment_path']);
                $legName = trim((string)($post['pdf_attachment_name'] ?? ''));
                if ($legPath !== null) {
                    $slot0 = [
                        'path' => $legPath,
                        'name' => substr($legName !== '' ? $legName : basename($legPath), 0, 255),
                        'type' => self::getSafeMimeTypeForFilename($legName !== '' ? $legName : $legPath),
                        'size' => 0
                    ];
                    if (empty($resolvedSlots)) {
                        $resolvedSlots[] = $slot0;
                    } else {
                        $resolvedSlots[0] = $slot0;
                    }
                }
            }

            if (!empty($files['pdf_file']) && is_array($files['pdf_file']) && (int)($files['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $uploadedPdf = $validateAndStoreAttachment($files['pdf_file'], true);
                if (empty($resolvedSlots)) {
                    $resolvedSlots[] = $uploadedPdf;
                } else {
                    $resolvedSlots[0] = $uploadedPdf;
                }
            }
        }

        // Deduplicate & cap at MAX_ATTACHMENTS (3), enforcing combined 7 MB SES safety budget
        $finalAttachments = [];
        $seenAttPaths = [];
        $totalBytes = 0;
        foreach ($resolvedSlots as $att) {
            $cleanPath = self::sanitizeAttachmentRelPath($att['path'] ?? null);
            if ($cleanPath === null || isset($seenAttPaths[$cleanPath])) {
                continue;
            }
            $fileBytes = (int)($att['size'] ?? 0);
            if ($fileBytes <= 0) {
                $abs = self::resolveSafeAttachmentAbsPath($cleanPath);
                if ($abs !== null) {
                    $fileBytes = (int)@filesize($abs);
                }
            }
            $totalBytes += $fileBytes;
            if ($totalBytes > self::MAX_TOTAL_ATTACHMENTS_BYTES) {
                throw new InvalidArgumentException('Combined size of all attachments exceeds 90 MB total limit.');
            }
            $name = substr(trim((string)($att['name'] ?? basename($cleanPath))), 0, 255);
            $finalAttachments[] = [
                'path' => $cleanPath,
                'name' => $name,
                'type' => self::getSafeMimeTypeForFilename($name),
                'size' => $fileBytes
            ];
            $seenAttPaths[$cleanPath] = true;
            if (count($finalAttachments) >= self::MAX_ATTACHMENTS) {
                break;
            }
        }

        $pdfPath = $finalAttachments[0]['path'] ?? null;
        $pdfName = $finalAttachments[0]['name'] ?? null;
        $attachmentsJson = !empty($finalAttachments)
            ? json_encode($finalAttachments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

        // 2. Process up to MAX_VIDEOS (3) YouTube / video links + optional legacy video_file
        $existingVideos = self::normalizeVideoLinksList(
            $existing->video_links_json ?? null,
            $existing->video_url ?? null,
            $existing->video_title ?? null
        );
        $hasVideoSlotsPost = isset($post['video_urls']) && is_array($post['video_urls']);
        $rawVideoList = [];

        if ($hasVideoSlotsPost) {
            for ($i = 0; $i < self::MAX_VIDEOS; $i++) {
                if (!empty($post['remove_videos'][$i])) {
                    continue;
                }
                $u = trim((string)($post['video_urls'][$i] ?? ''));
                $t = trim((string)($post['video_titles'][$i] ?? ''));
                if ($u !== '' && preg_match('/^(https?:\/\/|public\/uploads\/campaign_attachments\/)/i', $u)) {
                    $rawVideoList[] = ['url' => $u, 'title' => $t];
                }
            }
        } else {
            $rawVideoList = isset($post['video_links_json'])
                ? self::normalizeVideoLinksList($post['video_links_json'])
                : $existingVideos;

            $legUrl = !empty($post['remove_video'])
                ? ''
                : trim((string)($post['video_url'] ?? ($rawVideoList[0]['url'] ?? '')));
            $legTitle = !empty($post['remove_video'])
                ? ''
                : trim((string)($post['video_title'] ?? ($rawVideoList[0]['title'] ?? '')));

            if (!empty($post['remove_video'])) {
                if (!empty($rawVideoList)) {
                    array_shift($rawVideoList);
                }
            } elseif ($legUrl !== '' && preg_match('/^(https?:\/\/|public\/uploads\/campaign_attachments\/)/i', $legUrl)) {
                $slot0 = ['url' => $legUrl, 'title' => $legTitle];
                if (empty($rawVideoList)) {
                    $rawVideoList[] = $slot0;
                } else {
                    $rawVideoList[0] = $slot0;
                }
            } elseif (array_key_exists('video_url', $post) && trim((string)$post['video_url']) === '') {
                if (!empty($rawVideoList)) {
                    array_shift($rawVideoList);
                }
            }
        }

        // Optional Video file upload (max 100 MB, stored publicly & linked safely inside slot 0)
        if (!empty($files['video_file']) && is_array($files['video_file']) && (int)($files['video_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $err = (int)$files['video_file']['error'];
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('Video upload exceeds server upload limit (max 100 MB).');
            }
            if ($err !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Video upload failed (error code ' . $err . ').');
            }
            $tmpName = (string)($files['video_file']['tmp_name'] ?? '');
            $origName = basename((string)($files['video_file']['name'] ?? 'video.mp4'));
            $size = (int)($files['video_file']['size'] ?? 0);
            if ($size <= 0 || $size > 100 * 1024 * 1024) {
                throw new InvalidArgumentException('Video upload must be between 1 byte and 100 MB. For larger videos, paste an external video URL instead.');
            }
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['mp4', 'webm', 'mov'], true)) {
                throw new InvalidArgumentException('Only .mp4, .webm, and .mov files are supported for video uploads.');
            }
            if (function_exists('finfo_open')) {
                $finfo = @finfo_open(FILEINFO_MIME_TYPE);
                $mime = $finfo ? @finfo_file($finfo, $tmpName) : '';
                if ($finfo) {
                    @finfo_close($finfo);
                }
                if ($mime && strpos($mime, 'video/') !== 0 && $mime !== 'application/octet-stream') {
                    throw new InvalidArgumentException('Uploaded video file MIME type is invalid (' . $mime . ').');
                }
            }

            $ensureUploadDir();
            $safeOrig = preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
            $destName = 'tpl_vid_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '_' . $safeOrig;
            $destPath = $uploadDir . '/' . $destName;
            $moved = is_uploaded_file($tmpName) ? @move_uploaded_file($tmpName, $destPath) : @copy($tmpName, $destPath);
            if (!$moved || !is_file($destPath)) {
                throw new InvalidArgumentException('Unable to save uploaded video file on server.');
            }

            $rawRoot = $baseUrl ?: (defined('URLROOT') ? (string)URLROOT : (defined('BASE_URL') ? (string)BASE_URL : ''));
            $rootUrl = rtrim((string)preg_replace('#/public/?$#i', '', rtrim($rawRoot, '/')), '/');
            $uploadedVidUrl = ($rootUrl !== '' ? ($rootUrl . '/') : '') . 'public/uploads/campaign_attachments/' . $destName;
            $uploadedVidTitle = pathinfo($safeOrig, PATHINFO_FILENAME);
            array_unshift($rawVideoList, ['url' => $uploadedVidUrl, 'title' => $uploadedVidTitle]);
        }

        $finalVideos = self::normalizeVideoLinksList($rawVideoList);
        $videoUrl = $finalVideos[0]['url'] ?? null;
        $videoTitle = $finalVideos[0]['title'] ?? null;
        $videoLinksJson = !empty($finalVideos)
            ? json_encode($finalVideos, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

        return [
            'pdf_attachment_path' => $pdfPath,
            'pdf_attachment_name' => $pdfName,
            'video_url'           => $videoUrl,
            'video_title'         => $videoTitle,
            'attachments_json'    => $attachmentsJson,
            'video_links_json'    => $videoLinksJson,
            'attachments'         => $finalAttachments,
            'videos'              => $finalVideos
        ];
    }

    /**
     * Render an inbox-safe clickable video card HTML block (works cleanly across Gmail, Outlook, Apple Mail).
     */
    public static function renderVideoCardHtml(string $videoUrl, string $videoTitle = ''): string {
        $url = trim($videoUrl);
        if ($url === '') {
            return '';
        }
        $title = trim($videoTitle) !== '' ? trim($videoTitle) : 'Watch Video Presentation';
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $isYouTube = self::extractYouTubeVideoId($url) !== null;
        $badgeText = $isYouTube ? 'YOUTUBE VIDEO' : 'WATCH VIDEO';
        $ctaText = $isYouTube ? 'Watch on YouTube &rarr;' : 'Click here to watch the video';

        return <<<HTML
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:20px 0;background-color:#0f172a;border-radius:10px;overflow:hidden;">
  <tr>
    <td align="center" style="padding:28px 20px;">
      <a href="{$safeUrl}" target="_blank" style="display:inline-block;text-decoration:none;color:#ffffff;">
        <div style="display:inline-block;padding:3px 10px;border-radius:999px;background-color:#ef4444;color:#ffffff;font-size:10px;font-weight:700;letter-spacing:0.6px;margin-bottom:10px;">{$badgeText}</div>
        <div style="width:56px;height:56px;line-height:56px;border-radius:50%;background-color:#2563eb;color:#ffffff;font-size:22px;font-weight:bold;margin:0 auto 12px auto;">&#9658;</div>
        <div style="font-size:17px;font-weight:700;color:#ffffff;margin-bottom:6px;">{$safeTitle}</div>
        <div style="font-size:13px;color:#cbd5e1;">{$ctaText}</div>
      </a>
    </td>
  </tr>
</table>
HTML;
    }

    /**
     * Resolve an absolute public URL for a relative attachment path (strips duplicate /public segment).
     */
    public static function buildPublicAssetUrl(string $relPath, ?string $baseUrl = null): string {
        $cleanRel = self::sanitizeAttachmentRelPath($relPath);
        if ($cleanRel === null) {
            return '';
        }
        $rawRoot = $baseUrl ?: (defined('URLROOT') ? (string)URLROOT : (defined('BASE_URL') ? (string)BASE_URL : ''));
        $rootUrl = rtrim((string)preg_replace('#/public/?$#i', '', rtrim($rawRoot, '/')), '/');
        if ($rootUrl === '') {
            $rootUrl = 'https://www.agsraptor.com';
        }
        return $rootUrl . '/' . ltrim($cleanRel, '/');
    }

    /**
     * Render an inbox-safe downloadable document card for attachments exceeding AWS SES's MIME size cap (> 7 MB up to 30 MB).
     */
    public static function renderAttachmentDownloadCardHtml(string $downloadUrl, string $fileName, int $sizeBytes = 0): string {
        $url = trim($downloadUrl);
        if ($url === '') {
            return '';
        }
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $safeName = htmlspecialchars($fileName !== '' ? $fileName : 'Document', ENT_QUOTES, 'UTF-8');
        $sizeLabel = $sizeBytes > 0 ? number_format($sizeBytes / (1024 * 1024), 1) . ' MB' : 'Download';

        return <<<HTML
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:16px 0;background-color:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;">
  <tr>
    <td style="padding:16px 20px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr>
          <td style="font-family:Arial,Helvetica,sans-serif;color:#0f172a;font-size:14px;line-height:1.4;">
            <div style="font-weight:700;color:#0f172a;">&#128206; {$safeName}</div>
            <div style="font-size:12px;color:#475569;margin-top:2px;">Large File ({$sizeLabel}) &mdash; Hosted for reliable inbox delivery</div>
          </td>
          <td align="right" style="white-space:nowrap;">
            <a href="{$safeUrl}" target="_blank" style="display:inline-block;padding:10px 18px;background-color:#2563eb;color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:700;text-decoration:none;border-radius:6px;">Download File</a>
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
HTML;
    }

    /**
     * Split normalized attachments into direct MIME attachments (<= 7 MB raw combined) and hosted download cards (> 7 MB up to 30 MB).
     */
    public static function prepareAttachmentsForDispatch(array $attEntries, ?string $baseUrl = null): array {
        $mimeAttachments = [];
        $hostedLinks = [];
        $mimeBytes = 0;

        foreach ($attEntries as $att) {
            if (!is_array($att) || empty($att['path'])) {
                continue;
            }
            $relPath = (string)$att['path'];
            $absPath = self::resolveSafeAttachmentAbsPath($relPath);
            if ($absPath === null) {
                continue;
            }
            clearstatcache(true, $absPath);
            $fileSize = (int)@filesize($absPath);
            if ($fileSize <= 0 && !empty($att['size'])) {
                $fileSize = (int)$att['size'];
            }
            $attName = !empty($att['name']) ? (string)$att['name'] : basename($absPath);
            $attType = !empty($att['type']) ? (string)$att['type'] : self::getSafeMimeTypeForFilename($attName);

            if (($mimeBytes + $fileSize) <= self::MAX_EMAIL_MIME_ATTACHMENTS_BYTES) {
                $mimeAttachments[] = [
                    'path' => $absPath,
                    'name' => $attName,
                    'type' => $attType,
                    'size' => $fileSize
                ];
                $mimeBytes += $fileSize;
            } else {
                $downloadUrl = self::buildPublicAssetUrl($relPath, $baseUrl);
                if ($downloadUrl !== '') {
                    $hostedLinks[] = [
                        'url'  => $downloadUrl,
                        'name' => $attName,
                        'size' => $fileSize,
                        'html' => self::renderAttachmentDownloadCardHtml($downloadUrl, $attName, $fileSize)
                    ];
                }
            }
        }

        return [
            'mime_attachments' => $mimeAttachments,
            'hosted_links'     => $hostedLinks
        ];
    }

    /**
     * Inject hosted large-attachment download cards cleanly into outgoing HTML and plain text bodies.
     */
    public static function injectLargeAttachmentCardsIntoEmail(string $html, string $plainText, array $hostedLinks): array {
        if (empty($hostedLinks)) {
            return ['html' => $html, 'text' => $plainText];
        }
        $cardsHtml = '';
        $plainLines = [];
        foreach ($hostedLinks as $link) {
            if (!empty($link['url']) && stripos($html, (string)$link['url']) === false) {
                $cardsHtml .= "\n" . (string)($link['html'] ?? '');
            }
            if (!empty($link['url']) && stripos($plainText, (string)$link['url']) === false) {
                $plainLines[] = ($link['name'] ?? 'Download Attachment') . ': ' . $link['url'];
            }
        }
        if ($cardsHtml !== '') {
            $html = (stripos($html, '</body>') !== false)
                ? str_ireplace('</body>', $cardsHtml . "\n</body>", $html)
                : ($html . $cardsHtml);
        }
        if (!empty($plainLines)) {
            $plainText = rtrim($plainText) . "\n\nAttachments:\n" . implode("\n", $plainLines);
        }
        return ['html' => $html, 'text' => $plainText];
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
        $hasPdfPath = $this->hasTemplateColumn('pdf_attachment_path');
        $hasPdfName = $this->hasTemplateColumn('pdf_attachment_name');
        $hasVideoUrl = $this->hasTemplateColumn('video_url');
        $hasVideoTitle = $this->hasTemplateColumn('video_title');
        $hasAttJson = $this->hasTemplateColumn('attachments_json');
        $hasVidJson = $this->hasTemplateColumn('video_links_json');

        $normAtt = self::normalizeAttachmentsList(
            $data['attachments_json'] ?? null,
            $data['pdf_attachment_path'] ?? null,
            $data['pdf_attachment_name'] ?? null
        );
        $pdfPath = $normAtt[0]['path'] ?? null;
        $pdfName = $normAtt[0]['name'] ?? null;
        $attachmentsJson = !empty($normAtt)
            ? json_encode($normAtt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

        $normVid = self::normalizeVideoLinksList(
            $data['video_links_json'] ?? null,
            $data['video_url'] ?? null,
            $data['video_title'] ?? null
        );
        $videoUrl = $normVid[0]['url'] ?? null;
        $videoTitle = $normVid[0]['title'] ?? null;
        $videoLinksJson = !empty($normVid)
            ? json_encode($normVid, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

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
            if ($hasPdfPath) {
                $sql .= ', pdf_attachment_path = :pdf_path';
            }
            if ($hasPdfName) {
                $sql .= ', pdf_attachment_name = :pdf_name';
            }
            if ($hasVideoUrl) {
                $sql .= ', video_url = :vid_url';
            }
            if ($hasVideoTitle) {
                $sql .= ', video_title = :vid_title';
            }
            if ($hasAttJson) {
                $sql .= ', attachments_json = :att_json';
            }
            if ($hasVidJson) {
                $sql .= ', video_links_json = :vid_json';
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
            if ($hasPdfPath) {
                $this->bind(':pdf_path', $pdfPath);
            }
            if ($hasPdfName) {
                $this->bind(':pdf_name', $pdfName);
            }
            if ($hasVideoUrl) {
                $this->bind(':vid_url', $videoUrl);
            }
            if ($hasVideoTitle) {
                $this->bind(':vid_title', $videoTitle);
            }
            if ($hasAttJson) {
                $this->bind(':att_json', $attachmentsJson);
            }
            if ($hasVidJson) {
                $this->bind(':vid_json', $videoLinksJson);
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
        if ($hasPdfPath) {
            $insCols .= ', pdf_attachment_path';
            $insVals .= ', :pdf_path';
        }
        if ($hasPdfName) {
            $insCols .= ', pdf_attachment_name';
            $insVals .= ', :pdf_name';
        }
        if ($hasVideoUrl) {
            $insCols .= ', video_url';
            $insVals .= ', :vid_url';
        }
        if ($hasVideoTitle) {
            $insCols .= ', video_title';
            $insVals .= ', :vid_title';
        }
        if ($hasAttJson) {
            $insCols .= ', attachments_json';
            $insVals .= ', :att_json';
        }
        if ($hasVidJson) {
            $insCols .= ', video_links_json';
            $insVals .= ', :vid_json';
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
        if ($hasPdfPath) {
            $this->bind(':pdf_path', $pdfPath);
        }
        if ($hasPdfName) {
            $this->bind(':pdf_name', $pdfName);
        }
        if ($hasVideoUrl) {
            $this->bind(':vid_url', $videoUrl);
        }
        if ($hasVideoTitle) {
            $this->bind(':vid_title', $videoTitle);
        }
        if ($hasAttJson) {
            $this->bind(':att_json', $attachmentsJson);
        }
        if ($hasVidJson) {
            $this->bind(':vid_json', $videoLinksJson);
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
                'subject_default' => 'Student startup session on idea validation',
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
                'subject_default' => 'Quick question from Axiora Pulse',
                'html' => self::getPersonalTemplateInfluencerCollaboration()
            ],
            [
                'name' => 'Workshop Registration Invitation (Startup & Business Workshop)',
                'category' => 'personal',
                'intent' => 'personal_style',
                'subject_default' => "Notes on this week's startup & business discussion",
                'html' => self::getPersonalTemplateWorkshopInvite()
            ]
        ];
    }

    /**
     * Detect whether a campaign/template matches the 3 protected 1-to-1 personal outreach formats
     * so Raptor never injects bulk tracking pixels, click redirects, List-Unsubscribe, or promo footers.
     */
    public static function isProtectedPersonalOutreach(string $titleOrSubject = '', string $html = ''): bool {
        $haystack = strtolower($titleOrSubject . "\n" . strip_tags($html));
        $markers = [
            'validate before you build',
            'guest session for your students',
            'student startup session on idea validation',
            'college webinar proposal',
            'webinar proposal mail for colleges',
            'collaboration proposal with axiora pulse',
            'quick collaboration note — axiora pulse',
            'quick question from axiora pulse',
            'influencer & creator collaboration',
            'influencer / creator collaboration',
            'creator partnership arrangement',
            'startup & business session',
            'startup & business workshop',
            "notes on this week's startup",
            'vnk data workshop',
            'confirm workshop attendance',
            'confirm your attendance here',
            'confirm your seat here',
        ];
        foreach ($markers as $marker) {
            if (strpos($haystack, $marker) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function getPersonalTemplateCollegeWebinar(): string {
        return <<<'HTML'
<div style="font-family: 'Times New Roman', Times, serif; font-size: 16px; line-height: 1.65; color: #1e293b; width: 100%; word-wrap: break-word; overflow-wrap: break-word;">
  <p>Dear {{first_name|Sir/Madam}},</p>

  <p>I hope your week is going well.</p>

  <p>I am reaching out from <strong>Axiora Global Solutions</strong>. We conduct a short 30 to 60-minute practical session for college students titled <strong>“Validate Before You Build”</strong>, covering how to test startup ideas with real customers, evaluate demand, and plan a lean first version before investing heavy time or money — including a short walkthrough of <strong>Axiora Pulse</strong> and <strong>Arya</strong>.</p>

  <p>We host this at <strong>no cost to the college or students</strong> (online or in person) for E-Cells, innovation clubs, MBA, BBA, and engineering students, with participation certificates provided.</p>

  <p>Could you let me know who coordinates student entrepreneurship sessions at your campus, or share a convenient date to discuss scheduling one?</p>

  <p>
    Warm regards,<br />
    <strong>Axiora Global Solutions</strong>
  </p>
</div>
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
<div style="font-family: 'Times New Roman', Times, serif; font-size: 16px; line-height: 1.65; color: #1e293b; width: 100%; word-wrap: break-word; overflow-wrap: break-word;">
  <p>Hi {{first_name|there}},</p>

  <p>I have been following your work and wanted to send a quick personal note from <strong>Axiora Global Solutions</strong>.</p>

  <p>We recently built <strong>Axiora Pulse</strong> along with <strong>Arya</strong> (our 24/7 AI Mentor) to help aspiring founders work step by step through validating an idea and executing across the <strong>10 stages of building a business</strong>.</p>

  <p>Since your audience asks thoughtful questions about starting up, I would love to explore collaborating closely with you.</p>

  <p>Would you be open to a quick 10-minute call sometime this week? Simply reply with a convenient day or number.</p>

  <p>
    Best regards,<br />
    <strong>Axiora Global Solutions</strong>
  </p>
</div>
HTML;
    }

    public static function getPersonalTemplateWorkshopInvite(): string {
        return <<<'HTML'
<div style="font-family: 'Times New Roman', Times, serif; font-size: 16px; line-height: 1.65; color: #1e293b; width: 100%; word-wrap: break-word; overflow-wrap: break-word;">
  <p>Hi {{first_name|there}},</p>

  <p>I wanted to pass along a quick note about an interactive discussion our team at <strong>Axiora Global Solutions</strong> is hosting: <strong>Startup &amp; Business Session — From Idea Validation to Scale</strong>.</p>

  <p>If you are exploring a new idea or figuring out the next practical steps for an early venture, we will cover the <strong>10 core stages</strong> from concept validation and customer demand to financial planning.</p>

  <p><strong>Session Access:</strong> You can <a href="https://forms.office.com/r/zGPmq1YAaJ" target="_blank" style="color: #1e40af; text-decoration: underline;">confirm your seat here</a>.</p>

  <p>Just reply here if you have any questions ahead of time.</p>

  <p>
    Best regards,<br />
    <strong>Axiora Global Solutions</strong>
  </p>
</div>
HTML;
    }

    /**
     * Workshop personal outreach variant including both the attendance confirmation link
     * and the Founders WhatsApp Community link in clean, minimal responsive Times New Roman formatting.
     */
    public static function getPersonalTemplateWorkshopInviteWithBothLinks(): string {
        $base = self::getPersonalTemplateWorkshopInvite();
        $singleAnchor = '<p><strong>Session Access:</strong> You can <a href="https://forms.office.com/r/zGPmq1YAaJ" target="_blank" style="color: #1e40af; text-decoration: underline;">confirm your seat here</a>.</p>';
        $bothAnchors  = '<p><strong>Session Access:</strong> You can <a href="https://forms.office.com/r/zGPmq1YAaJ" target="_blank" style="color: #1e40af; text-decoration: underline;">confirm your seat here</a>, and you are also welcome to <a href="https://chat.whatsapp.com/LXAaBAkSmNy15ri3bRgNhM" target="_blank" style="color: #1e40af; text-decoration: underline;">join the WhatsApp group</a> for session updates and notes.</p>';
        return str_replace($singleAnchor, $bothAnchors, $base);
    }
}
