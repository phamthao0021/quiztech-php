  
<?php // admin/users.php
require_once '../includes/config.php';
require_once '../includes/functions.php';
require_once '../includes/auth.php';
require_once '../includes/data.php';
require_once '../includes/components/datatable_users.php';

requireAdmin();

$page_title = 'Quản lý người dùng';

// Lấy ID tài khoản admin đang đăng nhập (chống tự xóa/tự hạ quyền)
$current_admin_id = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
$actor_is_super   = function_exists('isSuperAdmin') && isSuperAdmin();
$actor_is_test    = function_exists('isAdminTest') && isAdminTest();
$assignable_roles = function_exists('assignable_roles_for_actor') ? assignable_roles_for_actor() : [
    'student' => 'Học sinh / Sinh viên',
    'teacher' => 'Giảng viên',
];

$error = '';
$success = '';

// Thư mục lưu trữ avatar upload
$upload_dir = __DIR__ . '/../uploads/avatars/';
if (!file_exists($upload_dir)) {
    @mkdir($upload_dir, 0777, true);
}

// ============================================================================
// HÀM CHUẨN HÓA VAI TRÒ DÙNG RIÊNG CHO TRANG USER
// ============================================================================
if (!function_exists('getUserRoleInfo')) {
    function getUserRoleInfo($role) {
        $r = function_exists('normalizeRole') ? normalizeRole($role) : strtolower(trim((string)$role));
        switch ($r) {
            case 'admin':
                return [
                    'code'  => 'admin',
                    'label' => 'Super Admin',
                    'bg'    => 'bg-danger text-danger'
                ];
            case 'admin_test':
                return [
                    'code'  => 'admin_test',
                    'label' => 'Admin kiểm thử',
                    'bg'    => 'bg-info text-info'
                ];
            case 'teacher':
                return [
                    'code'  => 'teacher',
                    'label' => 'Giảng viên',
                    'bg'    => 'bg-warning text-dark'
                ];
            case 'student':
            default:
                return [
                    'code'  => 'student',
                    'label' => 'Học sinh / Sinh viên',
                    'bg'    => 'bg-primary text-primary'
                ];
        }
    }
}

// ============================================================================
// HÀM HỖ TRỢ XỬ LÝ UPLOAD ẢNH ĐẠI DIỆN
// ============================================================================
function handleAvatarUpload($file_input_name, $upload_dir, &$error_msg) {
    if (!isset($_FILES[$file_input_name]) || $_FILES[$file_input_name]['error'] !== UPLOAD_ERR_OK) {
        return null;
    }

    $file = $_FILES[$file_input_name];
    $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    $max_size = 3 * 1024 * 1024; // Giới hạn 3MB

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if (!in_array($ext, $allowed_exts)) {
        $error_msg = 'Ảnh đại diện không hợp lệ! Chỉ chấp nhận file JPG, PNG, WEBP, GIF.';
        return false;
    }

    if ($file['size'] > $max_size) {
        $error_msg = 'Dung lượng ảnh quá lớn! Tối đa 3MB.';
        return false;
    }

    $new_filename = 'avatar_' . time() . '_' . uniqid() . '.' . $ext;
    $target_file = $upload_dir . $new_filename;

    if (move_uploaded_file($file['tmp_name'], $target_file)) {
        return 'uploads/avatars/' . $new_filename;
    }

    $error_msg = 'Không thể tải ảnh lên máy chủ!';
    return false;
}

// ============================================================================
// 1. XỬ LÝ CÁC HÀNH ĐỘNG CRUD (POST)
// ============================================================================
$action = '';

// Xác định phương thức HTTP an toàn
$requestMethod = strtoupper(
    (string) (filter_input(INPUT_SERVER, 'REQUEST_METHOD') ?: ($_SERVER['REQUEST_METHOD'] ?? 'GET'))
);

