<?php
declare(strict_types=1);

/**
 * QuizTech authorization policy.
 * Compatible with PHP 7.4+
 */
final class Authorization
{
    private const ROLES = [
        'admin',
        'admin_test',
        'teacher',
        'student'
    ];

    private const ACTIONS = [
        'read',
        'edit',
        'delete',
        'lock',
        'change_role'
    ];

    // Đồng bộ danh sách này với các cột thực tế của users.
    private const PROFILE_FIELDS = [
        'name',
        'email',
        'username',
        'avatar'
    ];

    private function __construct() {}

    private static function deny(int $code = 403): void
    {
        throw new RuntimeException(
            $code === 401 ? 'Unauthenticated' : 'Forbidden',
            $code
        );
    }

    private static function id($value): ?int
    {
        if (
            !is_int($value)
            && !(
                is_string($value)
                && preg_match('/^[1-9][0-9]*$/D', $value)
            )
        ) {
            return null;
        }

        $id = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        return $id === false ? null : $id;
    }

    private static function role($value): ?string
    {
        return is_string($value)
            && in_array($value, self::ROLES, true)
            ? $value
            : null;
    }

    private static function protectedFlag(array $row): ?bool
    {
        if (!array_key_exists('is_protected', $row)) {
            return null;
        }

        if (in_array(
            $row['is_protected'],
            [true, 1, '1'],
            true
        )) {
            return true;
        }

        if (in_array(
            $row['is_protected'],
            [false, 0, '0'],
            true
        )) {
            return false;
        }

        return null;
    }

    private static function validActor(array $actor): bool
    {
        return self::id($actor['id'] ?? null) !== null
            && self::role($actor['role'] ?? null) !== null
            && ($actor['status'] ?? null) === 'active'
            && array_key_exists('deleted_at', $actor)
            && $actor['deleted_at'] === null
            && self::protectedFlag($actor) !== null;
    }

    private static function validTarget(array $target): bool
    {
        return self::id($target['id'] ?? null) !== null
            && self::role($target['role'] ?? null) !== null
            && self::protectedFlag($target) !== null
            && array_key_exists('deleted_at', $target)
            && $target['deleted_at'] === null;
    }

    private static function loadUser(
        PDO $pdo,
        int $id,
        bool $lock
    ): ?array {
        if ($lock && !$pdo->inTransaction()) {
            throw new LogicException(
                'FOR UPDATE requires an active transaction'
            );
        }

        $sql = '
            SELECT id, role, status, deleted_at, is_protected
            FROM users
            WHERE id = ?
            LIMIT 1
        ';

        if ($lock) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$id]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Xác thực tài khoản từ database.
     * $lock = true yêu cầu transaction đang hoạt động.
     */
    public static function actor(
        PDO $pdo,
        bool $lock = false
    ): array {
        if (
            session_status() === PHP_SESSION_NONE
            && !session_start()
        ) {
            self::deny(401);
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::deny(401);
        }

        $id = self::id(
            $_SESSION['user_id']
            ?? ($_SESSION['user']['id'] ?? null)
        );

        if ($id === null) {
            self::deny(401);
        }

        $actor = self::loadUser($pdo, $id, $lock);

        if (
            $actor === null
            || !self::validActor($actor)
        ) {
            self::deny(403);
        }

        return $actor;
    }

    /**
     * Yêu cầu người dùng thuộc role được phép.
     */
    public static function requireRoles(
        PDO $pdo,
        array $roles
    ): array {
        if (!$roles) {
            self::deny();
        }

        foreach ($roles as $role) {
            if (self::role($role) === null) {
                self::deny();
            }
        }

        $actor = self::actor($pdo);

        if (!in_array($actor['role'], $roles, true)) {
            self::deny();
        }

        return $actor;
    }

    /**
     * Kiểm tra quyền sở hữu dữ liệu.
     */
    public static function owns(
        array $actor,
        int $ownerId
    ): bool {
        return self::validActor($actor)
            && $ownerId > 0
            && self::id($actor['id']) === $ownerId;
    }

