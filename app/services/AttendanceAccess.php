<?php
/**
 * AttendanceAccess — who may see or change whose attendance.
 * Every attendance, roster, regularization and leave-setup endpoint asks this class, and the
 * views ask it too, so the buttons shown always match what the server accepts.
 */
class AttendanceAccess {

    /**
     * Users covered by a permission: null = everyone, [] = nobody.
     * @param string $permission e.g. 'shift_roster.assign'
     */
    public static function scope(string $permission): ?array {
        [$module, $action] = explode('.', $permission, 2);
        if (!Roster::ready() || !PermissionService::can($module, $action)) {
            return [];
        }
        $uid = (int) $_SESSION['user_id'];
        if (in_array($_SESSION['user_role'] ?? '', ['admin', 'ceo'], true)) {
            return null;
        }
        $scope = PermissionService::loadForUser($uid, (int) ($_SESSION['role_id'] ?? 0))[$permission] ?? 'own';
        if ($scope === 'all') { return null; }
        return $scope === 'team' ? PermissionService::getTeamUserIds($uid) : [$uid];
    }

    public static function can(string $permission): bool {
        return self::scope($permission) !== [];
    }

    /** People this user may change under a permission. Nobody changes or approves their own record. */
    public static function canActOn(string $permission, int $targetId): bool {
        if ($targetId <= 0 || $targetId === (int) ($_SESSION['user_id'] ?? 0)) {
            return false;
        }
        $scope = self::scope($permission);
        return $scope === null || in_array($targetId, $scope, true);
    }

    /** True for HR / Admin level: the permission covers everyone. */
    public static function coversAll(string $permission): bool {
        return self::scope($permission) === null;
    }
}
