<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// RBAC-10: Kiểm tra HTTP method (chỉ nhận POST)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method không hợp lệ.']);
    exit;
}

require_once '../includes/config.php';
require_once '../includes/functions.php';
require_once '../includes/auth.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$uid = (int)($_SESSION['user_id'] ?? ($_SESSION['user']['id'] ?? 0));
if ($uid <= 0) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Phiên đăng nhập không hợp lệ.']);
    exit;
}

// Xác minh thông tin actor trực tiếp từ CSDL
$actorStmt = $pdo->prepare("SELECT id, role, status, deleted_at FROM users WHERE id = ? LIMIT 1");
$actorStmt->execute([$uid]);
$actor = $actorStmt->fetch(PDO::FETCH_ASSOC);

if (!$actor || ($actor['status'] ?? '') !== 'active' || !empty($actor['deleted_at'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Tài khoản đã bị khóa hoặc không tồn tại.']);
    exit;
}

$role = function_exists('normalizeRole') ? normalizeRole($actor['role']) : strtolower(trim($actor['role']));

// RBAC-01: Chỉ admin, admin_test, teacher mới được tạo/sửa đề thi. Student bị từ chối 403.
if (!in_array($role, ['admin', 'admin_test', 'teacher'], true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Học sinh/Sinh viên không có quyền tạo hoặc chỉnh sửa đề thi.']);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

// RBAC-09: Kiểm tra CSRF token
$token = $data['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], (string)$token)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'CSRF token không hợp lệ.']);
    exit;
}

$title       = trim($data['title'] ?? '');
$subject     = (int)($data['subject_id'] ?? 0);
$duration    = max(1, min(600, (int)($data['duration'] ?? 30)));
$description = trim($data['description'] ?? '');
$questions   = is_array($data['questions'] ?? null) ? $data['questions'] : [];
$examId      = (int)($data['exam_id'] ?? ($data['id'] ?? 0));

if ($title === '' || $subject <= 0 || empty($questions)) {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => 'Thiếu tên đề, môn học hoặc câu hỏi.']);
    exit;
}

// Kiểm tra môn học tồn tại
$chk = $pdo->prepare("SELECT id, created_by FROM subjects WHERE id = ? LIMIT 1");
$chk->execute([$subject]);
$subjRow = $chk->fetch(PDO::FETCH_ASSOC);

if (!$subjRow) {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => 'Môn học không tồn tại.']);
    exit;
}

// RBAC-08: Giảng viên chỉ được tạo/sửa đề thi cho môn học thuộc quyền sở hữu hoặc được phân công
if ($role === 'teacher') {
    $subjOwner = (int)($subjRow['created_by'] ?? 0);
    $isAssigned = false;
    if ($subjOwner === $uid) {
        $isAssigned = true;
    } else {
        $tsChk = $pdo->prepare("SELECT 1 FROM teacher_subjects WHERE teacher_id = ? AND subject_id = ? LIMIT 1");
        $tsChk->execute([$uid, $subject]);
        $isAssigned = (bool)$tsChk->fetchColumn();
    }
    if (!$isAssigned) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Bạn không có quyền thao tác trên môn học này.']);
        exit;
    }
}

try {
    $pdo->beginTransaction();

    if ($examId > 0) {
        // Kiểm tra quyền sở hữu đề thi hiện có (nếu là giảng viên)
        $eChk = $pdo->prepare("SELECT id, teacher_id, created_by FROM exams WHERE id = ? FOR UPDATE");
        $eChk->execute([$examId]);
        $existingExam = $eChk->fetch(PDO::FETCH_ASSOC);

        if (!$existingExam) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Đề thi không tồn tại.']);
            exit;
        }

        if ($role === 'teacher') {
            $examOwner = (int)($existingExam['teacher_id'] ?: ($existingExam['created_by'] ?? 0));
            if ($examOwner !== $uid) {
                $pdo->rollBack();
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Bạn không có quyền chỉnh sửa đề thi của giảng viên khác.']);
                exit;
            }
        }

        // Cập nhật thông tin đề thi
        $stmtUpd = $pdo->prepare("
            UPDATE exams 
            SET subject_id = ?, title = ?, description = ?, duration = ?, updated_at = NOW() 
            WHERE id = ?
        ");
        $stmtUpd->execute([$subject, $title, $description, $duration, $examId]);
        $exam = $examId;

        // Xóa liên kết câu hỏi cũ để tạo lại danh sách câu hỏi mới
        $pdo->prepare("DELETE FROM exam_questions WHERE exam_id = ?")->execute([$exam]);
    } else {
        // Tạo đề thi mới
        $code = 'EXAM_' . strtoupper(bin2hex(random_bytes(4)));
        $s = $pdo->prepare("
            INSERT INTO exams(subject_id, teacher_id, title, description, exam_code, total_questions, duration, status, created_at, updated_at) 
            VALUES(?, ?, ?, ?, ?, ?, ?, 'published', NOW(), NOW())
        ");
        $s->execute([$subject, $uid, $title, $description, $code, 0, $duration]);
        $exam = (int)$pdo->lastInsertId();
    }

    $qst = $pdo->prepare("
        INSERT INTO questions(subject_id, created_by, content, option_a, option_b, option_c, option_d, correct_answer, explanation, difficulty, created_at, updated_at) 
        VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
    ");
    $link = $pdo->prepare("INSERT INTO exam_questions(exam_id, question_id, question_order) VALUES(?, ?, ?)");
    $order = 1;

    foreach ($questions as $i => $q) {
        $content = trim($q['content'] ?? ($q['question_text'] ?? ''));
        $opts    = $q['options'] ?? [];
        $a       = trim($q['option_a'] ?? ($opts[0] ?? ''));
        $b       = trim($q['option_b'] ?? ($opts[1] ?? ''));
        $c       = trim($q['option_c'] ?? ($opts[2] ?? ''));
        $d       = trim($q['option_d'] ?? ($opts[3] ?? ''));
        $ok      = strtoupper(trim($q['correct_answer'] ?? ''));
        $diff    = $q['difficulty'] ?? 'easy';

        if ($content === '' || $a === '' || $b === '' || $c === '' || $d === '' || !in_array($ok, ['A', 'B', 'C', 'D'], true)) {
            throw new RuntimeException('Câu ' . ($i + 1) . ' không hợp lệ.');
        }
        if (!in_array($diff, ['easy', 'medium', 'hard'], true)) {
            $diff = 'easy';
        }

        $qst->execute([$subject, $uid, $content, $a, $b, $c, $d, $ok, trim($q['explanation'] ?? ''), $diff]);
        $newQId = (int)$pdo->lastInsertId();
        $link->execute([$exam, $newQId, $order++]);
    }

    $pdo->prepare("UPDATE exams SET total_questions = ? WHERE id = ?")->execute([$order - 1, $exam]);
    $pdo->commit();

    echo json_encode([
        'status'   => 'success',
        'message'  => ($examId > 0 ? 'Cập nhật' : 'Tạo') . ' đề thi thành công!',
        'exam_id'  => $exam,
        'redirect' => 'exams.php'
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Không thể lưu đề thi: ' . $e->getMessage()]);
}
