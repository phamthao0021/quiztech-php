<?php
/** QuizTech user RBAC: replace includes/permissions.php */
if (!defined('QUIZTECH_PERMISSIONS_LOADED')) define('QUIZTECH_PERMISSIONS_LOADED', true);
function qt_current_role() {
    if (session_status() === PHP_SESSION_NONE) session_start();
    global $pdo;
    if (isset($pdo) && ($pdo instanceof PDO) && (isset($_SESSION['user_id']) || isset($_SESSION['user']['id']))) {
        $uid = (int)($_SESSION['user_id'] ?? ($_SESSION['user']['id'] ?? 0));
        if ($uid > 0) {
            try {
                $stmt = $pdo->prepare("SELECT role, status, deleted_at FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([$uid]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && ($row['status'] ?? '') === 'active' && empty($row['deleted_at'])) {
                    return function_exists('normalizeRole') ? normalizeRole($row['role']) : strtolower(trim((string)$row['role']));
                }
                return 'guest';
            } catch (Throwable $e) {}
        }
    }
    $raw = $_SESSION['user']['role'] ?? $_SESSION['role'] ?? '';
    return function_exists('normalizeRole') ? normalizeRole($raw) : strtolower(trim((string)$raw));
}
function isSuperAdmin() { return isLoggedIn() && qt_current_role() === 'admin'; }
function isAdminTest() { return isLoggedIn() && qt_current_role() === 'admin_test'; }
function isAdminPanelUser() { return isSuperAdmin() || isAdminTest(); }
function isStudent() { return isLoggedIn() && qt_current_role() === 'student'; }
function check_admin() { return isAdminPanelUser(); }
function has_permission($permission) {
    if (!isLoggedIn()) return false;
    if (isSuperAdmin()) return true;
    if (isAdminTest()) {
        return !in_array($permission, ['manage_super_admin', 'delete_admin', 'assign_admin', 'manage_protected'], true);
    }
    return false;
}
function can_assign_role($role) {
    $role = function_exists('normalizeRole') ? normalizeRole($role) : strtolower(trim((string)$role));
    if (isSuperAdmin()) return in_array($role, ['admin','admin_test','teacher','student'], true);
    return isAdminTest() && in_array($role, ['admin_test','teacher','student'], true);
}
function can_manage_user(array $target, $action = 'edit') {
    if (!isAdminPanelUser()) return false;
    $id = (int)($target['id'] ?? 0);
    $role = function_exists('normalizeRole') ? normalizeRole($target['role'] ?? '') : strtolower(trim((string)($target['role'] ?? '')));
    $actor = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
    if ($id <= 0 || !in_array($role, ['admin','admin_test','teacher','student'], true)
        || !in_array($action, ['edit','delete','lock','change_role','set_protected'], true)) return false;
    if ($id === $actor && in_array($action, ['delete','lock','change_role'], true)) return false;
    if ($role === 'admin' || !empty($target['is_protected'])) return isSuperAdmin() && $action === 'edit';
    if ($action === 'set_protected') return isSuperAdmin();
    return true;
}
function assignable_roles_for_actor() {
    $roles = ['student'=>'Học sinh / Sinh viên','teacher'=>'Giảng viên','admin_test'=>'Admin kiểm thử'];
    if (isSuperAdmin()) $roles['admin'] = 'Super Admin';
    return isAdminPanelUser() ? $roles : [];
}
function requireSuperAdmin() {
    requireLogin();
    if (!isSuperAdmin()) {
        setFlash('danger','Chỉ Super Admin mới được thực hiện thao tác này.');
        if (strpos($_SERVER['PHP_SELF'] ?? '', '/admin/') !== false) redirect('dashboard.php');
        $home = function_exists('homeForRole') ? homeForRole(qt_current_role()) : 'index.php';
        redirect('../' . ltrim($home, '/'));
        exit;
    }
}
function ensure_users_role_schema() {
    // Schema migrations must be run separately by an administrator, not on normal requests.
    // Expected: role, is_protected, username, deleted_at columns exist.
}
