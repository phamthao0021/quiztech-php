<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/authorization.php';

$admin = ['id'=>1,'role'=>'admin','status'=>'active','deleted_at'=>null,'is_protected'=>1];
$adminTest = ['id'=>5,'role'=>'admin_test','status'=>'active','deleted_at'=>null,'is_protected'=>0];
$super = ['id'=>2,'role'=>'admin','status'=>'active','deleted_at'=>null,'is_protected'=>1];
$protected = ['id'=>3,'role'=>'student','status'=>'active','deleted_at'=>null,'is_protected'=>1];
$student = ['id'=>4,'role'=>'student','status'=>'active','deleted_at'=>null,'is_protected'=>0];
$inactive = array_merge($adminTest, ['status'=>'inactive']);
$invalid = array_merge($adminTest, ['role'=>'unrecognized']);
$cases = [
    'RBAC-03: admin_test cannot create admin' => !Authorization::canCreateUser($adminTest,'admin',false),
    'RBAC-04: admin_test cannot edit admin' => !Authorization::canManageUser($adminTest,$super,'edit'),
    'RBAC-05: admin cannot change own role' => !Authorization::canManageUser($admin,$admin,'change_role'),
    'RBAC-06: protected account cannot be deleted' => !Authorization::canManageUser($admin,$protected,'delete'),
    'RBAC-12: admin_test cannot assign admin' => !Authorization::canAssignRole($adminTest,'admin'),
    'Admin cannot delete another admin' => !Authorization::canManageUser($admin,$super,'delete'),
    'Admin cannot lock self' => !Authorization::canManageUser($admin,$admin,'lock'),
    'Teacher/student cannot manage users' => !Authorization::canManageUser($student,$adminTest,'edit'),
    'Unknown action rejected' => !Authorization::canManageUser($admin,$student,'reset_password'),
    'Unknown role rejected' => !Authorization::canAssignRole($admin,'unknown'),
    'Inactive actor rejected' => !Authorization::canAssignRole($inactive,'student'),
    'Invalid actor role rejected' => !Authorization::canAssignRole($invalid,'student'),
    'Protected creation rejected' => !Authorization::canCreateUser($admin,'student',true),
    'Admin creation via CRUD rejected' => !Authorization::canCreateUser($admin,'admin',false),
    'Admin can create student' => Authorization::canCreateUser($admin,'student',false),
    'Admin test can create teacher' => Authorization::canCreateUser($adminTest,'teacher',false),
    'Student cannot create users' => !Authorization::canCreateUser($student,'student',false),
    'Role change cannot promote to admin' => !Authorization::canChangeUserRole($admin,$student,'admin'),
    'Role field not updatable' => !in_array('role',Authorization::getUpdatableFields($admin,$student),true),
    'Mass assignment filtered' => Authorization::filterProfileUpdate($admin,$student,['name'=>'A','role'=>'admin','status'=>'active','is_protected'=>1]) === ['name'=>'A'],
    'Self ownership' => Authorization::owns($admin,1),
    'Other ownership rejected' => !Authorization::owns($admin,4),
];
$passed=0; $failed=0;
echo "QUIZTECH PHP 7.4 AUTHORIZATION TESTS\n";
foreach ($cases as $name=>$ok) {
    echo ($ok ? '[PASS] ' : '[FAIL] ').$name.PHP_EOL;
    $ok ? $passed++ : $failed++;
}
echo "TOTAL: ".count($cases)." | PASS: $passed | FAIL: $failed\n";
exit($failed === 0 ? 0 : 1);
