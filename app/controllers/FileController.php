<?php
/**
 * Raptor CRM — Authenticated File Serving (Sprint 0)
 * Streams private storage files only to logged-in users. Uploaded selfies and
 * proof images are NEVER exposed via a public path; the DB stores a storage
 * key and the UI references files as: index.php?route=file/show&key=<key>
 *
 * NOTE: This gates on authentication. Fine-grained "can THIS user see THIS
 * file" checks are layered per-feature (e.g. attendance limits keys to
 * visibleUserIds()); this endpoint is the shared, auth-required gateway.
 */

class FileController extends Controller {

    public function show() {
        $this->requireAuth();

        $key = $_GET['key'] ?? '';
        // Keys are of the form "category/YYYY/MM/hex.ext" — reject anything else.
        if (!preg_match('#^[a-z0-9_-]+/\d{4}/\d{2}/[a-f0-9]{32}\.(jpg|png|webp|pdf)$#', $key)) {
            http_response_code(400);
            die('Invalid file key.');
        }

        if (strpos($key, 'task-proof/') === 0) {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare('SELECT task_id FROM tasks WHERE proof_url = :key LIMIT 1');
            $stmt->execute([':key' => $key]);
            $taskId = (int) $stmt->fetchColumn();
            if ($taskId <= 0 || !$this->model('Task')->getTaskById($taskId, $this->visibleUserIds())) {
                http_response_code(403);
                die('Forbidden.');
            }
        }

        if (strpos($key, 'leaves/') === 0) {
            // Medical certificates and other leave documents: the employee, their manager, and HR level.
            $stmt = Database::getInstance()->getConnection()->prepare('SELECT lr.user_id, e.reporting_manager_id FROM leave_requests lr
                LEFT JOIN employees e ON e.user_id = lr.user_id WHERE lr.supporting_document = :key LIMIT 1');
            $stmt->execute([':key' => $key]);
            $row = $stmt->fetch(PDO::FETCH_OBJ);
            $me = (int) $_SESSION['user_id'];
            if (!$row || !(in_array($_SESSION['user_role'] ?? '', ['admin', 'ceo', 'employer', 'hr'], true) || (int) $row->user_id === $me || (int) $row->reporting_manager_id === $me)) {
                http_response_code(403);
                die('Forbidden.');
            }
        }

        if (strpos($key, 'regularization/') === 0) {
            // Supporting documents: the person who uploaded them, and whoever may review their requests.
            require_once APPROOT . '/models/Roster.php';
            require_once APPROOT . '/services/AttendanceAccess.php';
            $stmt = Database::getInstance()->getConnection()->prepare('SELECT user_id FROM attendance_requests WHERE supporting_document = :key LIMIT 1');
            $stmt->execute([':key' => $key]);
            $owner = (int) $stmt->fetchColumn();
            if ($owner <= 0 || ($owner !== (int) $_SESSION['user_id'] && !AttendanceAccess::canActOn('regularization.approve', $owner))) {
                http_response_code(403);
                die('Forbidden.');
            }
        }

        if (defined('STORAGE_PROVIDER') && STORAGE_PROVIDER === 's3') {
            if (!Storage::exists($key)) {
                http_response_code(404);
                die('File not found.');
            }
            $ext = pathinfo($key, PATHINFO_EXTENSION);
            $mime = [
                'jpg'  => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png'  => 'image/png',
                'webp' => 'image/webp',
                'pdf'  => 'application/pdf',
            ][$ext] ?? 'application/octet-stream';

            header('Content-Type: ' . $mime);
            header('Cache-Control: private, max-age=0, no-store');
            header('X-Content-Type-Options: nosniff');
            $bucket = S3_BUCKET;
            passthru("aws s3 cp s3://" . $bucket . "/" . escapeshellarg($key) . " -");
            exit();
        }

        $path = Storage::path($key);
        if ($path === null) {
            http_response_code(404);
            die('File not found.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($path) ?: 'application/octet-stream';

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=0, no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit();
    }
}
