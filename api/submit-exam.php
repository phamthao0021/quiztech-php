<?php
// api/submit-exam.php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Chỉ cho phép POST (RBAC-10)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method Not Allowed. Only POST is accepted.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$user_id = (int)($_SESSION['user_id'] ?? ($_SESSION['user']['id'] ?? 0));
if ($user_id <= 0) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized. Please login.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Kiểm tra trạng thái tài khoản từ CSDL
$actorStmt = $pdo->prepare("SELECT id, role, status, deleted_at FROM users WHERE id = ? LIMIT 1");
$actorStmt->execute([$user_id]);
$actor = $actorStmt->fetch(PDO::FETCH_ASSOC);
if (!$actor || ($actor['status'] ?? '') !== 'active' || !empty($actor['deleted_at'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Tài khoản đã bị khóa hoặc không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Parse input
$raw_input = file_get_contents('php://input');
$data = json_decode($raw_input, true);
if (!is_array($data)) {
    $data = $_POST;
}

// Kiểm tra CSRF token (RBAC-09)
$csrfToken = $data['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], (string)$csrfToken)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'CSRF token không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$attempt_id       = (int)($data['attempt_id'] ?? 0);
$exam_id          = (int)($data['exam_id'] ?? 0);
$room_id          = (int)($data['room_id'] ?? 0);
$duration_seconds = max(0, (int)($data['duration_seconds'] ?? 0));
$user_answers     = is_array($data['answers'] ?? null) ? $data['answers'] : [];

try {
    $pdo->beginTransaction();

    // Khóa lượt thi bằng FOR UPDATE để chống nộp bài hai lần (RBAC-20)
    $attempt = null;
    if ($attempt_id > 0) {
        $stmtA = $pdo->prepare("SELECT * FROM exam_attempts WHERE id = ? FOR UPDATE");
        $stmtA->execute([$attempt_id]);
        $attempt = $stmtA->fetch(PDO::FETCH_ASSOC);

        if (!$attempt) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Lượt thi không tồn tại.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Chống giả mạo student_id (RBAC-07)
        if ((int)$attempt['student_id'] !== $user_id) {
            $pdo->rollBack();
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Bạn không sở hữu lượt thi này.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Chống nộp bài nhiều lần (Idempotency)
        if (in_array($attempt['status'] ?? '', ['submitted', 'completed', 'finished'], true)) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'status'     => 'error',
                'message'    => 'Bài thi đã được nộp trước đó. Không thể nộp lại.',
                'score'      => (float)($attempt['score'] ?? 0),
                'attempt_id' => $attempt_id
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $exam_id = (int)$attempt['exam_id'];
    }

    if ($exam_id <= 0) {
        $pdo->rollBack();
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => 'Đề thi không hợp lệ.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Lấy câu hỏi chính thức từ DB để tính điểm ở server
    $stmtQ = $pdo->prepare("
        SELECT q.id, q.correct_answer, eq.question_order, eq.score
        FROM questions q
        JOIN exam_questions eq ON q.id = eq.question_id
        WHERE eq.exam_id = ?
        ORDER BY eq.question_order ASC, q.id ASC
    ");
    $stmtQ->execute([$exam_id]);
    $questions = $stmtQ->fetchAll(PDO::FETCH_ASSOC);

    if (empty($questions)) {
        $stmtQ = $pdo->prepare("SELECT id, correct_answer FROM questions WHERE exam_id = ? ORDER BY id ASC");
        $stmtQ->execute([$exam_id]);
        $questions = $stmtQ->fetchAll(PDO::FETCH_ASSOC);
    }

    if (empty($questions)) {
        $pdo->rollBack();
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => 'Đề thi không có câu hỏi.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // TÍNH ĐIỂM Ở SERVER (Không tin tưởng điểm từ client)
    $total_questions = count($questions);
    $correct_count = 0;
    $map_letters = ['0' => 'A', '1' => 'B', '2' => 'C', '3' => 'D'];

    foreach ($questions as $q) {
        $q_id = (int)$q['id'];
        $correct_opt = strtoupper(trim((string)($q['correct_answer'] ?? 'A')));
        if (isset($map_letters[$correct_opt])) {
            $correct_opt = $map_letters[$correct_opt];
        }

        $user_opt = isset($user_answers[$q_id]) ? strtoupper(trim((string)$user_answers[$q_id])) : '';
        if (isset($map_letters[$user_opt])) {
            $user_opt = $map_letters[$user_opt];
        }

        if ($user_opt !== '' && $user_opt === $correct_opt) {
            $correct_count++;
        }
    }

    $score = $total_questions > 0 ? round(($correct_count / $total_questions) * 10, 2) : 0.0;
    $answers_json = json_encode($user_answers, JSON_UNESCAPED_UNICODE);

    // Cập nhật attempt
    if ($attempt_id > 0) {
        $updStmt = $pdo->prepare("
            UPDATE exam_attempts
            SET answers_json = ?, score = ?, status = 'submitted', submitted_at = NOW(), duration_seconds = ?
            WHERE id = ? AND student_id = ? AND status = 'doing'
        ");
        $updStmt->execute([$answers_json, $score, $duration_seconds, $attempt_id, $user_id]);
        if ($updStmt->rowCount() === 0) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => 'error', 'message' => 'Bài thi đã được nộp trước đó.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    // Lưu vào bảng kết quả (adaptive: results hoặc exam_submissions)
    $submissionTable = 'exam_submissions';
    try {
        if ($pdo->query("SHOW TABLES LIKE 'results'")->fetch()) {
            $submissionTable = 'results';
        }
    } catch (Throwable $e) {}

    $cols = $pdo->query("SHOW COLUMNS FROM {$submissionTable}")->fetchAll(PDO::FETCH_COLUMN);
    $insertData = [];
    if (in_array('user_id', $cols)) $insertData['user_id'] = $user_id;
    if (in_array('student_id', $cols)) $insertData['student_id'] = $user_id;
    if (in_array('exam_id', $cols)) $insertData['exam_id'] = $exam_id;
    if (in_array('room_id', $cols)) $insertData['room_id'] = $room_id;
    if (in_array('score', $cols)) $insertData['score'] = $score;
    if (in_array('correct_answers', $cols)) $insertData['correct_answers'] = $correct_count;
    if (in_array('total_questions', $cols)) $insertData['total_questions'] = $total_questions;
    if (in_array('answers', $cols)) $insertData['answers'] = $answers_json;
    if (in_array('answers_json', $cols)) $insertData['answers_json'] = $answers_json;
    if (in_array('duration_seconds', $cols)) $insertData['duration_seconds'] = $duration_seconds;
    if (in_array('submitted_at', $cols)) $insertData['submitted_at'] = date('Y-m-d H:i:s');
    if (in_array('status', $cols)) $insertData['status'] = 'completed';

    $fields = array_keys($insertData);
    $placeholders = array_map(fn($f) => ":{$f}", $fields);
    $sqlInsert = "INSERT INTO {$submissionTable} (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
    $stmtInsert = $pdo->prepare($sqlInsert);
    $stmtInsert->execute($insertData);
    $submission_id = (int)$pdo->lastInsertId();

    $pdo->commit();

    echo json_encode([
        'status'          => 'success',
        'message'         => 'Nộp bài thi thành công!',
        'score'           => $score,
        'correct_count'   => $correct_count,
        'total_questions' => $total_questions,
        'submission_id'   => $submission_id
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Lỗi hệ thống khi nộp bài: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
