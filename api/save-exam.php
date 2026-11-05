<?php
// api/save-exam.php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Chỉ cho phép POST (RBAC-10)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method Not Allowed. Only POST is accepted.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/authorization.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$user_id = (int)($_SESSION['user_id'] ?? ($_SESSION['user']['id'] ?? 0));
if ($user_id <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized. Please login.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Xác minh tài khoản từ database
$actorStmt = $pdo->prepare("SELECT id, role, status, deleted_at FROM users WHERE id = ? LIMIT 1");
$actorStmt->execute([$user_id]);
$actor = $actorStmt->fetch(PDO::FETCH_ASSOC);
if (!$actor || ($actor['status'] ?? '') !== 'active' || !empty($actor['deleted_at'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Tài khoản đã bị khóa hoặc không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Đọc dữ liệu JSON hoặc POST thông thường
$raw_input = file_get_contents('php://input');
$data = json_decode($raw_input, true);
if (!is_array($data)) {
    $data = $_POST;
}

// Kiểm tra CSRF token (RBAC-09)
$csrfToken = $data['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], (string)$csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'CSRF token không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$attempt_id = (int)($data['attempt_id'] ?? 0);
$answers = is_array($data['answers'] ?? null) ? $data['answers'] : [];

if ($attempt_id <= 0) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Lượt thi không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Kiểm tra sở hữu lượt thi và trạng thái (RBAC-07)
$stmt = $pdo->prepare("SELECT a.*, e.duration FROM exam_attempts a LEFT JOIN exams e ON a.exam_id = e.id WHERE a.id = ? LIMIT 1");
$stmt->execute([$attempt_id]);
$attempt = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$attempt) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Lượt thi không tồn tại.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ((int)$attempt['student_id'] !== $user_id) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Bạn không có quyền sửa bài thi của người khác.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (in_array($attempt['status'] ?? '', ['submitted', 'completed', 'finished'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Bài thi đã nộp, không thể chỉnh sửa.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Kiểm tra thời gian làm bài trên server
if (!empty($attempt['started_at']) && !empty($attempt['duration'])) {
    $started = strtotime($attempt['started_at']);
    $durationSec = (int)$attempt['duration'] * 60;
    if ($started && (time() - $started) > ($durationSec + 60)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Thời gian làm bài đã kết thúc.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$answers_json = json_encode($answers, JSON_UNESCAPED_UNICODE);

try {
    $stmt = $pdo->prepare("UPDATE exam_attempts SET answers_json = :answers_json WHERE id = :attempt_id AND student_id = :student_id AND status = 'doing'");
    $stmt->execute([
        'answers_json' => $answers_json,
        'attempt_id'   => $attempt_id,
        'student_id'   => $user_id
    ]);

    echo json_encode(['success' => true, 'message' => 'Lưu tiến độ thành công.'], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Lỗi CSDL khi lưu bài thi: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
