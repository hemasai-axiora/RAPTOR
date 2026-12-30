<?php
// Raptor CRM Core Policy & RBAC Gate Helper

if (defined('APPROOT') && file_exists(APPROOT . '/core/PermissionService.php')) {
    require_once APPROOT . '/core/PermissionService.php';
}

class Policy {
    public static function role(): string {
        return $_SESSION['user_role'] ?? '';
    }

    public static function isAdmin(): bool {
        return self::role() === 'admin';
    }

    public static function isHr(): bool {
        return self::role() === 'hr';
    }

    public static function isFinance(): bool {
        return self::role() === 'finance';
    }

    public static function isManager(): bool {
        return in_array(self::role(), ['manager', 'team_leader'], true);
    }

    public static function isEmployee(): bool {
        return in_array(self::role(), ['employee', 'sales_person'], true);
    }

    public static function isAnalyst(): bool {
        return self::role() === 'analyst';
    }

    public static function isSeniorStaff(): bool {
        return in_array(self::role(), ['admin', 'ceo', 'employer', 'hr', 'manager', 'team_leader'], true);
    }

    public static function canViewLeaveApprovals(): bool {
        return in_array(self::role(), ['admin', 'ceo', 'employer', 'hr', 'manager', 'team_leader'], true);
    }

    public static function canViewAttendanceApprovals(): bool {
        return in_array(self::role(), ['admin', 'ceo', 'employer', 'hr', 'manager', 'team_leader'], true);
    }

    public static function canManageEmployees(): bool {
        return self::isAdmin() || self::isHr() || self::role() === 'ceo' || self::isAnalyst();
    }

    public static function canRequestDataEdit(): bool {
        return self::role() === 'manager';
    }

    public static function canApproveDataEdit(): bool {
        return self::isAdmin();
    }

    public static function canCreateDashboardTemplate(): bool {
        return !empty(self::role());
    }

    public static function roleLabel(?string $role = null): string {
        $role = $role ?? self::role();
        if ($role === 'sales_person') {
            return 'Employee';
        }
        return ucwords(str_replace('_', ' ', $role));
    }

    // ── Granular permission helpers (delegate to PermissionService) ──────────

    /**
     * Check if the current user has a module.action permission.
     * Optionally pass a record object for own/team scope validation.
     *
     * Example: Policy::can('invoices', 'view')
     *          Policy::can('attendance', 'approve', $record)
     */
    public static function can(string $module, string $action, ?object $record = null): bool {
        return PermissionService::can($module, $action, $record);
    }

    /**
     * Returns true if the user has ANY of the given module.action pairs.
     * @param array $checks [ ['module', 'action'], ... ]
     */
    public static function canAny(array $checks): bool {
        return PermissionService::canAny($checks);
    }

    /**
     * Convenience: is the user admin or finance?
     */
    public static function isFinanceOrAdmin(): bool {
        return self::isAdmin() || self::isFinance();
    }

    /**
     * Convenience: is the user admin or HR?
     */
    public static function isHrOrAdmin(): bool {
        return self::isAdmin() || self::isHr();
    }

    /**
     * Check if user can access Recruitment Management (ATS).
     */
    public static function canAccessRecruitment(): bool {
        return self::isAdmin() || self::isHr() || self::role() === 'ceo' || in_array(self::role(), ['manager', 'team_leader'], true)
            || (self::isFinance() && PermissionService::can('recruitment', 'requisition.view'));
    }

    /**
     * Ids of the people whose requisitions a manager or team leader works with: their team and themselves.
     */
    public static function getTeamSubtreeUserIds(int $userId): array {
        $ids = PermissionService::getTeamUserIds($userId);
        $ids[] = $userId;
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Recruitment visibility: null = whole organisation (admin, CEO, HR, finance), otherwise a list of user ids.
     */
    public static function recruitmentScopeIds(int $userId, string $role): ?array {
        return in_array($role, ['admin', 'ceo', 'hr', 'finance'], true) ? null : self::getTeamSubtreeUserIds($userId);
    }

    /**
     * Check if user can manage or approve job requisitions.
     */
    public static function canManageRequisitions(): bool {
        return self::isAdmin() || self::isHr() || self::role() === 'ceo' || in_array(self::role(), ['manager', 'team_leader'], true);
    }
}
