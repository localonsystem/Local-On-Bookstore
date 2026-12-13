<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once "audit_helper.php";
require_once __DIR__ . "/validation_helper.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION["user_id"];
$username = $_SESSION["username"];
$role = $_SESSION["role"];
$message = "";
$error = "";

audit_log($conn, $user_id, $username, 'MANAGE_PROFILE_VIEW', 'User viewed Manage Profile page');

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$stmt = $conn->prepare("SELECT username, email, profile_picture, surname, middle_name, last_name, birthday, gender, agreement_accepted FROM users WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();

function profile_open_transactions($conn, $uid) {
    require_once __DIR__ . '/rental_helper.php';
    return user_delete_blockers($conn, $uid);
}
$delete_error = '';
require_once __DIR__ . '/rental_helper.php';
function count_admins($conn) { return count_active_admins($conn); }
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['delete_my_account'])) {
    if (!in_array($role, ['user','admin'], true)) {
        $delete_error = "This account type can't be deleted here.";
    } elseif (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
        $delete_error = "Invalid request. Please try again.";
    } else {
        $pw = $conn->prepare("SELECT password FROM users WHERE user_id = ?");
        $pw->bind_param("i", $user_id); $pw->execute();
        $hash = $pw->get_result()->fetch_assoc()['password'] ?? ''; $pw->close();
        $blocking = $role === 'user' ? profile_open_transactions($conn, $user_id) : [];
        if (!password_verify($_POST['delete_password'] ?? '', $hash)) {
            $delete_error = "Incorrect password.";
        } elseif ($role === 'admin' && count_admins($conn) <= 1) {
            $delete_error = "You are the only admin left, so this account can't be deleted.";
        } elseif ($blocking) {
            $delete_error = "You can't delete your account yet: " . implode(', ', $blocking) . ".";
        } else {
            require_once __DIR__ . '/rental_helper.php';
            $deleted = soft_delete_user($conn, $user_id);
            if ($deleted) {
                audit_log($conn, $user_id, $username, 'ACCOUNT_DELETED', ucfirst($role) . " deleted their own account");
                session_unset(); session_destroy();
                echo '<script>window.top.location.href="login.php";</script>';
                exit();
            }
            $delete_error = "Could not delete the account. Please try again.";
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action'])) {
    header('Content-Type: application/json');
    if ($_POST['action'] === 'check_username') {
        $check_username = trim($_POST["username"] ?? '');
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE username = ? AND user_id != ?");
        $stmt->bind_param("si", $check_username, $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        echo json_encode(['exists' => $result->num_rows > 0]);
        $stmt->close();
        exit();
    }
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && !isset($_POST['action'])) {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "Invalid request. Please try again.";
    } else {
        $new_username = v_clean($_POST["username"] ?? '');
        $surname = v_clean($_POST["surname"] ?? '');
        $middle_name = v_clean($_POST["middle_name"] ?? '');
        $last_name = v_clean($_POST["last_name"] ?? '');
        $birthday = !empty($_POST["birthday"]) ? $_POST["birthday"] : null;
        $gender   = !empty($_POST["gender"])   ? $_POST["gender"]   : null;
        $current_password = $_POST["current_password"] ?? '';
        $new_password = $_POST["new_password"] ?? '';
        $confirm_password = $_POST["confirm_password"] ?? '';
        
        $required_fields = [
            'surname' => 'Surname',
            'last_name' => 'Last Name',
            'username' => 'Username'
        ];

        $missing_fields = [];
        foreach ($required_fields as $field => $name) {
            if (empty($_POST[$field])) {
                $missing_fields[] = $name;
            }
        }

        if (!empty($missing_fields)) {
            $error = "Please fill in all required fields: " . implode(', ', $missing_fields);
        } elseif ($e = v_username($new_username)) { $error = $e;
        } elseif ($e = v_person_name($surname, "Surname", true)) { $error = $e;
        } elseif ($e = v_person_name($middle_name, "Middle name")) { $error = $e;
        } elseif ($e = v_person_name($last_name, "Last name", true)) { $error = $e;
        } elseif ($birthday !== null && ($e = v_birthday($birthday))) { $error = $e;
        } elseif ($e = v_gender($gender ?? '')) { $error = $e;
        } elseif (!empty($new_password) && ($e = v_password($new_password))) { $error = $e;
        } elseif (!empty($new_password)) {
            if (empty($current_password)) {
                $error = "Current password is required to change password.";
            } else {
                $check_stmt = $conn->prepare("SELECT password FROM users WHERE user_id = ?");
                $check_stmt->bind_param("i", $user_id);
                $check_stmt->execute();
                $check_result = $check_stmt->get_result();
                $user_data = $check_result->fetch_assoc();
                
                if (!password_verify($current_password, $user_data['password'])) {
                    $error = "Current password is incorrect";
                } elseif ($new_password !== $confirm_password) {
                    $error = "New passwords do not match";
                } elseif (!isStrongPassword($new_password)) {
                    $error = "New password must be at least 8 characters and include uppercase, lowercase, a number, and a special character (!@#$%^&*).";
                }
            }
        }
        
        if (empty($error) && $new_username !== $user['username']) {
            $check_username = $conn->prepare("SELECT user_id FROM users WHERE username = ? AND user_id != ?");
            $check_username->bind_param("si", $new_username, $user_id);
            $check_username->execute();
            if ($check_username->get_result()->num_rows > 0) {
                $error = "Username already exists. Please choose a different one.";
            }
            $check_username->close();
        }
        
        if (empty($error)) {
            $profile_picture = $user['profile_picture'];
            if (isset($_FILES['profile_picture']) && $_FILES['profile_picture']['error'] === UPLOAD_ERR_OK) {
                $upload_dir = "uploads/profiles/";
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }
                
                $file_extension = pathinfo($_FILES['profile_picture']['name'], PATHINFO_EXTENSION);
                $filename = "profile_" . $user_id . "_" . time() . "." . $file_extension;
                $target_file = $upload_dir . $filename;
                
                $allowed_types = ['jpg', 'jpeg', 'png', 'gif'];
                if (in_array(strtolower($file_extension), $allowed_types)) {
                    if (move_uploaded_file($_FILES['profile_picture']['tmp_name'], $target_file)) {
                        if (!empty($user['profile_picture']) && 
                            !str_contains($user['profile_picture'], 'default-avatar.jpg') &&
                            file_exists($user['profile_picture'])) {
                            unlink($user['profile_picture']);
                        }
                        $profile_picture = $target_file;
                    }
                }
            }
            
            if (!empty($new_password)) {
                $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                $update_stmt = $conn->prepare("UPDATE users SET username = ?, password = ?, profile_picture = ?, surname = ?, middle_name = ?, last_name = ?, birthday = ?, gender = ? WHERE user_id = ?");
                $update_stmt->bind_param("ssssssssi", $new_username, $hashed_password, $profile_picture, $surname, $middle_name, $last_name, $birthday, $gender, $user_id);
            } else {
                $update_stmt = $conn->prepare("UPDATE users SET username = ?, profile_picture = ?, surname = ?, middle_name = ?, last_name = ?, birthday = ?, gender = ? WHERE user_id = ?");
                $update_stmt->bind_param("sssssssi", $new_username, $profile_picture, $surname, $middle_name, $last_name, $birthday, $gender, $user_id);
            }
            
            if ($update_stmt->execute()) {
                $_SESSION['username'] = $new_username;
                $_SESSION['profile_picture'] = $profile_picture;
                $message = "Profile updated successfully!";
                audit_log($conn, $user_id, $new_username, 'PROFILE_UPDATED', "User updated their profile (username: $new_username)");
                
                $user['username'] = $new_username;
                $user['profile_picture'] = $profile_picture;
                $user['surname'] = $surname;
                $user['middle_name'] = $middle_name;
                $user['last_name'] = $last_name;
                $user['birthday'] = $birthday;
                $user['gender'] = $gender;
                
                $details = "Updated profile information";
                $log_stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'UPDATE', 'Users', ?, ?)");
                $log_stmt->bind_param("iis", $user_id, $user_id, $details);
                $log_stmt->execute();
                $log_stmt->close();
            } else {
                $error = "Error updating profile: " . $conn->error;
            }
            $update_stmt->close();
        }
    }
}

