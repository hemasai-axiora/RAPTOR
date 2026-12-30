<?php
/**
 * Raptor CRM — shared access, scope and message helpers for the recruitment screens.
 * -------------------------------------------------------------------------
 * Admin, CEO and HR work across the organisation. Managers and team leaders only see
 * requisitions they created or that belong to someone in their team, and everything hanging off them.
 * Finance works on requisition and offer approvals only.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/services/recruitment/RecruitmentScope.php';

trait RecruitmentAccess {

    /** Sign-in plus module access. Shows the normal "Access Denied" page instead of a blank message. */
    protected function requireRecruitment(): void {
        $this->requireAuth();
        if (!Policy::canAccessRecruitment()) {
            $this->denyRecruitment('You do not have permission to access the Recruitment (ATS) module.');
        }
    }

    /** One recruitment permission, e.g. 'job.publish'. */
    protected function need(string $action): void {
        if (!$this->may($action)) {
            $this->denyRecruitment('Your role does not allow this recruitment action.');
        }
    }

    protected function may(string $action): bool {
        return PermissionService::can('recruitment', $action);
    }

    protected function denyRecruitment(string $message): void {
        if ($this->isAjax()) {
            $this->json(['success' => false, 'message' => $message, 'error' => ['message' => $message]], 403);
        }
        http_response_code(403);
        $this->viewWithLayout('errors/403', 'main', ['title' => 'Access Denied', 'message' => $message]);
        exit;
    }

    /** User ids whose requisitions this person may work with; null = the whole organisation. */
    protected function recruitmentScope(): ?array {
        return Policy::recruitmentScopeIds((int) $_SESSION['user_id'], (string) ($_SESSION['user_role'] ?? ''));
    }

    /** State changes are POST only. */
    protected function requirePost(string $fallbackRoute): void {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('index.php?route=' . $fallbackRoute);
        }
        $this->validateCsrf();
    }

    protected function done(string $route, string $message): void {
        $_SESSION['flash_success'] = $message;
        $this->redirect('index.php?route=' . $route);
    }

    /** Go back with the reason, keeping what was typed so nothing has to be entered twice. */
    protected function failed(string $route, Throwable|string $problem, bool $keepInput = false): void {
        if ($problem instanceof PDOException) {
            error_log('Recruitment: ' . $problem->getMessage());
            $problem = 'The change could not be saved because of a database error. Nothing was changed.';
        }
        $_SESSION['flash_error'] = $problem instanceof Throwable ? $problem->getMessage() : $problem;
        if ($keepInput) {
            $old = $_POST;
            unset($old['csrf_token']);
            $_SESSION['recruitment_old'] = $old;
        }
        $this->redirect('index.php?route=' . $route);
    }

    /** What was typed before the last failed save (read once). */
    protected function oldInput(): array {
        $old = $_SESSION['recruitment_old'] ?? [];
        unset($_SESSION['recruitment_old']);
        return is_array($old) ? $old : [];
    }

    protected function notFound(string $what): void {
        http_response_code(404);
        $this->viewWithLayout('errors/403', 'main', [
            'title'   => $what . ' not found',
            'message' => 'It does not exist, or it is outside the requisitions you can work with.'
        ]);
        exit;
    }

    /** Stop unless the record belongs to a requisition this person works with. */
    protected function requireInScope(PDO $db, string $what, int $id): void {
        if ($id <= 0 || !RecruitmentScope::allows($db, $this->recruitmentScope(), $what, $id)) {
            $this->notFound(ucfirst($what));
        }
    }

    /** People with an active account, optionally limited to some roles. */
    protected function activePeople(PDO $db, array $roles = []): array {
        $sql = "SELECT u.user_id, u.name, r.role_name FROM users u JOIN roles r ON u.role_id = r.role_id
                WHERE u.status = 'active' AND COALESCE(u.is_archived, 0) = 0";
        if ($roles) {
            $sql .= ' AND r.role_name IN (' . implode(',', array_fill(0, count($roles), '?')) . ')';
        }
        $stmt = $db->prepare($sql . ' ORDER BY u.name ASC');
        $stmt->execute(array_values($roles));
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Departments in use by employees and requisitions, plus the usual ones. */
    protected function departmentNames(PDO $db): array {
        $names = $db->query("SELECT department FROM employees WHERE department IS NOT NULL AND department <> ''
                             UNION SELECT department FROM recruitment_requisitions WHERE department <> ''")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $names = array_unique(array_merge($names, ['Engineering', 'Sales', 'Marketing', 'Human Resources', 'Finance', 'Customer Success', 'Operations']));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return $names;
    }

    /** The same notification for everyone with one of these roles. */
    protected function tellRoles(PDO $db, array $roles, string $title, string $message, string $route): void {
        foreach ($this->activePeople($db, $roles) as $person) {
            $this->tell((int) $person['user_id'], $title, $message, $route);
        }
    }

    /** In-app notification. A failure here must never undo the recruitment step itself. */
    protected function tell(int $userId, string $title, string $message, string $route): void {
        if ($userId <= 0 || $userId === (int) ($_SESSION['user_id'] ?? 0)) {
            return;
        }
        try {
            $this->model('Notification')->addNotification($userId, $title, $message, 'system', 'index.php?route=' . $route, 'info', 'recruitment');
        } catch (Throwable $e) {
            error_log('Recruitment notification not stored: ' . $e->getMessage());
        }
    }
}