    /**
     * Kiểm tra quyền quản lý tài khoản.
     */
    public static function canManageUser(
    array $actor,
    array $target,
    string $action
): bool {
    if (!in_array($action, [
        'read', 'edit', 'delete', 'lock', 'change_role'
    ], true)) {
        return false;
    }

    if (!self::validActor($actor) ||
        !self::validTarget($target)) {
        return false;
    }

    if (!in_array($actor['role'], [
        'admin', 'admin_test'
    ], true)) {
        return false;
    }

$isSelf = (int)$actor['id'] === (int)$target['id'];
   $isProtected = (int)$target['is_protected'] === 1;
$isAdmin = $target['role'] === 'admin';
$canDelete = $actor['role'] === 'admin'
    && !$isSelf
    && !$isProtected
    && !$isAdmin;
    
    if ($isSelf && in_array($action, [
        'delete', 'lock', 'change_role'
    ], true)) {
        return false;
    }

    if ($isProtected) {
        return $actor['role'] === 'admin'
            && in_array($action, ['read', 'edit'], true);
    }

    if ($isAdmin) {
        return $actor['role'] === 'admin'
            && in_array($action, ['read', 'edit'], true);
    }

    return true;
}

    /**
     * Kiểm tra quyền gán role.
     */
    public static function canAssignRole(
        array $actor,
        string $newRole
    ): bool {
        if (
            !self::validActor($actor)
            || self::role($newRole) === null
        ) {
            return false;
        }

        if ($actor['role'] === 'admin') {
            return true;
        }

        return $actor['role'] === 'admin_test'
            && in_array(
                $newRole,
                ['admin_test', 'teacher', 'student'],
                true
            );
    }

    /**
     * CRUD thông thường không được tạo
     * admin hoặc tài khoản protected.
     */
    public static function canCreateUser(
        array $actor,
        string $targetRole,
        bool $isProtected
    ): bool {
        return !$isProtected
            && $targetRole !== 'admin'
            && self::canAssignRole(
                $actor,
                $targetRole
            );
    }

    /**
     * Thay đổi role phải kiểm tra cả target
     * và role mới.
     */
    public static function canChangeUserRole(
        array $actor,
        array $target,
        string $newRole
    ): bool {
        return $newRole !== 'admin'
            && self::canManageUser(
                $actor,
                $target,
                'change_role'
            )
            && self::canAssignRole(
                $actor,
                $newRole
            );
    }

    /**
     * Whitelist các trường được sửa.
     */
    public static function getUpdatableFields(
        array $actor,
        array $target
    ): array {
        if (!self::canManageUser(
            $actor,
            $target,
            'edit'
        )) {
            return [];
        }

        return self::PROFILE_FIELDS;
    }

    /**
     * Chống Mass Assignment.
     */
    public static function filterProfileUpdate(
        array $actor,
        array $target,
        array $input
    ): array {
        return array_intersect_key(
            $input,
            array_flip(
                self::getUpdatableFields(
                    $actor,
                    $target
                )
            )
        );
    }

    /**
     * Kiểm tra quyền thao tác trên bản ghi
     * người dùng được tải trực tiếp từ DB.
     */
    public static function requireUserAction(
        PDO $pdo,
        int $targetId,
        string $action,
        bool $lock = false
    ): array {
        if (
            $targetId <= 0
            || !in_array(
                $action,
                self::ACTIONS,
                true
            )
        ) {
            self::deny();
        }

        if (
            $lock
            && !$pdo->inTransaction()
        ) {
            throw new LogicException(
                'FOR UPDATE requires an active transaction'
            );
        }

        // Khóa actor trước, sau đó target.
        $actor = self::actor($pdo, $lock);

        $target = self::loadUser(
            $pdo,
            $targetId,
            $lock
        );

        if (
            $target === null
            || !self::canManageUser(
                $actor,
                $target,
                $action
            )
        ) {
            self::deny();
        }

        return [
            'actor' => $actor,
            'target' => $target
        ];
    }
}