function isStrongPassword($password) {
    return strlen($password) >= 8 &&
           preg_match('/[A-Z]/', $password) &&
           preg_match('/[a-z]/', $password) &&
           preg_match('/[0-9]/', $password) &&
           preg_match('/[!@#$%^&*]/', $password);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Profile</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'IBM Plex Sans', sans-serif;
            margin: 0;
            background: #f1e8d6;
            color: #241d15;
            padding: 20px;
        }
        .profile-container {
            max-width: 1920px;
            margin: 0 auto;
            background: #f7f1e3;
            padding: 30px;
            border-radius: 0;
            box-shadow: 0 5px 25px rgba(0,0,0,0.1);
        }
        .header {
            text-align: center;
            margin-bottom: 30px;
            border-bottom: 3px solid #f1e8d6;
            padding-bottom: 20px;
        }
        .header h2 {
            color: #1c1712;
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }
        .role-badge {
            background: #b0392b;
            color: white;
            padding: 6px 15px;
            border-radius: 0;
            font-size: var(--fs-base,0.875rem);
            font-weight: bold;
        }
        .form-section {
            margin-bottom: 30px;
            padding: 25px;
            border-radius: 0;
            background: #f1e8d6;
            border: 1px solid #e8dcc0;
        }
        .form-section h3 {
            color: #1c1712;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
            border-bottom: 2px solid #b0392b;
            padding-bottom: 10px;
        }
        .profile-top { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,2fr); gap: 25px; align-items: start; margin-bottom: 30px; }
        .profile-top .form-section, .profile-top .account-info { margin-bottom: 25px; }
        .profile-top .pt-right .form-section:last-child { margin-bottom: 0; }
        .profile-top .info-grid { grid-template-columns: 1fr !important; }
        @media (max-width: 1000px) { .profile-top { grid-template-columns: 1fr; } }
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
        }
        .form-group {
            display: flex;
            flex-direction: column;
            margin-bottom: 20px;
        }
        .form-group label {
            margin-bottom: 8px;
            font-weight: bold;
            color: #4a4034;
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .required::after {
            content: '*';
            color: #b0392b;
            margin-left: 4px;
        }
        .form-group input, .form-group select {
            padding: 12px;
            border: 2px solid #d8c9a8;
            border-radius: 0;
            font-size: var(--fs-base,0.875rem);
            transition: all 0.3s;
        }
        .form-group input:focus, .form-group select:focus {
            outline: none;
            border-color: #b0392b;
            box-shadow: 0 0 8px rgba(176,57,43, 0.3);
        }
        .form-group input.valid, .form-group select.valid {
            border-color: #4d7a4a;
            background-color: #eef2e2;
        }
        .form-group input.invalid, .form-group select.invalid {
            border-color: #b0392b;
            background-color: #f6e6e1;
        }
        .form-hint {
            font-size: var(--fs-xs,0.75rem);
            margin-top: 5px;
            height: 15px;
            transition: all 0.3s;
        }
        .hint-valid {
            color: #4d7a4a;
        }
        .hint-invalid {
            color: #b0392b;
        }
        .hint-info {
            color: #9c3b2e;
        }
        .checking {
            color: #b6883f;
        }
        .password-strength {
            margin-top: 5px;
            font-size: var(--fs-xs,0.75rem);
            height: 15px;
        }
        .strength-weak { color: #b0392b; }
        .strength-medium { color: #b6883f; }
        .strength-strong { color: #4d7a4a; }
        .btn {
            padding: 12px 25px;
            border: none;
            border-radius: 0;
            cursor: pointer;
            font-size: var(--fs-base,0.875rem);
            transition: all 0.3s;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-weight: bold;
        }
        .btn-primary {
            background: #b0392b;
            color: white;
        }
        .btn-primary:hover {
            background: #8f2d21;
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(176,57,43, 0.4);
        }
        .btn-secondary {
            background: #8a7d68;
            color: white;
        }
        .btn-secondary:hover {
            background: #6b5f4d;
        }
        .message {
            padding: 15px;
            margin-bottom: 25px;
            border-radius: 0;
            border-left: 4px solid;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .success {
            background: #e0e8d2;
            color: #3d5f39;
            border-left-color: #4d7a4a;
        }
        .error {
            background: #efd5cf;
            color: #7a2c22;
            border-left-color: #b0392b;
        }
        .profile-picture-section {
            text-align: center;
            margin-bottom: 25px;
            padding: 20px;
            background: #f7f1e3;
            border-radius: 0;
            border: 2px dashed #d8c9a8;
        }
        .profile-picture {
            width: 150px;
            height: 150px;
            border-radius: 50%;
            object-fit: cover;
            margin-bottom: 15px;
            border: 4px solid #b0392b;
            box-shadow: 0 5px 15px rgba(0,0,0,0.2);
        }
        .file-input-wrapper {
            position: relative;
            display: inline-block;
            margin-top: 10px;
        }
        .file-input-wrapper input[type="file"] {
            position: absolute;
            left: 0;
            top: 0;
            opacity: 0;
            width: 100%;
            height: 100%;
            cursor: pointer;
        }
        .file-input-label {
            background: #9c3b2e;
            color: white;
            padding: 10px 20px;
            border-radius: 0;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: background 0.3s;
        }
        .file-input-label:hover {
            background: #7a2c22;
        }
        .password-requirements {
            background: #f1e8d6;
            padding: 15px;
            border-radius: 0;
            margin-top: 10px;
            font-size: var(--fs-sm,0.8125rem);
            border: 1px solid #e8dcc0;
        }
        .password-requirements ul {
            margin: 10px 0;
            padding-left: 20px;
        }
        .requirement-met {
            color: #4d7a4a;
        }
        .requirement-not-met {
            color: #6b5f4d;
        }
        .age-display {
            background: #e8dcc0;
            padding: 8px 12px;
            border-radius: 0;
            margin-top: 5px;
            font-size: var(--fs-base,0.875rem);
            color: #9c3b2e;
            font-weight: bold;
            display: inline-block;
        }
        .account-info {
            background: #efe0b8;
            border: 1px solid #ecdcab;
            border-radius: 0;
            padding: 15px;
            margin-bottom: 20px;
        }
        .account-info h4 {
            margin: 0 0 10px 0;
            color: #7a5a1c;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-top: 10px;
        }
        .info-item {
            display: flex;
            flex-direction: column;
        }
        .info-label {
            font-size: var(--fs-xs,0.75rem);
            color: #6b5f4d;
            font-weight: bold;
        }
        .info-value {
            font-size: var(--fs-base,0.875rem);
            color: #241d15;
            font-weight: bold;
        }
        .form-actions {
            display: flex;
            gap: 15px;
            margin-top: 30px;
            justify-content: center;
            flex-wrap: wrap;
        }
        .current-picture-info {
            font-size: var(--fs-xs,0.75rem);
            color: #6b5f4d;
            margin-top: 5px;
        }
        @media (max-width: 768px) {
            .form-grid {
                grid-template-columns: 1fr;
            }
            .form-actions {
                flex-direction: column;
            }
            .profile-container {
                padding: 20px;
                margin: 10px;
            }
            .info-grid {
                grid-template-columns: 1fr;
            }
        }

        #toast-notification {
            display: none;
            position: fixed;
            bottom: 28px;
            left: 50%;
            transform: translateX(-50%);
            background: #3d5f39;
            color: #e0e8d2;
            border: 1px solid #4d7a4a;
            border-radius: 0;
            padding: 14px 28px;
            font-size: var(--fs-md,1rem);
            font-weight: 600;
            box-shadow: 0 6px 24px rgba(0,0,0,0.22);
            z-index: 9999;
            white-space: nowrap;
            gap: 10px;
            align-items: center;
        }
        #toast-notification.show {
            display: flex;
        }
    </style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script src="localon.js" defer></script>
</head>
<body>
    <div id="toast-notification">
        <i class="fa fa-check-circle"></i>
        <span id="toast-message">Profile updated successfully!</span>
    </div>
    <div class="profile-container">
        <div class="page-head">
            <h2 class="page-title"><i class="fa fa-user-cog"></i> Manage Your Profile</h2>
            <div class="page-actions">
                <span class="role-badge"><?php echo htmlspecialchars(ucfirst($role)); ?></span>
                <button type="button" class="page-back" onclick="window.parent.showContent('dashboard')"><i class="fas fa-arrow-left"></i> Back</button>
                <?php if ($role === 'admin'): ?>
                <button type="button" class="page-back" id="adminExtrasBtn" aria-pressed="false" onclick="toggleAdminTabs()"><i class="fas fa-eye"></i> <span>Show admin tabs</span></button>
                <?php endif; ?>
            </div>
        </div>


        <?php if ($error) { ?>
            <div class="message error">
                <i class="fa fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?>
            </div>
        <?php } ?>

        <form method="POST" id="profileForm" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
            
            <div class="profile-top">
                <div class="pt-left">
        <div class="account-info">
            <h4><i class="fa fa-info-circle"></i> Account Information</h4>
            <div class="info-grid">
                <div class="info-item">
                    <span class="info-label">User ID</span>
                    <span class="info-value">#<?php echo $user_id; ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">Role</span>
                    <span class="info-value"><?php echo htmlspecialchars(ucfirst($role)); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">Agreement Status</span>
                    <span class="info-value"><?php echo (!empty($user['agreement_accepted']) ? 'Accepted' : 'Not Accepted'); ?></span>
                </div>
            </div>
        </div>

            <div class="form-section">
                <h3><i class="fa fa-camera"></i> Profile Picture</h3>
                <div class="profile-picture-section">
                    <img src="<?php echo htmlspecialchars(avatar_path($user['profile_picture'] ?? '')); ?>" alt="Profile Picture" class="profile-picture" id="profilePreview">
                    <div class="current-picture-info">
                        Current profile picture
                    </div>
                    <div class="file-input-wrapper">
                        <div class="file-input-label">
                            <i class="fa fa-upload"></i> Choose New Picture
                        </div>
                        <input type="file" id="profile_picture" name="profile_picture" accept="image/*" onchange="previewImage(this)">
                    </div>
                    <div id="picture-hint" class="form-hint" style="text-align: center; margin-top: 10px;"></div>
                </div>
            </div>

            <?php if (in_array($role, ['user','admin'], true)):
                $blocking_now = $role === 'user' ? profile_open_transactions($conn, $user_id) : [];
                $last_admin = ($role === 'admin' && count_admins($conn) <= 1);
            ?>
            <div class="form-section" style="border-left:4px solid #9c3b2e">
                <h3><i class="fa fa-triangle-exclamation"></i> Delete Account</h3>
                <?php if ($delete_error): ?><div class="message error"><i class="fa fa-exclamation-circle"></i> <?php echo htmlspecialchars($delete_error); ?></div><?php endif; ?>
                <?php if ($last_admin): ?>
                    <p style="font-size:var(--fs-base);color:#4a4034;line-height:1.55">You are the <strong>only admin</strong> left, so this account can't be deleted. Register another admin first, then you can remove this one.</p>
                    <button type="button" class="btn btn-danger" disabled style="opacity:.5;cursor:not-allowed"><i class="fa fa-trash"></i> Delete my account</button>
                <?php elseif ($blocking_now): ?>
                    <p style="font-size:var(--fs-base);color:#4a4034;line-height:1.55">You can only delete your account when nothing is in progress. Right now you have: <strong><?php echo htmlspecialchars(implode(', ', $blocking_now)); ?></strong>. Finish or close these first.</p>
                    <button type="button" class="btn btn-danger" disabled style="opacity:.5;cursor:not-allowed"><i class="fa fa-trash"></i> Delete my account</button>
                <?php else: ?>
                    <p style="font-size:var(--fs-base);color:#4a4034;line-height:1.55">This permanently removes your account<?php echo $role === 'user' ? ' and history' : ''; ?>. It can't be undone.</p>
                    <div class="form-group">
                        <label for="delete_password">Confirm with your password</label>
                        <input type="password" id="delete_password" name="delete_password" form="deleteForm" autocomplete="current-password">
                    </div>
                    <button type="submit" form="deleteForm" name="delete_my_account" value="1" class="btn btn-danger" onclick="return !!document.getElementById('delete_password').value || (document.getElementById('delete_password').focus(), false)"><i class="fa fa-trash"></i> Delete my account</button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
                </div>
                <div class="pt-right">
            <div class="form-section">
                <h3><i class="fa fa-user"></i> Personal Information</h3>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="username" class="required">Username</label>
                        <input type="text" id="username" name="username" 
                               value="<?php echo htmlspecialchars($user['username'] ?? ''); ?>" 
                               placeholder="Enter your username" required
                               oninput="validateUsername()">
                        <div id="username-hint" class="form-hint"></div>
                    </div>
                    <div class="form-group">
                        <label for="surname" class="required">First Name</label>
                        <input type="text" id="surname" name="surname" 
                               value="<?php echo htmlspecialchars($user['surname'] ?? ''); ?>" 
                               placeholder="Enter your first name" required
                               oninput="validateName(this, 'surname')">
                        <div id="surname-hint" class="form-hint"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="middle_name">Middle Name</label>
                        <input type="text" id="middle_name" name="middle_name" 
                               value="<?php echo htmlspecialchars($user['middle_name'] ?? ''); ?>" 
                               placeholder="Enter your middle name"
                               oninput="validateName(this, 'middle')">
                        <div id="middle_name-hint" class="form-hint"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="last_name" class="required">Last Name</label>
                        <input type="text" id="last_name" name="last_name" 
                               value="<?php echo htmlspecialchars($user['last_name'] ?? ''); ?>" 
                               placeholder="Enter your last name" required
                               oninput="validateName(this, 'lastname')">
                        <div id="last_name-hint" class="form-hint"></div>
                    </div>

                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="email" id="email" name="email" 
                               value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" 
                               placeholder="Your email address" disabled>
                        <div class="form-hint hint-info">Email cannot be changed</div>
                    </div>

                    <div class="form-group">
                        <label for="birthday">Date of Birth</label>
                        <input type="date" id="birthday" name="birthday" min="<?php echo earliest_birthday(); ?>" max="<?php echo latest_birthday(); ?>" 
                               value="<?php echo htmlspecialchars($user['birthday'] ?? ''); ?>" 
                               max="<?php echo date('Y-m-d'); ?>"
                               onchange="calculateAge()">
                        <div id="age-display" class="age-display" style="display: none;"></div>
                        <div id="birthday-hint" class="form-hint"></div>
                    </div>

                    <div class="form-group">
                        <label for="gender">Gender</label>
                        <select id="gender" name="gender" onchange="validateGender()">
                            <option value="">Select Gender</option>
                            <option value="Male" <?php echo (isset($user['gender']) && $user['gender'] == 'Male') ? 'selected' : ''; ?>>Male</option>
                            <option value="Female" <?php echo (isset($user['gender']) && $user['gender'] == 'Female') ? 'selected' : ''; ?>>Female</option>
                            <option value="Other" <?php echo (isset($user['gender']) && $user['gender'] == 'Other') ? 'selected' : ''; ?>>Prefer not to say</option>
                        </select>
                        <div id="gender-hint" class="form-hint"></div>
                    </div>
                </div>
            </div>

            <div class="form-section">
                <h3><i class="fa fa-lock"></i> Change Password (Optional)</h3>
                <p style="margin-bottom: 20px; color: #6b5f4d; font-style: italic;">
                    <i class="fa fa-info-circle"></i> Leave these fields blank if you don't want to change your password
                </p>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label for="current_password">Current Password</label>
                        <input type="password" id="current_password" name="current_password" 
                               placeholder="Enter current password"
                               oninput="validateCurrentPassword()">
                        <div id="current-password-hint" class="form-hint"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="new_password">New Password</label>
                        <input type="password" id="new_password" name="new_password" 
                               placeholder="Enter new password"
                               oninput="validatePassword()">
                        <div id="password-strength" class="form-hint"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="confirm_password">Confirm New Password</label>
                        <input type="password" id="confirm_password" name="confirm_password" 
                               placeholder="Confirm new password"
                               oninput="validatePasswordMatch()">
                        <div id="password-match" class="form-hint"></div>
                    </div>
                </div>

                <div class="password-requirements">
                    <strong><i class="fa fa-info-circle"></i> Password Requirements:</strong>
                    <ul>
                        <li id="req-length" class="requirement-not-met">At least 8 characters long</li>
                        <li id="req-uppercase" class="requirement-not-met">Contains uppercase letter</li>
                        <li id="req-lowercase" class="requirement-not-met">Contains lowercase letter</li>
                        <li id="req-number" class="requirement-not-met">Contains number</li>
                        <li id="req-special" class="requirement-not-met">Contains special character (!@#$%^&*)</li>
                    </ul>
                </div>
            </div>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary" id="submit-btn">
                    <i class="fa fa-save"></i> Update Profile
                </button>
                <button type="reset" class="btn btn-secondary" onclick="resetForm()">
                    <i class="fa fa-undo"></i> Reset Form
                </button>
            </div>
        </form>

        <!-- outside #profileForm: forms can't nest -->
        <form method="POST" id="deleteForm" onsubmit="return confirm('Delete your account permanently? This cannot be undone.')">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
        </form>
    </div>

    <script>
        function debounce(func, delay) {
            let timer;
            return function(...args) {
                clearTimeout(timer);
                timer = setTimeout(() => func.apply(this, args), delay);
            };
        }

        function previewImage(input) {
            const hint = document.getElementById('picture-hint');
            if (input.files && input.files[0]) {
                const file = input.files[0];
                const validTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif'];
                
                if (!validTypes.includes(file.type)) {
                    hint.textContent = 'Please select a valid image file (JPEG, PNG, GIF)';
                    hint.className = 'form-hint hint-invalid';
                    input.value = '';
                    return;
                }
                
                if (file.size > 5 * 1024 * 1024) {
                    hint.textContent = 'Image size must be less than 5MB';
                    hint.className = 'form-hint hint-invalid';
                    input.value = '';
                    return;
                }
                
                const reader = new FileReader();
                reader.onload = function(e) {
                    document.getElementById('profilePreview').src = e.target.result;
                    hint.textContent = '✓ New image selected';
                    hint.className = 'form-hint hint-valid';
                }
                reader.readAsDataURL(file);
            }
        }

        function validateName(input, type) {
            const hint = document.getElementById(input.id + '-hint');
            const value = input.value.trim();
            
            if (value.length === 0) {
                if (type === 'middle') {
                    hint.textContent = 'Optional field - leave blank if not applicable';
                    hint.className = 'form-hint hint-info';
                    input.className = '';
                } else {
                    hint.textContent = 'This field is required';
                    hint.className = 'form-hint hint-invalid';
                    input.className = 'invalid';
                }
                return;
            }
            
            if (!/^[A-Za-z\s]+$/.test(value)) {
                hint.textContent = 'Only letters and spaces allowed';
                hint.className = 'form-hint hint-invalid';
                input.className = 'invalid';
            } else if (value.length < 2) {
                hint.textContent = 'Must be at least 2 characters';
                hint.className = 'form-hint hint-invalid';
                input.className = 'invalid';
            } else {
                hint.textContent = '✓ Valid name';
                hint.className = 'form-hint hint-valid';
                input.className = 'valid';
            }
        }
        
        function validateGender() {
            const gender = document.getElementById('gender').value;
            const hint = document.getElementById('gender-hint');
            
            if (!gender) {
                hint.textContent = 'Optional field - select if you wish to specify';
                hint.className = 'form-hint hint-info';
                document.getElementById('gender').className = '';
            } else {
                hint.textContent = '✓ Gender selected';
                hint.className = 'form-hint hint-valid';
                document.getElementById('gender').className = 'valid';
            }
        }
        
        function calculateAge() {
            const birthday = document.getElementById('birthday').value;
            const ageDisplay = document.getElementById('age-display');
            const hint = document.getElementById('birthday-hint');
            
            if (!birthday) {
                ageDisplay.style.display = 'none';
                hint.textContent = 'Optional field - leave blank if not applicable';
                hint.className = 'form-hint hint-info';
                document.getElementById('birthday').className = '';
                return;
            }
            
            const birthDate = new Date(birthday);
            const today = new Date();
            let age = today.getFullYear() - birthDate.getFullYear();
            const monthDiff = today.getMonth() - birthDate.getMonth();
            
            if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < birthDate.getDate())) {
                age--;
            }
            
            if (age < 0) {
                hint.textContent = 'Please enter a valid date of birth';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('birthday').className = 'invalid';
                ageDisplay.style.display = 'none';
            } else if (age > 120) {
                hint.textContent = 'Please enter a valid date of birth';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('birthday').className = 'invalid';
                ageDisplay.style.display = 'none';
            } else {
                hint.textContent = '✓ Valid date of birth';
                hint.className = 'form-hint hint-valid';
                document.getElementById('birthday').className = 'valid';
                ageDisplay.textContent = `Age: ${age} years old`;
                ageDisplay.style.display = 'inline-block';
            }
        }
        
        const debouncedValidateUsername = debounce(function() {
            const username = document.getElementById('username').value.trim();
            const hint = document.getElementById('username-hint');
            const currentUsername = '<?php echo $user["username"]; ?>';
            
            if (username.length === 0) {
                hint.textContent = 'Username is required';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('username').className = 'invalid';
                return;
            } else if (username.length < 3) {
                hint.textContent = 'Must be at least 3 characters';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('username').className = 'invalid';
                return;
            } else if (!/^[a-zA-Z0-9_]+$/.test(username)) {
                hint.textContent = 'Only letters, numbers, and underscores allowed';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('username').className = 'invalid';
                return;
            } else if (username === currentUsername) {
                hint.textContent = '✓ Current username';
                hint.className = 'form-hint hint-valid';
                document.getElementById('username').className = 'valid';
                return;
            }
            
            hint.textContent = 'Checking availability...';
            hint.className = 'form-hint checking';
            
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=check_username&username=${encodeURIComponent(username)}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.exists) {
                    hint.textContent = 'Username already exists';
                    hint.className = 'form-hint hint-invalid';
                    document.getElementById('username').className = 'invalid';
                } else {
                    hint.textContent = '✓ Username available';
                    hint.className = 'form-hint hint-valid';
                    document.getElementById('username').className = 'valid';
                }
            })
            .catch(e => {
                hint.textContent = 'Error checking availability';
                hint.className = 'form-hint hint-invalid';
            });
        }, 500);
        
        function validateUsername() {
            debouncedValidateUsername();
        }
        
        function validateCurrentPassword() {
            const password = document.getElementById('current_password').value;
            const hint = document.getElementById('current-password-hint');
            
            if (password.length === 0) {
                hint.textContent = 'Required if changing password';
                hint.className = 'form-hint hint-info';
                document.getElementById('current_password').className = '';
            } else {
                hint.textContent = '✓ Password entered';
                hint.className = 'form-hint hint-valid';
                document.getElementById('current_password').className = 'valid';
            }
        }
        
        function validatePassword() {
            const password = document.getElementById('new_password').value;
            const strengthText = document.getElementById('password-strength');
            const reqLength = document.getElementById('req-length');
            const reqUppercase = document.getElementById('req-uppercase');
            const reqLowercase = document.getElementById('req-lowercase');
            const reqNumber = document.getElementById('req-number');
            const reqSpecial = document.getElementById('req-special');
            
            let strength = 0;
            
            const hasLength = password.length >= 8;
            const hasUppercase = /[A-Z]/.test(password);
            const hasLowercase = /[a-z]/.test(password);
            const hasNumber = /[0-9]/.test(password);
            const hasSpecial = /[!@#$%^&*]/.test(password);
            
            reqLength.className = hasLength ? 'requirement-met' : 'requirement-not-met';
            reqUppercase.className = hasUppercase ? 'requirement-met' : 'requirement-not-met';
            reqLowercase.className = hasLowercase ? 'requirement-met' : 'requirement-not-met';
            reqNumber.className = hasNumber ? 'requirement-met' : 'requirement-not-met';
            reqSpecial.className = hasSpecial ? 'requirement-met' : 'requirement-not-met';
            
            if (hasLength) strength++;
            if (hasUppercase) strength++;
            if (hasLowercase) strength++;
            if (hasNumber) strength++;
            if (hasSpecial) strength++;
            
            if (password.length === 0) {
                strengthText.textContent = 'Leave blank to keep current password';
                strengthText.className = 'form-hint hint-info';
                document.getElementById('new_password').className = '';
            } else if (strength < 5) {
                strengthText.textContent = 'Weak password - please meet all requirements';
                strengthText.className = 'form-hint strength-weak';
                document.getElementById('new_password').className = 'invalid';
            } else {
                strengthText.textContent = 'Strong password ✓';
                strengthText.className = 'form-hint strength-strong';
                document.getElementById('new_password').className = 'valid';
            }
            
            validatePasswordMatch();
        }
        
        function validatePasswordMatch() {
            const password = document.getElementById('new_password').value;
            const confirmPassword = document.getElementById('confirm_password').value;
            const matchText = document.getElementById('password-match');
            
            if (password.length === 0 && confirmPassword.length === 0) {
                matchText.textContent = 'Leave blank to keep current password';
                matchText.className = 'form-hint hint-info';
                document.getElementById('confirm_password').className = '';
            } else if (confirmPassword.length === 0) {
                matchText.textContent = 'Please confirm your new password';
                matchText.className = 'form-hint hint-invalid';
                document.getElementById('confirm_password').className = 'invalid';
            } else if (password === confirmPassword) {
                matchText.textContent = '✓ Passwords match';
                matchText.className = 'form-hint hint-valid';
                document.getElementById('confirm_password').className = 'valid';
            } else {
                matchText.textContent = '✗ Passwords do not match';
                matchText.className = 'form-hint hint-invalid';
                document.getElementById('confirm_password').className = 'invalid';
            }
        }
        
        function resetForm() {
            document.getElementById('profileForm').reset();
            document.getElementById('age-display').style.display = 'none';
            
            const hints = document.querySelectorAll('.form-hint');
            const inputs = document.querySelectorAll('input, select');
            const requirements = document.querySelectorAll('.password-requirements li');
            
            hints.forEach(hint => {
                hint.textContent = '';
                hint.className = 'form-hint';
            });
            
            inputs.forEach(input => {
                input.className = '';
            });
            
            requirements.forEach(req => {
                req.className = 'requirement-not-met';
            });
            
            const currentPicture = '<?php echo htmlspecialchars($user['profile_picture'] ?? 'assets/default-avatar.jpg'); ?>';
            document.getElementById('profilePreview').src = currentPicture;
            document.getElementById('picture-hint').textContent = '';
        }
        
        setTimeout(function() {
            const messages = document.querySelectorAll('.message.error');
            messages.forEach(function(message) {
                message.style.display = 'none';
            });
        }, 7000);

        <?php if ($message): ?>
        (function() {
            const toast = document.getElementById('toast-notification');
            document.getElementById('toast-message').textContent = <?php echo json_encode($message); ?>;
            toast.classList.add('show');
            setTimeout(function() {
                toast.classList.remove('show');
            }, 6000);
            try {
                if (window.parent && window.parent !== window) {
                    window.parent.postMessage({
                        type: 'profileUpdated',
                        username: <?php echo json_encode($_SESSION['username']); ?>,
                        profilePicture: <?php echo json_encode($_SESSION['profile_picture'] ?? ''); ?>
                    }, '*');
                }
            } catch(e) {}
        })();
        <?php endif; ?>

        document.getElementById('profileForm').addEventListener('submit', function(e) {
            const requiredFields = document.querySelectorAll('input[required]');
            let allValid = true;
            
            requiredFields.forEach(field => {
                if (!field.value.trim()) {
                    allValid = false;
                    field.className = 'invalid';
                    const hint = document.getElementById(field.id + '-hint');
                    if (hint) {
                        hint.textContent = 'This field is required';
                        hint.className = 'form-hint hint-invalid';
                    }
                }
            });
            
            const currentPassword = document.getElementById('current_password').value;
            const newPassword = document.getElementById('new_password').value;
            const confirmPassword = document.getElementById('confirm_password').value;
            
            if ((newPassword || confirmPassword) && !currentPassword) {
                allValid = false;
                const hint = document.getElementById('current-password-hint');
                hint.textContent = 'Current password is required to change password';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('current_password').className = 'invalid';
            }
            
            if (newPassword && !confirmPassword) {
                allValid = false;
                const hint = document.getElementById('password-match');
                hint.textContent = 'Please confirm your new password';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('confirm_password').className = 'invalid';
            }
            
            if (!allValid) {
                e.preventDefault();
                alert('Please fix the errors in the form before submitting.');
            }
        });
    
    function toggleAdminTabs(){
        var btn = document.getElementById('adminExtrasBtn');
        if (!btn || !window.parent || !window.parent.toggleAdminExtras) return;
        var on = window.parent.toggleAdminExtras();
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.querySelector('span').textContent = on ? 'Hide admin tabs' : 'Show admin tabs';
        btn.querySelector('i').className = on ? 'fas fa-eye-slash' : 'fas fa-eye';
    }
    (function(){ try { if (window.parent && window.parent.adminExtrasVisible) { var b=document.getElementById('adminExtrasBtn'); if(b){ b.setAttribute('aria-pressed','true'); b.querySelector('span').textContent='Hide admin tabs'; b.querySelector('i').className='fas fa-eye-slash'; } } } catch(e){} })();
</script>
</body>
</html>