// Chỉ xử lý CRUD khi nhận yêu cầu POST
if ($requestMethod === 'POST') {

    // Kiểm tra CSRF trước khi xử lý dữ liệu
    if (function_exists('verify_csrf')) {
        verify_csrf();
    }

    $action = trim((string) ($_POST['action'] ?? ''));

    // Giữ nguyên toàn bộ các nhánh xử lý CRUD phía dưới

    // ------------------------------------------------------------------------
    // A. THÊM NGƯỜI DÙNG MỚI (CREATE)
    // ------------------------------------------------------------------------
    if ($action === 'add') {
        $username = trim($_POST['username'] ?? '');
        $fullname = trim($_POST['fullname'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $role     = function_exists('normalizeRole')
            ? normalizeRole($_POST['role'] ?? 'student')
            : ($_POST['role'] ?? 'student');

        if ($username === '' || $password === '' || $fullname === '') {
            $error = 'Vui lòng điền đầy đủ Tên đăng nhập, Họ tên và Mật khẩu!';
        } elseif (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
            $error = 'Tên đăng nhập phải dài 3–50 ký tự, chỉ gồm chữ không dấu, số, dấu chấm, gạch dưới hoặc gạch ngang.';
        } elseif (strlen($password) < 8) {
            $error = 'Mật khẩu phải có ít nhất 8 ký tự.';
        } elseif (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Định dạng Email không hợp lệ!';
        } elseif (function_exists('can_assign_role') && !can_assign_role($role)) {
            $error = 'Bạn không có quyền tạo tài khoản với vai trò này!';
        } else {
            $uploaded_avatar = handleAvatarUpload('avatar', $upload_dir, $error);

            if ($error === '') {
                $user_data = [
                    'username' => $username,
                    'fullname' => $fullname,
                    'email'    => $email,
                    'password' => $password,
                    'role'     => $role,
                    'avatar'   => $uploaded_avatar ?: ''
                ];

                if (function_exists('addUser')) {
                    $result = addUser($user_data);
                    if ($result) {
                        $success = 'Thêm tài khoản người dùng mới thành công!';
                    } else {
                        if ($uploaded_avatar && strpos($uploaded_avatar, 'uploads/avatars/') === 0) {
                            $new_file = dirname(__DIR__) . '/' . $uploaded_avatar;
                            if (is_file($new_file)) @unlink($new_file);
                        }
                        $error = 'Thêm thất bại! Kiểm tra tên đăng nhập/email trùng, quyền và nhật ký PHP.';
                    }
                } else {
                    $error = 'Hệ thống thiếu hàm addUser().';
                }
            }
        }
    }

      // ------------------------------------------------------------------------
      // B. CẬP NHẬT NGƯỜI DÙNG (UPDATE)
      // ------------------------------------------------------------------------
      elseif ($action === 'edit') {
          $user_id       = intval($_POST['user_id'] ?? 0);
          $fullname      = trim($_POST['fullname'] ?? '');
          $email         = trim($_POST['email'] ?? '');
          $role          = function_exists('normalizeRole')
              ? normalizeRole($_POST['role'] ?? 'student')
              : ($_POST['role'] ?? 'student');
          $password      = $_POST['password'] ?? '';
          $remove_avatar = isset($_POST['remove_avatar']) && $_POST['remove_avatar'] == '1';
          $status        = $_POST['status'] ?? null;
          $want_protect  = isset($_POST['is_protected']) ? (int)!empty($_POST['is_protected']) : null;

          $target = function_exists('getUserById') ? getUserById($user_id) : null;

          if ($user_id <= 0 || empty($fullname) || !$target) {
              $error = 'Dữ liệu chỉnh sửa không hợp lệ!';
          } elseif (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
              $error = 'Định dạng Email không hợp lệ!';
          } elseif (function_exists('can_manage_user') && !can_manage_user($target, 'edit')) {
              $error = 'Bạn không có quyền chỉnh sửa tài khoản này (có thể là tài khoản được bảo vệ hoặc Super Admin)!';
          } elseif ($user_id === $current_admin_id && $role !== normalizeRole($target['role'] ?? 'admin') && normalizeRole($target['role'] ?? '') === 'admin' && $role !== 'admin') {
              $error = 'Bạn không thể tự hạ quyền Super Admin của chính mình!';
          } elseif ($role !== ($target['role'] ?? '') && function_exists('can_assign_role') && !can_assign_role($role)) {
              $error = 'Bạn không có quyền gán vai trò này!';
          } elseif (function_exists('can_manage_user') && !can_manage_user($target, 'change_role') && $role !== normalizeRole($target['role'] ?? 'student')) {
              $error = 'Bạn không được phép đổi quyền của tài khoản này!';
          } else {
              $previous_avatar_path = $target['avatar'] ?? '';
              $avatar_path = $previous_avatar_path;

              if ($remove_avatar) {
                  // File cũ chỉ xóa sau khi cập nhật database thành công.
                  $avatar_path = '';
              }

              $new_avatar = handleAvatarUpload('avatar', $upload_dir, $error);
              if ($new_avatar) {
                  // File cũ chỉ xóa sau khi cập nhật database thành công.
                  $avatar_path = $new_avatar;
              }

              if ($error === '') {
                  $update_payload = [
                      'fullname' => $fullname,
                      'email'    => $email,
                      'role'     => $role,
                      'avatar'   => $avatar_path
                  ];

                  if (!empty($password)) {
                      $update_payload['password'] = $password;
                  }
                  if ($status !== null && in_array($status, ['active', 'inactive', 'blocked'], true)) {
                      if (function_exists('can_manage_user') && can_manage_user($target, 'lock')) {
                          $update_payload['status'] = $status;
                      } elseif ($status !== ($target['status'] ?? 'active')) {
                          $error = 'Bạn không có quyền khóa/mở khóa tài khoản này!';
                      }
                  }
                  if ($want_protect !== null && function_exists('can_manage_user') && can_manage_user($target, 'set_protected')) {
                      $update_payload['is_protected'] = $want_protect;
                  }

                  if ($error === '' && function_exists('updateUser')) {
                      $res = updateUser($user_id, $update_payload);
                      if ($res) {
                          if ($previous_avatar_path !== $avatar_path && strpos((string)$previous_avatar_path, 'uploads/avatars/') === 0) {
                              $old_file = dirname(__DIR__) . '/' . $previous_avatar_path;
                              if (is_file($old_file)) @unlink($old_file);
                          }
                          $success = 'Cập nhật thông tin tài khoản thành công!';
                      } else {
                          if (!empty($new_avatar) && strpos($new_avatar, 'uploads/avatars/') === 0) {
                              $new_file = dirname(__DIR__) . '/' . $new_avatar;
                              if (is_file($new_file)) @unlink($new_file);
                          }
                          $error = 'Cập nhật thất bại! Kiểm tra quyền, dữ liệu hoặc email trùng.';
                      }
                  } elseif ($error === '') {
                      $error = 'Hệ thống thiếu hàm updateUser().';
                  }
              }
          }
      }

      // ------------------------------------------------------------------------
      // C. IMPORT NGƯỜI DÙNG TỪ CSV / XLSX
      // Xử lý hoàn toàn trong users.php, không cần import_data.php.
      // ------------------------------------------------------------------------
      elseif ($action === 'import_users') {
          $file = $_FILES['import_file'] ?? null;
          $rows = [];
          $readError = '';
          $maxSize = 5 * 1024 * 1024;

          if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
              $error = 'Không nhận được file upload. Kiểm tra upload_max_filesize và post_max_size trong php.ini.';
          } elseif (($file['size'] ?? 0) > $maxSize) {
              $error = 'File import vượt quá giới hạn 5 MB.';
          } else {
              $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
              if ($ext === 'csv') {
                  $handle = fopen($file['tmp_name'], 'rb');
                  if (!$handle) {
                      $readError = 'Không mở được file CSV.';
                  } else {
                      $first = fgets($handle);
                      if ($first === false) {
                          $readError = 'File CSV rỗng.';
                      } else {
                          rewind($handle);
                          // Các file CSV mẫu được xuất UTF-8 BOM.
                          $sample = fread($handle, 4);
                          rewind($handle);
                          if (substr($sample, 0, 3) === "\xEF\xBB\xBF") fseek($handle, 3);
                          $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
                          while (($r = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                              if (count($r) === 1 && trim((string)$r[0]) === '') continue;
                              $rows[] = $r;
                          }
                      }
                      fclose($handle);
                  }
              } elseif ($ext === 'xlsx') {
                  if (!class_exists('ZipArchive') || !class_exists('DOMDocument')) {
                      $readError = 'PHP thiếu extension zip hoặc dom. Hãy bật trong php.ini.';
                  } else {
                      $zip = new ZipArchive();
                      if ($zip->open($file['tmp_name']) !== true) {
                          $readError = 'Không mở được XLSX. Hãy lưu lại đúng định dạng Excel Workbook (.xlsx).';
                      } else {
                          $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
                          $shared = [];
                          $xml = $zip->getFromName('xl/sharedStrings.xml');
                          if ($xml !== false) {
                              $doc = new DOMDocument();
                              if (@$doc->loadXML($xml, LIBXML_NONET)) {
                                  $xp = new DOMXPath($doc);
                                  $xp->registerNamespace('m', $ns);
                                  foreach ($xp->query('//m:si') as $si) {
                                      $textValue = '';
                                      foreach ($xp->query('.//m:t', $si) as $t) $textValue .= $t->textContent;
                                      $shared[] = $textValue;
                                  }
                              }
                          }
                          $paths = [];
                          for ($i = 0; $i < $zip->numFiles; $i++) {
                              $name = $zip->getNameIndex($i);
                              if (preg_match('~^xl/worksheets/sheet[0-9]+\.xml$~', $name)) $paths[] = $name;
                          }
                          natsort($paths);
                          foreach ($paths as $path) {
                              $xml = $zip->getFromName($path);
                              $doc = new DOMDocument();
                              if ($xml === false || !@$doc->loadXML($xml, LIBXML_NONET)) continue;
                              $xp = new DOMXPath($doc);
                              $xp->registerNamespace('m', $ns);
                              $sheetRows = [];
                              foreach ($xp->query('//m:sheetData/m:row') as $xmlRow) {
                                  $out = [];
                                  foreach ($xp->query('./m:c', $xmlRow) as $cell) {
                                      if (!$cell instanceof DOMElement) continue;
                                      $ref = strtoupper($cell->getAttribute('r'));
                                      if (!preg_match('/^([A-Z]+)[0-9]+$/', $ref, $match)) continue;
                                      $col = 0;
                                      foreach (str_split($match[1]) as $letter) $col = $col * 26 + ord($letter) - 64;
                                      $type = $cell->getAttribute('t');
                                      $v = $xp->query('./m:v', $cell);
                                      $value = $v->length ? $v->item(0)->textContent : '';
                                      if ($type === 's') $value = $shared[(int)$value] ?? '';
                                      if ($type === 'inlineStr') {
                                          $value = '';
                                          foreach ($xp->query('.//m:is//m:t', $cell) as $t) $value .= $t->textContent;
                                      }
                                      $out[$col - 1] = trim($value);
                                  }
                                  if ($out) {
                                      $max = max(array_keys($out));
                                      $sheetRows[] = array_replace(array_fill(0, $max + 1, ''), $out);
                                  }
                              }
                              if ($sheetRows) {
                                  if ($rows) array_shift($sheetRows); // tiêu đề của sheet tiếp theo
                                  foreach ($sheetRows as $r) $rows[] = $r;
                              }
                          }
                          $zip->close();
                      }
                  }
              } else {
                  $readError = 'Chỉ chấp nhận .csv hoặc .xlsx (không hỗ trợ .xls).';
              }

              if ($readError !== '') $error = $readError;
              elseif (!$rows) $error = 'File không có dữ liệu. Kiểm tra dòng tiêu đề và định dạng CSV/XLSX.';
              else {
                  $normalize = function ($s) {
                      $s = trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$s));
                      $s = mb_strtolower($s, 'UTF-8');
                      $s = strtr($s, [
                          'à'=>'a','á'=>'a','ả'=>'a','ã'=>'a','ạ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ẳ'=>'a','ẵ'=>'a','ặ'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ẩ'=>'a','ẫ'=>'a','ậ'=>'a',
                          'è'=>'e','é'=>'e','ẻ'=>'e','ẽ'=>'e','ẹ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ể'=>'e','ễ'=>'e','ệ'=>'e',
                          'ì'=>'i','í'=>'i','ỉ'=>'i','ĩ'=>'i','ị'=>'i',
                          'ò'=>'o','ó'=>'o','ỏ'=>'o','õ'=>'o','ọ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ổ'=>'o','ỗ'=>'o','ộ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ở'=>'o','ỡ'=>'o','ợ'=>'o',
                          'ù'=>'u','ú'=>'u','ủ'=>'u','ũ'=>'u','ụ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ử'=>'u','ữ'=>'u','ự'=>'u',
                          'ỳ'=>'y','ý'=>'y','ỷ'=>'y','ỹ'=>'y','ỵ'=>'y','đ'=>'d'
                      ]);
                      return trim(preg_replace('/[^a-z0-9]+/', '_', $s), '_');
                  };
                  $header = array_map($normalize, array_shift($rows));
                  $aliases = [
                      'username'=>['ten_dang_nhap','username','tai_khoan'],
                      'fullname'=>['ho_va_ten','ho_ten','fullname','full_name'],
                      'password'=>['mat_khau','password'],
                      'confirm_password'=>['xac_nhan_mat_khau','confirm_password'],
                      'email'=>['email'],
                      'role'=>['vai_tro','role'],
                      'status'=>['trang_thai','status']
                  ];
                  $map = [];
                  foreach ($aliases as $key => $options) {
                      foreach ($options as $alias) {
                          $idx = array_search($alias, $header, true);
                          if ($idx !== false) { $map[$key] = $idx; break; }
                      }
                  }
                  if (count($map) !== 7) {
                      $error = 'Thiếu cột: ' . implode(', ', array_diff(array_keys($aliases), array_keys($map))) . '. Hãy dùng đúng file mẫu 7 cột.';
                  } elseif (!isset($pdo) || !($pdo instanceof PDO) || !function_exists('getUsersForManagement')) {
                      $error = 'Thiếu kết nối PDO hoặc hàm getUsersForManagement() trong includes/data.php.';
                  } else {
                      $inserted = 0; $skipped = 0; $rowErrors = [];
                      $knownNames = []; $knownEmails = [];
                      foreach ((array)getUsersForManagement() as $u) {
                          foreach (['username'] as $k) {
                              if (!empty($u[$k])) $knownNames[strtolower(trim((string)$u[$k]))] = true;
                          }
                          if (!empty($u['email'])) $knownEmails[strtolower(trim((string)$u['email']))] = true;
                      }
                      foreach ($rows as $i => $row) {
                          $line = $i + 2;
                          $get = function ($key) use ($row, $map) { return (string)($row[$map[$key]] ?? ''); };
                          $username = trim($get('username'));
                          $fullname = trim($get('fullname'));
                          $password = $get('password');
                          $confirm = $get('confirm_password');
                          $email = trim($get('email'));
                          $role = strtolower(trim($get('role')));
                          $status = strtolower(trim($get('status')));
                          if ($username === '' && $fullname === '' && $email === '') continue;
                          $reason = '';
                          if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) $reason = 'Tên đăng nhập không hợp lệ';
                          elseif (!preg_match('/^[\p{L} ]{3,100}$/u', $fullname) || trim($fullname) !== $fullname) $reason = 'Họ tên không hợp lệ (3–100 chữ cái/khoảng trắng)';
                          elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $reason = 'Email không hợp lệ';
                          elseif (strlen($password) < 8 || strlen($password) > 20 || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password) || !preg_match('/[!@#$]/', $password) || preg_match('/\s/', $password)) $reason = 'Mật khẩu không đạt yêu cầu';
                          elseif ($confirm !== $password) $reason = 'Xác nhận mật khẩu không khớp';
                          elseif (!in_array($role, ['admin_test','teacher','student'], true)) $reason = 'Vai trò không hợp lệ';
                          elseif (!in_array($status, ['active','inactive','blocked'], true)) $reason = 'Trạng thái không hợp lệ';
                          elseif (function_exists('can_assign_role') && !can_assign_role($role)) $reason = 'Không đủ quyền tạo vai trò ' . $role;
                          elseif (isset($knownNames[strtolower($username)]) || isset($knownEmails[strtolower($email)])) $reason = 'Tên đăng nhập hoặc email đã tồn tại';
                          elseif ($status !== 'active' && !function_exists('updateUser')) $reason = 'Không thể thiết lập trạng thái';
                          if ($reason !== '') {
                              $skipped++; $rowErrors[] = "Dòng {$line}: {$reason}"; continue;
                          }
                          try {
                              // Ghi trực tiếp theo đúng schema users; không bỏ qua phân quyền đã kiểm tra.
                              $stmt = $pdo->prepare('INSERT INTO users (name, email, username, password_hash, role, status, is_protected, created_at) VALUES (?, ?, ?, ?, ?, ?, 0, NOW())');
                              $result = $stmt->execute([$fullname, $email, $username, password_hash($password, PASSWORD_DEFAULT), $role, $status]);
                              if (!$result) {
                                  $skipped++; $rowErrors[] = "Dòng {$line}: Không lưu được '{$username}'."; continue;
                              }
                              $inserted++;
                              $knownNames[strtolower($username)] = true;
                              $knownEmails[strtolower($email)] = true;

                          } catch (Throwable $ex) {
                              $skipped++; $rowErrors[] = "Dòng {$line}: lỗi database (" . ($ex instanceof PDOException && (string)$ex->getCode() === "23000" ? "Trùng username/email hoặc ràng buộc UNIQUE" : "kiểm tra server log") . ")";
                              error_log('QuizTech import_users line ' . $line . ': ' . $ex->getMessage());
                          }
                      }
                      if ($inserted > 0) {
                          $success = "Import hoàn tất: {$inserted} tài khoản được tạo, {$skipped} dòng bỏ qua.";
                      } else {
                          $error = "Import thất bại: 0 tài khoản được tạo, {$skipped} dòng bị từ chối. " . implode(' | ', array_slice($rowErrors, 0, 5));
                      }
                      if ($rowErrors && $inserted > 0) $error = implode(' | ', array_slice($rowErrors, 0, 10));
                  }
              }
          }
      }

      // ------------------------------------------------------------------------
      // D. XÓA HÀNG LOẠT NGƯỜI DÙNG
      // ------------------------------------------------------------------------
      elseif ($action === 'bulk_delete') {
          $selected_ids = $_POST['selected_ids'] ?? ($_POST['user_ids'] ?? []);
          if (!is_array($selected_ids)) $selected_ids = [];
          $selected_ids = array_slice($selected_ids, 0, 100);
          $selected_ids = array_values(array_unique(array_filter(array_map('intval', $selected_ids), function($id){ return $id > 0; })));
          $selected_ids = array_values(array_diff($selected_ids, [(int)$current_admin_id]));

          if (empty($selected_ids)) {
              $error = 'Vui lòng chọn ít nhất một tài khoản để xóa. Tài khoản đang đăng nhập không thể bị xóa.';
          } else {
              $deleted = 0;
              $skipped = 0;
              if (function_exists('deleteUser') && function_exists('getUserById')) {
                  foreach ($selected_ids as $uid) {
                      if ($uid === (int)$current_admin_id) { $skipped++; continue; }
                      $target = getUserById($uid);
                      if (!$target || !empty($target['is_protected']) || (($target['role'] ?? '') === 'admin') || (function_exists('can_manage_user') && !can_manage_user($target, 'delete'))) {
                          $skipped++;
                          continue;
                      }
                      try {
                          if (deleteUser($uid) && !getUserById($uid)) $deleted++;
                          else $skipped++;
                      } catch (Throwable $ex) {
                          error_log('bulk_delete user ID=' . $uid . ': ' . $ex->getMessage());
                          $skipped++;
                      }
                  }
              }
              if ($deleted > 0) $success = "Đã xóa vĩnh viễn {$deleted} tài khoản; danh sách đã loại bỏ tài khoản được xóa.";
              if ($skipped > 0 || $deleted === 0) $error = "Không xóa được {$skipped} tài khoản: có thể tài khoản đã xóa, được bảo vệ hoặc không đủ quyền.";
          }
      }

      // ------------------------------------------------------------------------
      // E. XÓA NGƯỜI DÙNG (DELETE)
      // ------------------------------------------------------------------------
      elseif ($action === 'delete') {
          $user_id = intval($_POST['user_id'] ?? 0);
          $target  = function_exists('getUserById') ? getUserById($user_id) : null;

          if ($user_id <= 0 || !$target) {
              $error = 'Không tìm thấy tài khoản hoặc ID không hợp lệ. Kiểm tra dữ liệu id từ nút Xóa và getUserById().';
          } elseif ($user_id === $current_admin_id) {
              $error = 'Bạn không thể tự xóa tài khoản đang đăng nhập!';
          } elseif (!empty($target['is_protected']) || (($target['role'] ?? '') === 'admin') || (function_exists('can_manage_user') && !can_manage_user($target, 'delete'))) {
              $error = 'Không có quyền xóa tài khoản này (Super Admin hoặc tài khoản được bảo vệ).';
          } else {
              if (function_exists('deleteUser') && deleteUser($user_id) && !getUserById($user_id)) {
                  $success = 'Đã xóa vĩnh viễn tài khoản thành công!';
              } else {
                  $error = 'Xóa thất bại. Kiểm tra quyền xóa, tài khoản được bảo vệ và các dữ liệu liên quan (khóa ngoại) trong cơ sở dữ liệu.';
              }
          }
      }
  }

  // ============================================================================
  // 2. LẤY DANH SÁCH & LỌC DỮ LIỆU (READ)
  // ============================================================================
  $users_raw = getUsersForManagement();
  $users     = is_array($users_raw) ? $users_raw : [];

  $search = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
  $filter_role = isset($_GET['role']) && is_string($_GET['role']) ? trim($_GET['role']) : '';
  $filter_status = isset($_GET['status']) && is_string($_GET['status']) ? trim($_GET['status']) : '';
  if (!in_array($filter_status, ['', 'active', 'inactive', 'blocked'], true)) $filter_status = '';


  if ($search !== '' || $filter_role !== '' || $filter_status !== '') {
      $users = array_filter($users, function($u) use ($search, $filter_role, $filter_status) {
          $match_q = true;
          $match_r = true;

          if ($search !== '') {
              $name  = isset($u['fullname']) ? $u['fullname'] : ($u['name'] ?? '');
              $email = $u['email'] ?? '';
              $uname = $u['username'] ?? '';
              $match_q = (mb_stripos($name, $search) !== false || mb_stripos($email, $search) !== false || mb_stripos($uname, $search) !== false);
          }

          if ($filter_role !== '') {
              $role_info = getUserRoleInfo($u['role'] ?? 'student');
              $match_r = ($role_info['code'] === $filter_role);
          }

          $match_s = true;
          if ($filter_status !== '') {
              $status_value = strtolower(trim((string)($u['status'] ?? '')));
              if ($status_value === '' && !empty($u['id']) && function_exists('getUserById')) {
                  $detail = getUserById((int)$u['id']);
                  $status_value = strtolower(trim((string)($detail['status'] ?? 'active')));
              }
              $match_s = ($status_value === $filter_status);
          }
          return $match_q && $match_r && $match_s;
      });
  }

  // Pagination logic
  $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
  if (!in_array($limit, [10, 25, 50, 100])) $limit = 10;
  // Sap xep theo ID that tu database.
  $users = array_values($users);
  usort($users, static function ($a, $b) {
      return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
  });
  $total_records = count($users);
  $current_page = isset($_GET['page']) && is_scalar($_GET['page']) ? (int)$_GET['page'] : 1;
  $current_page = max(1, min($current_page, max(1, (int)ceil($total_records / $limit))));
  $start = ($current_page - 1) * $limit;
  $users_paginated = array_slice($users, $start, $limit);

  include '../includes/header_admin.php';
  ?>

  <style>
    .users-wrapper {
      animation: fadeIn 0.35s ease-in-out;
    }

    .creative-table-card {
      border-radius: 1.25rem !important;
      overflow: hidden;
    }

    .creative-table {
      border-collapse: separate;
      border-spacing: 0 0.5rem;
    }

    .creative-table thead th {
      border: none;
      font-weight: 700;
      font-size: 0.75rem;
      letter-spacing: 0.06em;
      color: #64748b;
      padding: 0.85rem 1rem;
      background: transparent;
    }

    .creative-table tbody tr {
      background: #ffffff;
      transition: all 0.25s ease;
    }

    .creative-table tbody tr td {
      border: none;
      padding: 0.85rem 1rem;
      background: #f8fafc;
    }

    .creative-table tbody tr td:first-child {
      border-top-left-radius: 0.85rem;
      border-bottom-left-radius: 0.85rem;
    }

    .creative-table tbody tr td:last-child {
      border-top-right-radius: 0.85rem;
      border-bottom-right-radius: 0.85rem;
    }

    .creative-table tbody tr:hover td {
      background: #f1f5f9;
    }

    .avatar-cell-wrapper {
      position: relative;
      width: 44px;
      height: 44px;
      cursor: pointer;
      border-radius: 50%;
      overflow: hidden;
      transition: transform 0.2s ease, box-shadow 0.2s ease;
    }

    .avatar-cell-wrapper:hover {
      transform: scale(1.1);
      box-shadow: 0 6px 16px rgba(124, 58, 237, 0.35);
    }

    .avatar-img-table {
      width: 100%;
      height: 100%;
      object-fit: cover;
      border: 2px solid #a855f7;
      border-radius: 50%;
    }

    .avatar-overlay-icon {
      position: absolute;
      inset: 0;
      background: rgba(124, 58, 237, 0.65);
      color: #ffffff;
      display: flex;
      align-items: center;
      justify-content: center;
      opacity: 0;
      transition: opacity 0.2s ease;
      font-size: 0.9rem;
      border-radius: 50%;
    }

    .avatar-cell-wrapper:hover .avatar-overlay-icon {
      opacity: 1;
    }

    .avatar-initial-table {
      width: 44px;
      height: 44px;
      border-radius: 50%;
      background: linear-gradient(135deg, #a855f7, #6d28d9);
      color: #ffffff;
      font-weight: 700;
      font-size: 1rem;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      transition: transform 0.2s ease;
    }

    .avatar-initial-table:hover {
      transform: scale(1.1);
    }

    .search-box-group .form-control,
    .search-box-group .form-select {
      border-radius: 0.75rem;
    }

    .action-btn-circle {
      width: 34px;
      height: 34px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      border-radius: 50%;
      transition: all 0.2s ease;
    }
    .action-btn-circle:hover {
      transform: scale(1.12);
    }


    /* ===== Đồng bộ giao diện Admin: Rooms / Exams / Subjects ===== */
    .users-wrapper .admin-page-head { border:0!important; border-radius:1.25rem!important; overflow:hidden; box-shadow:0 .35rem 1rem rgba(46,16,101,.12)!important; }
    .users-wrapper .creative-table-card { border:1px solid #eef2f7!important; border-radius:1.25rem!important; box-shadow:0 8px 26px rgba(15,23,42,.055)!important; }
    .users-wrapper .creative-table { border-collapse:separate; border-spacing:0 .5rem; }
    .users-wrapper .creative-table tbody td { background:#f8fafc; padding:.9rem 1rem; }
    .users-wrapper .creative-table tbody tr:hover td { background:#f1f5f9; }
    .users-wrapper .action-btn-circle { width:34px; height:34px; border-radius:.55rem!important; border:1px solid #e9edf4!important; background:#fff!important; box-shadow:0 2px 8px rgba(15,23,42,.04); }
    .users-wrapper .action-btn-circle:hover { transform:translateY(-1px) scale(1.04); }
    .users-wrapper .toolbar-action-btn { height:40px; border-radius:.65rem; font-weight:600; white-space:nowrap; }
    .users-wrapper .btn-import { border-color:#16a34a; color:#15803d; background:#fff; }
    .users-wrapper .btn-import:hover { background:#f0fdf4; color:#166534; border-color:#16a34a; }
    .users-wrapper .form-control:focus, .users-wrapper .form-select:focus { border-color:#a78bfa!important; box-shadow:0 0 0 .2rem rgba(124,58,237,.10)!important; }
    .qt-modern-modal .modal-content { border:0!important; border-radius:1.25rem!important; overflow:hidden; box-shadow:0 24px 60px rgba(15,23,42,.18)!important; }
    .qt-modern-modal .modal-header { padding:1rem 1.25rem!important; border-bottom:1px solid #eef2f7!important; background:#fff!important; color:#0f172a!important; }
    .qt-modern-modal .modal-title { color:#0f172a!important; font-weight:700!important; }
    .qt-modern-modal .modal-body { padding:1.25rem!important; background:#fff!important; }
    .qt-modern-modal .modal-footer { padding:1rem 1.25rem!important; border-top:1px solid #eef2f7!important; background:#fff!important; }
    .qt-modern-modal .form-control, .qt-modern-modal .form-select { min-height:44px; border-radius:.7rem!important; border-color:#e2e8f0; }
    .qt-modern-modal .btn-close { filter:none!important; }
    .qt-import-modal .modal-dialog { max-width:760px; }
    .qt-import-modal .import-dropzone { border:2px dashed #cbd5e1; border-radius:1rem; padding:1.1rem; background:#f8fafc; }
    @media(max-width:767.98px){ .users-wrapper .admin-page-head .card-body{align-items:stretch!important}.users-wrapper .admin-head-actions{width:100%}.users-wrapper .admin-head-actions .btn{flex:1 1 auto}.qt-modern-modal .modal-dialog{margin:.75rem} }


    .users-wrapper .min-w-0 { min-width: 0; }
    .users-wrapper .avatar-cell-wrapper, .users-wrapper .avatar-initial-table { width: 42px; height: 42px; }
  
/* Refresh — shared Admin toolbar */
.qt-refresh-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:42px;padding:8px 16px;border:1px solid #cbd5e1;border-radius:11px;background:#fff;color:#475569;font-size:13px;font-weight:700;white-space:nowrap;cursor:pointer;transition:background .2s,border-color .2s,color .2s}
.qt-refresh-btn:hover{background:#f5f3ff;border-color:#8b5cf6;color:#6d28d9}
.qt-refresh-btn:focus-visible{outline:3px solid #ddd6fe;outline-offset:2px}
.qt-refresh-btn:disabled{opacity:.65;cursor:wait}
.qt-refresh-btn.is-loading i{animation:qtRefreshSpin .7s linear infinite}
@keyframes qtRefreshSpin{to{transform:rotate(360deg)}}
@media(max-width:575.98px){.qt-refresh-btn{width:100%}}

</style>


  <link rel="stylesheet" href="../assets/css/qt-admin-five-pages-import-safe.css?v=20261027">
  <div class="container-fluid px-0 users-wrapper">

      <!-- Header Banner -->
      <div class="card border-0 text-white mb-4 shadow-sm admin-page-head">
        <div class="card-body p-3 p-md-4 d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3">
          <div>
            <h3 class="fw-bold mb-1 fs-4"><i class="bi bi-people-fill me-2"></i>Quản lý người dùng</h3>
            <div class="text-white-50 small"><?= $total_records ?> tài khoản</div>
          </div>
          <div class="d-flex gap-2 flex-wrap admin-head-actions">
            <button type="button" class="btn btn-light text-success toolbar-action-btn btn-import px-3" data-bs-toggle="modal" data-bs-target="#modalImportUser">
              <i class="bi bi-file-earmark-arrow-up me-1"></i> Import Excel/CSV
            </button>
            <button type="button" class="btn btn-light text-primary toolbar-action-btn px-3" data-bs-toggle="modal" data-bs-target="#modalAddUser">
              <i class="bi bi-person-plus-fill me-1"></i> Thêm tài khoản
            </button>
          </div>
        </div>
      </div>

    <!-- Thông báo Lỗi / Thành công -->
    <?php if (!empty($error)): ?>
      <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm rounded-3 mb-4" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= e($error) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endif; ?>

    <?php if (!empty($success)): ?>
      <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm rounded-3 mb-4" role="alert">
        <i class="bi bi-check-circle-fill me-2"></i> <?= e($success) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endif; ?>

    <?php
    $dt_config = [
        'search_placeholder' => 'Tìm theo tên, email, tài khoản...',
        'filters' => [
            [
                'name' => 'role',
                'options' => [
                    'student' => 'Học sinh / Sinh viên',
                    'teacher' => 'Giảng viên',
                    'admin_test' => 'Admin kiểm thử',
                    'admin' => 'Super Admin'
                ],
                'selected' => $filter_role,
                'default_label' => '-- Tất cả vai trò --'
            ],
            [
                'name' => 'status',
                'options' => ['active' => 'Đang hoạt động', 'inactive' => 'Tạm ngưng', 'blocked' => 'Đã khóa'],
                'selected' => $filter_status,
                'default_label' => '-- Tất cả trạng thái --'
            ]
        ],
        'bulk_action' => 'bulk_delete',
        'checkbox_name' => 'selected_ids[]',
        'bulk_action_url' => 'users.php',
        'columns' => [
            ['label' => 'TÀI KHOẢN', 'key' => 'account_cell', 'width' => '390px'],
            ['label' => 'VAI TRÒ', 'key' => 'role_cell'],
            ['label' => 'TRẠNG THÁI', 'key' => 'status_cell', 'align' => 'center'],
            ['label' => 'THAO TÁC', 'key' => 'actions_cell', 'align' => 'end']
        ],
        'row_renderer' => function($row, $col_key) use ($current_admin_id) {
            $uid = (int)($row['id'] ?? 0);

            /*
            * getUsers() ở một số phiên bản chỉ trả các cột dùng cho danh sách.
            * Lấy thêm bản ghi chi tiết một lần/user để avatar Profile và bảng Users
            * luôn dùng cùng dữ liệu users.avatar.
            */
            static $detail_cache = [];
            $detail = [];
            if ($uid > 0 && function_exists('getUserById')) {
                if (!array_key_exists($uid, $detail_cache)) {
                    $tmp = getUserById($uid);
                    $detail_cache[$uid] = is_array($tmp) ? $tmp : [];
                }
                $detail = $detail_cache[$uid];
            }

            // Tên tài khoản: hỗ trợ cả schema username và schema cũ dùng name.
            $username_val = trim((string)(
                $row['username']
                ?? $detail['username']
                ?? $row['name']
                ?? $detail['name']
                ?? ''
            ));

            $email_val = trim((string)(
                $row['email']
                ?? $detail['email']
                ?? ''
            ));

            $user_disp_name = trim((string)(
                $row['fullname']
                ?? $detail['fullname']
                ?? $row['full_name']
                ?? $detail['full_name']
                ?? $row['display_name']
                ?? $detail['display_name']
                ?? ''
            ));

            // Không còn hiển thị @N/A.
            if ($username_val === '') {
                $username_val = $email_val !== '' ? $email_val : ('user_' . $uid);
            }
            if ($user_disp_name === '') {
                $user_disp_name = $username_val;
            }
            if ($email_val === '') {
                $email_val = 'Chưa cập nhật email';
            }

            $initial_char = mb_strtoupper(mb_substr($user_disp_name, 0, 1, 'UTF-8'), 'UTF-8');
            $role_info = getUserRoleInfo($row['role'] ?? ($detail['role'] ?? 'student'));
            $is_protected = !empty($row['is_protected'] ?? $detail['is_protected'] ?? false);
            $can_edit = function_exists('can_manage_user') && can_manage_user(array_merge($row, $detail), 'edit');
            $can_delete = function_exists('can_manage_user') && can_manage_user(array_merge($row, $detail), 'delete') && $uid !== (int)$current_admin_id && !$is_protected && $role_info['code'] !== 'admin';

            // ===== AVATAR DÙNG CHUNG PROFILE / HEADER / USERS TABLE =====
            $has_avatar = false;
            $avatar_url = '';
            $raw_avatar = trim((string)(
                $row['avatar']
                ?? $detail['avatar']
                ?? $row['avatar_url']
                ?? $detail['avatar_url']
                ?? $row['profile_image']
                ?? $detail['profile_image']
                ?? $row['profile_picture']
                ?? $detail['profile_picture']
                ?? ''
            ));

            if ($raw_avatar !== '') {
                if (preg_match('#^https?://#i', $raw_avatar)) {
                    $has_avatar = true;
                    $avatar_url = $raw_avatar;
                } else {
                    $clean_path = str_replace('\\', '/', $raw_avatar);
                    while (strpos($clean_path, '../') === 0) {
                        $clean_path = substr($clean_path, 3);
                    }
                    $clean_path = ltrim($clean_path, '/');

                    $candidate_paths = [$clean_path];
                    if (strpos($clean_path, 'uploads/') !== 0) {
                        $candidate_paths[] = 'uploads/' . $clean_path;
                    }
                    if (strpos($clean_path, 'uploads/avatars/') !== 0) {
                        $candidate_paths[] = 'uploads/avatars/' . basename($clean_path);
                    }
                    $candidate_paths = array_values(array_unique(array_filter($candidate_paths)));

                    foreach ($candidate_paths as $candidate) {
                        $server_file_path = dirname(__DIR__) . '/' . $candidate;
                        if (is_file($server_file_path)) {
                            $has_avatar = true;
                            $avatar_url = '../' . $candidate . '?v=' . filemtime($server_file_path);
                            break;
                        }
                    }
                }
            }

            switch ($col_key) {
                case 'account_cell':
                    $avatar_html = $has_avatar
                        ? '<div class="avatar-cell-wrapper flex-shrink-0" data-bs-toggle="modal" data-bs-target="#modalViewAvatar" data-name="'.e($user_disp_name).'" data-username="'.e($username_val).'" data-email="'.e($email_val).'" data-role="'.e($role_info['label']).'" data-avatar="'.e($avatar_url).'" data-has-avatar="true" data-initial="'.e($initial_char).'" title="Xem ảnh đại diện"><img src="'.e($avatar_url).'" alt="'.e($username_val).'" class="avatar-img-table"><div class="avatar-overlay-icon"><i class="bi bi-zoom-in"></i></div></div>'
                        : '<div class="avatar-initial-table flex-shrink-0" data-bs-toggle="modal" data-bs-target="#modalViewAvatar" data-name="'.e($user_disp_name).'" data-username="'.e($username_val).'" data-email="'.e($email_val).'" data-role="'.e($role_info['label']).'" data-avatar="" data-has-avatar="false" data-initial="'.e($initial_char).'" title="Xem thông tin">'.e($initial_char).'</div>';

                    $prot = $is_protected
                        ? ' <span class="badge bg-dark bg-opacity-10 text-dark border rounded-pill ms-1" style="font-size:.62rem">Protected</span>'
                        : '';

                    return '<div class="d-flex align-items-center gap-3">'
                        .$avatar_html.
                        '<div class="min-w-0">'
                        .'<div class="small text-secondary mb-1"><span class="badge bg-light text-primary border">ID #'. $uid .'</span></div>'
                        .'<div class="fw-bold text-dark text-truncate">'.e($user_disp_name).$prot.'</div>'
                        .'<div class="small text-muted text-truncate">'.e($username_val).'</div>'
                        .'<div class="small text-muted text-truncate" style="max-width:280px">'.e($email_val).'</div>'
                        .'</div></div>';

                case 'role_cell':
                    return '<span class="badge '.$role_info['bg'].' bg-opacity-10 border border-current rounded-pill px-2.5 py-1" style="font-size:.725rem;">'.e($role_info['label']).'</span>';

                case 'status_cell':
                    $status = strtolower((string)($row['status'] ?? ($detail['status'] ?? 'active')));
                    $statusMap = [
                        'active'   => ['Đang hoạt động', 'success', 'bi-check-circle-fill'],
                        'inactive' => ['Tạm ngưng', 'secondary', 'bi-pause-circle-fill'],
                        'blocked'  => ['Đã khóa', 'danger', 'bi-lock-fill']
                    ];
                    $st = $statusMap[$status] ?? $statusMap['active'];
                    return '<span class="badge bg-'.$st[1].' bg-opacity-10 text-'.$st[1].' border border-'.$st[1].' border-opacity-25 rounded-pill px-2 py-1"><i class="bi '.$st[2].' me-1"></i>'.e($st[0]).'</span>';

                case 'actions_cell':
                    $del_btn = !$can_delete
                        ? '<button type="button" class="btn btn-sm btn-light text-muted action-btn-circle opacity-50" disabled title="Không thể xóa"><i class="bi bi-trash"></i></button>'
                        : '<button type="button" class="btn btn-sm btn-light text-danger action-btn-circle qt-delete-user" data-user-id="'.$uid.'" data-user-name="'.e($username_val).'" title="Xóa vĩnh viễn tài khoản"><i class="bi bi-trash"></i></button>' ;

                    $edit_btn = !$can_edit
                        ? '<button type="button" class="btn btn-sm btn-light text-muted action-btn-circle opacity-50" disabled title="Không thể sửa (protected)"><i class="bi bi-pencil-fill"></i></button>'
                        : '<button type="button" class="btn btn-sm btn-light text-primary action-btn-circle btn-edit-user" data-bs-toggle="modal" data-bs-target="#modalEditUser" data-id="'.$uid.'" data-username="'.e($username_val).'" data-fullname="'.e($user_disp_name).'" data-email="'.e($email_val === 'Chưa cập nhật email' ? '' : $email_val).'" data-role="'.e($role_info['code']).'" data-status="'.e($row['status'] ?? ($detail['status'] ?? 'active')).'" data-protected="'.($is_protected ? '1' : '0').'" data-avatar="'.e($avatar_url).'" data-has-avatar="'.($has_avatar ? 'true' : 'false').'" title="Chỉnh sửa"><i class="bi bi-pencil-fill"></i></button>';

                    return '<div class="d-flex align-items-center justify-content-end gap-1">'
                        .'<button type="button" class="btn btn-sm btn-light action-btn-circle" style="color:#7c3aed;background-color:#f3e8ff" data-bs-toggle="modal" data-bs-target="#modalViewAvatar" data-name="'.e($user_disp_name).'" data-username="'.e($username_val).'" data-email="'.e($email_val).'" data-role="'.e($role_info['label']).'" data-avatar="'.e($avatar_url).'" data-has-avatar="'.($has_avatar ? 'true' : 'false').'" data-initial="'.e($initial_char).'" title="Xem chi tiết"><i class="bi bi-eye-fill"></i></button>'
                        .$edit_btn.$del_btn.'</div>';
            }

            return '';
        }
    ];

    // Render bảng và đặt nút Refresh NGAY TRONG hàng tìm kiếm/bộ lọc.
    ob_start();
    render_datatable($dt_config, $users_paginated, $total_records, $current_page, $limit);
    $qtTableHtml = ob_get_clean();
    $qtRefreshHref = 'users.php?refresh=' . time();
    $qtRefreshControl = '<div class="col-12 col-md-6 col-lg-3 qt-users-refresh-col">'
        . '<a id="qtUsersRefreshLink" class="qt-refresh-btn text-decoration-none w-100" href="'
        . htmlspecialchars($qtRefreshHref, ENT_QUOTES, 'UTF-8')
        . '" aria-label="Làm mới danh sách người dùng">'
        . '<i class="bi bi-arrow-clockwise" aria-hidden="true"></i><span>Làm mới</span></a></div>';
    // Component đang dùng: tìm form bộ lọc, thêm ngay trước các input ẩn.
    $qtFormStart = strpos($qtTableHtml, 'id="dt-filter-form"');
    if ($qtFormStart !== false) {
        $qtFormEnd = strpos($qtTableHtml, '</form>', $qtFormStart);
        if ($qtFormEnd !== false) {
            $qtFormPart = substr($qtTableHtml, $qtFormStart, $qtFormEnd - $qtFormStart);
            $qtFormPart = preg_replace('/col-12 col-lg-5/', 'col-12 col-lg-3', $qtFormPart, 1);
            $qtHiddenPos = strpos($qtFormPart, '<input type="hidden" name="limit"');
            if ($qtHiddenPos !== false) {
                $qtFormPart = substr_replace($qtFormPart, $qtRefreshControl . "\n", $qtHiddenPos, 0);
            } else {
                $qtFormPart .= $qtRefreshControl;
            }
            $qtTableHtml = substr_replace($qtTableHtml, $qtFormPart, $qtFormStart, $qtFormEnd - $qtFormStart);
        }
    }
    echo $qtTableHtml;
    ?>
    <form id="qtDeleteUserForm" method="POST" action="users.php" class="d-none">
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="user_id" id="qtDeleteUserId" value="">
      <?php if (function_exists('csrf_field')) csrf_field(); ?>
    </form>
    <script>
    document.addEventListener('click', function(event) {
        const btn = event.target.closest('.qt-delete-user');
        if (!btn) return;
        event.preventDefault();
        const form = document.getElementById('qtDeleteUserForm');
        const idField = document.getElementById('qtDeleteUserId');
        if (!form || !idField) return;
        const id = btn.getAttribute('data-user-id');
        const name = btn.getAttribute('data-user-name') || id;
        if (!/^\d+$/.test(id)) return;
        if (!confirm('XÓA VĨNH VIỄN tài khoản ' + name + ' và các dữ liệu liên quan? Không thể hoàn tác.')) return;
        idField.value = id;
        form.submit();
    });
    </script>
    <?php
    ?>

  </div>

  <!-- ============================================================================ -->
  <!-- MODAL 1: XEM CHI TIẾT AVATAR & THÔNG TIN -->
  <!-- ============================================================================ -->
  <div class="modal fade" id="modalViewAvatar" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered qt-modern-modal">
      <div class="modal-content border-0 shadow-lg" style="border-radius: 1.5rem; overflow: hidden;">
        <div class="modal-header text-white border-0 py-3 px-4" style="background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 100%);">
          <h5 class="modal-title fw-bold fs-6 d-flex align-items-center gap-2">
            <i class="bi bi-image text-warning"></i> Chi tiết ảnh đại diện
          </h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body p-4 text-center bg-light">
          <div id="avatarModalImgContainer" class="d-flex align-items-center justify-content-center my-2" style="min-height: 220px;"></div>
          <div class="mt-3 pt-3 border-top">
            <h5 class="fw-bold text-dark mb-0" id="avatarModalName">--</h5>
            <div class="text-muted small mb-2" id="avatarModalUsername">@--</div>
            <div class="d-flex justify-content-center align-items-center flex-wrap gap-2 mt-2">
              <span class="badge rounded-pill px-3 py-1.5" style="background: #f3e8ff; color: #6b21a8; font-weight: 600;" id="avatarModalRole">--</span>
              <span class="text-muted small" id="avatarModalEmail"><i class="bi bi-envelope me-1"></i>--</span>
            </div>
          </div>
        </div>
        <div class="modal-footer border-0 bg-white justify-content-between py-3 px-4">
          <div id="avatarOpenOriginalBtn"></div>
          <button type="button" class="btn btn-secondary rounded-3 px-4 fw-semibold ms-auto" data-bs-dismiss="modal">Đóng</button>
        </div>
      </div>
    </div>
  </div>

  <!-- ============================================================================ -->
  <!-- MODAL 2: THÊM NGƯỜI DÙNG MỚI (CREATE) -->
  <!-- ============================================================================ -->
  <div class="modal fade" id="modalAddUser" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered qt-modern-modal">
      <div class="modal-content border-0 shadow-lg" style="border-radius: 1.25rem;">
        <div class="modal-header border-0 pb-0 pt-4 px-4">
          <h5 class="modal-title fw-bold text-dark"><i class="bi bi-person-plus text-primary me-2"></i>Thêm người dùng mới</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form method="POST" action="users.php" enctype="multipart/form-data">
          <input type="hidden" name="action" value="add">
          <?php if (function_exists('csrf_field')) csrf_field(); ?>
          <div class="modal-body p-4">
            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Tên đăng nhập <span class="text-danger">*</span></label>
              <input type="text" name="username" class="form-control rounded-3" placeholder="vd: nguyenvana" required>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Họ và tên <span class="text-danger">*</span></label>
              <input type="text" name="fullname" class="form-control rounded-3" placeholder="vd: Nguyễn Văn A" required>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Địa chỉ Email</label>
              <input type="email" name="email" class="form-control rounded-3" placeholder="vd: nva@gmail.com">
            </div>
            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Mật khẩu <span class="text-danger">*</span></label>
              <input type="password" name="password" class="form-control rounded-3" placeholder="Nhập mật khẩu..." required>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Vai trò hệ thống</label>
              <select name="role" class="form-select rounded-3">
                <?php foreach ($assignable_roles as $rval => $rlabel): ?>
                  <option value="<?= e($rval) ?>" <?= $rval === 'student' ? 'selected' : '' ?>><?= e($rlabel) ?></option>
                <?php endforeach; ?>
              </select>
              
            </div>
            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Ảnh đại diện (Tùy chọn)</label>
              <input type="file" name="avatar" class="form-control rounded-3" accept="image/*">
            </div>
          </div>
          <div class="modal-footer border-0 pt-0 pb-4 px-4">
            <button type="button" class="btn btn-light rounded-3 px-3 fw-semibold" data-bs-dismiss="modal">Hủy bỏ</button>
            <button type="submit" class="btn btn-primary rounded-3 px-4 fw-semibold">Thêm tài khoản</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- ============================================================================ -->
  <!-- MODAL 3: SỬA TÀI KHOẢN NGƯỜI DÙNG (UPDATE) -->
  <!-- ============================================================================ -->
  <div class="modal fade" id="modalEditUser" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered qt-modern-modal">
      <div class="modal-content border-0 shadow-lg" style="border-radius: 1.25rem;">
        <div class="modal-header border-0 pb-0 pt-4 px-4">
          <h5 class="modal-title fw-bold text-dark"><i class="bi bi-pencil-square text-primary me-2"></i>Chỉnh sửa tài khoản</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form method="POST" action="users.php" enctype="multipart/form-data">
          <input type="hidden" name="action" value="edit">
          <input type="hidden" name="user_id" id="edit_user_id" value="0">
          <?php if (function_exists('csrf_field')) csrf_field(); ?>
          
          <div class="modal-body p-4">
            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Tên đăng nhập</label>
              <input type="text" id="edit_username" class="form-control rounded-3 bg-light" readonly disabled>
            </div>

            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Họ và tên <span class="text-danger">*</span></label>
              <input type="text" name="fullname" id="edit_fullname" class="form-control rounded-3" required>
            </div>

            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Địa chỉ Email</label>
              <input type="email" name="email" id="edit_email" class="form-control rounded-3">
            </div>

            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Đổi Mật khẩu</label>
              <input type="password" name="password" class="form-control rounded-3" placeholder="Bỏ trống nếu giữ nguyên mật khẩu cũ">
            </div>

            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Vai trò hệ thống</label>
              <select name="role" id="edit_role" class="form-select rounded-3">
                <?php foreach ($assignable_roles as $rval => $rlabel): ?>
                  <option value="<?= e($rval) ?>"><?= e($rlabel) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="mb-3">
              <label class="form-label small fw-bold text-secondary">Trạng thái</label>
              <select name="status" id="edit_status" class="form-select rounded-3">
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
                <option value="blocked">Blocked</option>
              </select>
            </div>

            <?php if ($actor_is_super): ?>
            <div class="mb-3 form-check">
              <input class="form-check-input" type="checkbox" name="is_protected" value="1" id="edit_is_protected">
              <label class="form-check-label small" for="edit_is_protected">Tài khoản được bảo vệ (is_protected)</label>
            </div>
            <?php endif; ?>

            <!-- Preview & Đổi Avatar trong Edit Modal -->
            <div class="mb-3 pt-2 border-top">
              <label class="form-label small fw-bold text-secondary d-block">Ảnh đại diện</label>
              <div id="edit_avatar_preview" class="mb-2"></div>
              <input type="file" name="avatar" class="form-control rounded-3" accept="image/*">
              <div class="form-check mt-2" id="edit_remove_avatar_box" style="display: none;">
                <input class="form-check-input" type="checkbox" name="remove_avatar" value="1" id="remove_avatar_check">
                <label class="form-check-label text-danger small" for="remove_avatar_check">
                  Xóa ảnh đại diện hiện tại
                </label>
              </div>
            </div>
          </div>

          <div class="modal-footer border-0 pt-0 pb-4 px-4">
            <button type="button" class="btn btn-light rounded-3 px-3 fw-semibold" data-bs-dismiss="modal">Hủy bỏ</button>
            <button type="submit" class="btn btn-primary rounded-3 px-4 fw-semibold">Lưu thay đổi</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- ============================================================================ -->
  <!-- MODAL IMPORT NGƯỜI DÙNG -->
  <!-- ============================================================================ -->
  <style>
  /* Modal import: ép nền sáng, không phụ thuộc dark mode của trình duyệt */
  #modalImportUser, #modalImportUser .modal-content, #modalImportUser .modal-body,
  #modalImportUser .modal-footer {color-scheme:light!important}
  #modalImportUser .modal-content{background:#fff!important;color:#172033!important}
  #modalImportUser .modal-header{background:#5940dd!important;color:#fff!important;border:0!important}
  #modalImportUser .modal-title{color:#fff!important}
  #modalImportUser .modal-header .btn-close{filter:invert(1) grayscale(1) brightness(2)!important}
  #modalImportUser .modal-body,#modalImportUser .modal-footer{background:#fff!important;color:#172033!important}
  #modalImportUser .text-secondary,#modalImportUser .form-text{color:#64748b!important}
  #modalImportUser .qt-import-help{background:#f8fafc!important;color:#334155!important}
  #modalImportUser .qt-import-downloads a{background:#fff!important;color:#4f46e5!important;border:1px solid #c7d2fe!important}
  #modalImportUser .qt-import-downloads a:hover{background:#eef2ff!important}
  #modalImportUser .qt-import-file{color:#172033!important;background:#f8faff!important}
  #modalImportUser .qt-import-file::file-selector-button{background:#e0e7ff!important;color:#312e81!important;border:0;border-radius:7px;padding:8px 12px;margin-right:10px}
  #modalImportUser .qt-import-step{border-color:#e2e8f0!important}
  #modalImportUser .btn-primary{background:#5940dd!important;border-color:#5940dd!important}
  #modalImportUser .btn-light{background:#f1f5f9!important;color:#334155!important}
  #modalImportUser .qt-import-downloads a.is-selected{background:#ddd6fe!important;border-color:#6d28d9!important;color:#4c1d95!important;box-shadow:0 0 0 2px #ddd6fe}
  .qt-import-modal .modal-dialog{max-width:700px}
  .qt-import-modal .modal-content{border-radius:18px!important}
  .qt-import-modal .modal-body{max-height:min(72vh,690px);overflow-y:auto}
  .qt-import-step{display:flex;gap:12px;align-items:flex-start;padding:13px 0;border-bottom:1px solid #e9edf5}
  .qt-import-step:last-child{border-bottom:0}
  .qt-import-number{display:grid;place-items:center;flex:0 0 28px;height:28px;border-radius:50%;background:#ede9fe;color:#5b21b6;font-weight:800}
  .qt-import-downloads{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-top:10px}
  .qt-import-downloads a{white-space:normal;text-align:center;line-height:1.35;padding:10px 5px}
  .qt-import-help{background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px}
  .qt-import-file{border:2px dashed #a5b4fc!important;background:#f8faff!important;padding:15px!important;min-height:65px!important}
  @media(max-width:575px){.qt-import-downloads{grid-template-columns:1fr}.qt-import-modal .modal-body{max-height:68vh}.qt-import-modal .modal-footer .btn{flex:1}}
  </style>
  <div class="modal fade" id="modalImportUser" tabindex="-1" aria-labelledby="qtImportTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable qt-modern-modal qt-import-modal">
      <div class="modal-content border-0 shadow-lg">
        <div class="modal-header">
          <h5 class="modal-title" id="qtImportTitle"><i class="bi bi-file-earmark-arrow-up me-2 text-primary"></i>Nhập danh sách tài khoản</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
        </div>
        <form method="POST" action="users.php" enctype="multipart/form-data" id="qtImportForm">
          <input type="hidden" name="action" value="import_users">
          <?php if (function_exists('csrf_field')) csrf_field(); ?>
          <div class="modal-body">
            <p class="text-secondary small mb-2">Tải mẫu trống, nhập danh sách người dùng cần tạo rồi tải file Excel/CSV lên hệ thống. Không sử dụng danh sách 42 tài khoản mẫu cũ.</p>
            <div class="qt-import-step">
              <span class="qt-import-number">1</span>
              <div class="flex-grow-1 min-w-0">
                <div class="fw-bold">Tải mẫu import người dùng</div>
                <div class="text-secondary small">Mẫu chỉ có 7 cột tiêu đề, không chứa tài khoản có sẵn. Không thêm cột STT hoặc ID.</div>
                <div class="qt-import-downloads">
                  <a class="btn btn-outline-primary btn-sm" href="../templates/QuizTech_Mau_Import_Nguoi_Dung.xlsx" download><i class="bi bi-file-earmark-excel me-1"></i>Tải mẫu Excel</a>
                  <a class="btn btn-outline-primary btn-sm" href="../templates/QuizTech_Mau_Import_Nguoi_Dung.csv" download><i class="bi bi-filetype-csv me-1"></i>Tải mẫu CSV</a>
                </div>
                <div class="small text-secondary mt-2">Vai trò: <code>student</code>, <code>teacher</code>, <code>admin_test</code>. Trạng thái: <code>active</code>, <code>inactive</code>, <code>blocked</code>.</div>
              </div>
            </div>
            <div class="qt-import-step">
              <span class="qt-import-number">2</span>
              <div class="flex-grow-1 min-w-0">
                <label for="qtImportFile" class="fw-bold form-label">Chọn file Excel / CSV từ máy tính</label>
                <input id="qtImportFile" type="file" name="import_file" class="form-control qt-import-file" accept=".csv,.xlsx" required>
                <div id="qtImportFileInfo" class="form-text">Chỉ hỗ trợ .xlsx hoặc .csv; dung lượng tối đa 5 MB.</div>
              </div>
            </div>
            <div class="qt-import-step">
              <span class="qt-import-number">3</span>
              <div class="flex-grow-1 min-w-0">
                <div class="fw-bold">Kiểm tra dữ liệu rồi nhấn “Import tài khoản”</div>
                <div class="qt-import-help small mt-2">
                  <div><i class="bi bi-check-circle text-success me-1"></i><strong>7 cột bắt buộc:</strong> Tên đăng nhập, Họ và tên, Mật khẩu, Xác nhận mật khẩu, Email, Vai trò, Trạng thái.</div>
                  <div class="mt-2"><i class="bi bi-shield-lock text-warning me-1"></i>Vai trò <code>admin_test</code> chỉ được nhập bằng tài khoản <strong>Super Admin</strong>.</div>
                  <div class="mt-2"><i class="bi bi-info-circle text-primary me-1"></i>Tài khoản/email đã tồn tại sẽ bỏ qua; hệ thống hiển thị kết quả sau khi nhập.</div>
                </div>
              </div>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-primary" id="qtImportSubmit"><i class="bi bi-upload me-1"></i>Import tài khoản</button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <script>
  document.addEventListener('DOMContentLoaded', function(){
    const file=document.getElementById('qtImportFile');
    const info=document.getElementById('qtImportFileInfo');
    const form=document.getElementById('qtImportForm');
    document.querySelectorAll('#modalImportUser .qt-import-downloads a').forEach(function(a){
      a.addEventListener('click',function(){
        document.querySelectorAll('#modalImportUser .qt-import-downloads a').forEach(function(x){x.classList.remove('is-selected');});
        a.classList.add('is-selected');
      });
    });
    if(file && info){file.addEventListener('change',function(){
      const f=file.files && file.files[0];
      if(!f){info.textContent='Chỉ hỗ trợ .xlsx hoặc .csv; dung lượng tối đa 5 MB.';return;}
      info.textContent='Đã chọn: '+f.name+' ('+(f.size/1024).toFixed(1)+' KB)';
      if(!/\.(xlsx|csv)$/i.test(f.name)||f.size>5*1024*1024){
        file.setCustomValidity('Chọn file .xlsx hoặc .csv không quá 5 MB.');
      }else{file.setCustomValidity('');}
      file.reportValidity();
    });}
    if(form){form.addEventListener('submit',function(){
      if(!form.checkValidity())return;
      const btn=document.getElementById('qtImportSubmit');
      if(btn){btn.disabled=true;btn.innerHTML='<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Đang nhập dữ liệu...';}
    });}
  });
  </script>



  <script>
  // Checkbox + xác nhận xóa hàng loạt. Chỉ xóa các dòng trên trang hiện tại.
  document.addEventListener('DOMContentLoaded', function () {
      const form = document.getElementById('dt-bulk-form');
      if (!form) return;
      const checkAll = document.getElementById('dtCheckAll');
      const items = Array.from(form.querySelectorAll('.dt-check-item'));
      const actionBtn = document.getElementById('btnBulkAction');
      const countLabel = document.getElementById('dt-selected-count');
      const modalCount = document.getElementById('dt-modal-count');
      const confirmBtn = document.getElementById('dtBtnConfirmAction');
      function refresh() {
          const count = items.filter(el => el.checked && !el.disabled).length;
          if (actionBtn) actionBtn.classList.toggle('d-none', count === 0);
          if (countLabel) countLabel.textContent = count;
          if (modalCount) modalCount.textContent = count;
          if (checkAll) {
              const enabled = items.filter(el => !el.disabled);
              checkAll.checked = enabled.length > 0 && enabled.every(el => el.checked);
              checkAll.indeterminate = count > 0 && !checkAll.checked;
          }
      }
      if (checkAll) checkAll.addEventListener('change', function () {
          items.forEach(el => { if (!el.disabled) el.checked = checkAll.checked; });
          refresh();
      });
      items.forEach(el => el.addEventListener('change', refresh));
      if (confirmBtn) confirmBtn.addEventListener('click', function () {
          if (!items.some(el => el.checked && !el.disabled)) return;
          confirmBtn.disabled = true;
          form.submit();
      });
      refresh();
  });
  </script>
  <!-- ============================================================================ -->
  <!-- SCRIPTS XỬ LÝ DỮ LIỆU ĐỘNG MODALS -->
  <!-- ============================================================================ -->
  <script>
  document.addEventListener('DOMContentLoaded', function () {
    
    // 1. Modal Xem Avatar Phóng To
    const modalViewAvatar = document.getElementById('modalViewAvatar');
    if (modalViewAvatar) {
      modalViewAvatar.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        if (!button) return;

        const name = button.getAttribute('data-name') || 'N/A';
        const username = button.getAttribute('data-username') || 'N/A';
        const email = button.getAttribute('data-email') || 'Chưa cập nhật';
        const role = button.getAttribute('data-role') || 'N/A';
        const avatarSrc = button.getAttribute('data-avatar') || '';
        const hasAvatar = button.getAttribute('data-has-avatar') === 'true';
        const initial = button.getAttribute('data-initial') || 'U';

        document.getElementById('avatarModalName').textContent = name;
        document.getElementById('avatarModalUsername').textContent = '@' + username;
        document.getElementById('avatarModalEmail').innerHTML = '<i class="bi bi-envelope me-1"></i>' + email;
        document.getElementById('avatarModalRole').textContent = role;

        const imgContainer = document.getElementById('avatarModalImgContainer');
        const openBtnContainer = document.getElementById('avatarOpenOriginalBtn');

        if (hasAvatar && avatarSrc) {
          imgContainer.innerHTML = `
            <div class="position-relative d-inline-block">
              <img src="${avatarSrc}" class="img-fluid rounded-4 shadow-lg border border-3 border-white" style="max-height: 290px; width: auto; object-fit: contain;">
            </div>
          `;
          openBtnContainer.innerHTML = `
            <a href="${avatarSrc}" target="_blank" class="btn btn-sm btn-outline-primary rounded-3 fw-semibold">
              <i class="bi bi-box-arrow-up-right me-1"></i> Xem ảnh gốc
            </a>
          `;
        } else {
          imgContainer.innerHTML = `
            <div class="d-flex flex-column align-items-center py-2">
              <div class="rounded-circle text-white fw-bold d-flex align-items-center justify-content-center shadow" 
                  style="width: 110px; height: 110px; font-size: 2.8rem; background: linear-gradient(135deg, #a855f7, #6d28d9);">
                ${initial}
              </div>
              <p class="text-muted mt-3 mb-0 small"><i class="bi bi-info-circle me-1"></i>Tài khoản này chưa cập nhật ảnh đại diện.</p>
            </div>
          `;
          openBtnContainer.innerHTML = '';
        }
      });
    }

    // 2. Modal Chỉnh Sửa Người Dùng (Edit User Modal)
    const modalEditUser = document.getElementById('modalEditUser');
    if (modalEditUser) {
      modalEditUser.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        if (!button) return;

        const id = button.getAttribute('data-id') || '0';
        const username = button.getAttribute('data-username') || '';
        const fullname = button.getAttribute('data-fullname') || '';
        const email = button.getAttribute('data-email') || '';
        const role = button.getAttribute('data-role') || 'student';
        const status = button.getAttribute('data-status') || 'active';
        const isProtected = button.getAttribute('data-protected') === '1';
        const avatarSrc = button.getAttribute('data-avatar') || '';
        const hasAvatar = button.getAttribute('data-has-avatar') === 'true';

        document.getElementById('edit_user_id').value = id;
        document.getElementById('edit_username').value = '@' + username;
        document.getElementById('edit_fullname').value = fullname;
        document.getElementById('edit_email').value = email;
        document.getElementById('edit_role').value = role;
        const statusEl = document.getElementById('edit_status');
        if (statusEl) statusEl.value = status;
        const protEl = document.getElementById('edit_is_protected');
        if (protEl) protEl.checked = isProtected;

        const previewBox = document.getElementById('edit_avatar_preview');
        const removeBox = document.getElementById('edit_remove_avatar_box');
        document.getElementById('remove_avatar_check').checked = false;

        if (hasAvatar && avatarSrc) {
          previewBox.innerHTML = `
            <div class="d-flex align-items-center gap-3 bg-light p-2 rounded-3 border">
              <img src="${avatarSrc}" class="rounded-circle border" style="width: 48px; height: 48px; object-fit: cover;">
              <span class="small text-muted">Ảnh hiện tại trên hệ thống</span>
            </div>
          `;
          removeBox.style.display = 'block';
        } else {
          previewBox.innerHTML = '<span class="small text-muted">Chưa có ảnh đại diện</span>';
          removeBox.style.display = 'none';
        }
      });
    }

  });

  </script>

  <?php include '../includes/components/import_modal.php'; ?>
  


<?php include '../includes/footer.php'; ?>  