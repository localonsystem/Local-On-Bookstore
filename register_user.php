<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once "audit_helper.php";
require_once __DIR__ . "/validation_helper.php";

class UserRegistrationException extends Exception {}
class InvalidAgeException extends UserRegistrationException {}
class WeakPasswordException extends UserRegistrationException {}
class InvalidEmailException extends UserRegistrationException {}
class DuplicateUserException extends UserRegistrationException {}
class CSRFException extends Exception {}
class DatabaseException extends Exception {}

function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
    return $data;
}

function isStrongPassword($password) {
    return strlen($password) >= 8 &&
           preg_match('/[A-Z]/', $password) &&
           preg_match('/[a-z]/', $password) &&
           preg_match('/[0-9]/', $password) &&
           preg_match('/[!@#$%^&*]/', $password);
}

function isValidAge($birthday) {
    if (empty($birthday)) return true;
    $birthDate = new DateTime($birthday);
    $today = new DateTime();
    $age = $today->diff($birthDate)->y;
    return $age >= 13 && $age <= 120;
}

if (!isset($_SESSION['csrf_token'])) {
    try {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    } catch (Exception $e) {
        error_log("CSRF token generation failed: " . $e->getMessage());
        $_SESSION['csrf_token'] = md5(uniqid(rand(), true));
    }
}

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== "admin") {
    header("Location: login.php");
    exit();
}

$username = $_SESSION["username"];
$role = $_SESSION["role"];

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action'])) {
    header('Content-Type: application/json');
    
    try {
        if ($_POST['action'] === 'check_username') {
            $check_username = sanitizeInput(trim($_POST["username"] ?? ''));
            
            if (empty($check_username)) {
                throw new UserRegistrationException("Username cannot be empty");
            }
            
            $stmt = $conn->prepare("SELECT user_id FROM users WHERE username = ?");
            if (!$stmt) {
                throw new DatabaseException("Failed to prepare statement: " . $conn->error);
            }
            
            $stmt->bind_param("s", $check_username);
            
            if (!$stmt->execute()) {
                throw new DatabaseException("Failed to execute query: " . $stmt->error);
            }
            
            $result = $stmt->get_result();
            echo json_encode(['exists' => $result->num_rows > 0]);
            $stmt->close();
            
        } elseif ($_POST['action'] === 'check_email') {
            $check_email = sanitizeInput(trim($_POST["email"] ?? ''));
            
            if (empty($check_email)) {
                throw new UserRegistrationException("Email cannot be empty");
            }
            
            if (!filter_var($check_email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidEmailException("Invalid email format");
            }
            
            $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
            if (!$stmt) {
                throw new DatabaseException("Failed to prepare statement: " . $conn->error);
            }
            
            $stmt->bind_param("s", $check_email);
            
            if (!$stmt->execute()) {
                throw new DatabaseException("Failed to execute query: " . $stmt->error);
            }
            
            $result = $stmt->get_result();
            echo json_encode(['exists' => $result->num_rows > 0]);
            $stmt->close();
        }
    } catch (Exception $e) {
        error_log("AJAX request error: " . $e->getMessage());
        http_response_code(400);
        echo json_encode(['error' => 'Request failed: ' . $e->getMessage()]);
    }
    exit();
}

$success_message = $error_message = "";
if ($_SERVER["REQUEST_METHOD"] === "POST" && !isset($_POST['action'])) {
    try {
        if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
            throw new CSRFException("Invalid request. Please try again.");
        }

        $post_data = sanitizeInput($_POST);
        
        // Raw, cleaned values (output is escaped when displayed; passwords are never escaped)
        $surname = v_clean($_POST["surname"] ?? '');
        $middle_name = v_clean($_POST["middle_name"] ?? '');
        $last_name = v_clean($_POST["last_name"] ?? '');
        $email = v_clean($_POST["email"] ?? '');
        $birthday = !empty($_POST["birthday"]) ? $_POST["birthday"] : null;
        $gender   = !empty($_POST["gender"])   ? $_POST["gender"]   : null;
        $new_username = v_clean($_POST["username"] ?? '');
        $password = $_POST["password"] ?? '';
        $confirm_password = $_POST["confirm_password"] ?? '';
        $agreement = 1;
        $allowed_roles = ['user', 'admin'];
        $user_role = in_array($post_data['user_role'] ?? 'user', $allowed_roles) ? $post_data['user_role'] : 'user';

        $required_fields = [
            'surname' => 'Surname',
            'last_name' => 'Last Name',
            'email' => 'Email',
            'birthday' => 'Birthday',
            'gender' => 'Gender',
            'username' => 'Username',
            'password' => 'Password'
        ];

        $missing_fields = [];
        foreach ($required_fields as $field => $name) {
            if (empty($$field)) {
                $missing_fields[] = $name;
            }
        }

        if (!empty($missing_fields)) {
            throw new UserRegistrationException("Please fill in all required fields: " . implode(', ', $missing_fields));
        }

        if ($password !== $confirm_password) {
            throw new UserRegistrationException("Passwords do not match.");
        }

        if (!isStrongPassword($password)) {
            throw new WeakPasswordException("Password must meet the strength requirements (at least 8 characters, including uppercase, lowercase, number, and special character).");
        }
        if ($e = v_password($password)) throw new WeakPasswordException($e);
        if ($e = v_email($email, true)) throw new InvalidEmailException($e);
        if ($e = v_birthday($birthday ?? '')) throw new InvalidAgeException($e);
        if ($e = v_gender($gender ?? '')) throw new UserRegistrationException($e);
        if ($e = v_person_name($surname, "Surname", true)) throw new UserRegistrationException($e);
        if ($e = v_person_name($middle_name, "Middle name")) throw new UserRegistrationException($e);
        if ($e = v_person_name($last_name, "Last name", true)) throw new UserRegistrationException($e);
        if ($e = v_username($new_username)) throw new UserRegistrationException($e);

        $stmt = $conn->prepare("SELECT user_id FROM users WHERE username = ?");
        if (!$stmt) {
            throw new DatabaseException("Error preparing statement: " . $conn->error);
        }
        
        $stmt->bind_param("s", $new_username);
        
        if (!$stmt->execute()) {
            throw new DatabaseException("Error executing query: " . $stmt->error);
        }
        
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            throw new DuplicateUserException("Username already exists. Please choose a different one.");
        }
        $stmt->close();
        
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
        if (!$stmt) {
            throw new DatabaseException("Error preparing statement: " . $conn->error);
        }
        
        $stmt->bind_param("s", $email);
        
        if (!$stmt->execute()) {
            throw new DatabaseException("Error executing query: " . $stmt->error);
        }
        
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            throw new DuplicateUserException("Email already exists. Please use a different email address.");
        }
        $stmt->close();
        
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        
        $stmt = $conn->prepare("INSERT INTO users (username, password, role, email, surname, middle_name, last_name, birthday, gender, agreement_accepted, profile_picture) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) {
            throw new DatabaseException("Error preparing statement: " . $conn->error);
        }
        $default_avatar = "assets/default-avatar.jpg";
        $stmt->bind_param("sssssssssis", $new_username, $hashed_password, $user_role, $email, $surname, $middle_name, $last_name, $birthday, $gender, $agreement, $default_avatar);
        
        if ($stmt->execute()) {
            $new_user_id = $stmt->insert_id;
            
            $details = "Registered new user: $new_username ($surname $last_name) - Gender: $gender";
            $log_stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'INSERT', 'Users', ?, ?)");
            
            if ($log_stmt) {
                $log_stmt->bind_param("iis", $_SESSION["user_id"], $new_user_id, $details);
                if (!$log_stmt->execute()) {
                    error_log("Failed to log user registration: " . $log_stmt->error);
                }
                $log_stmt->close();
            }
            
            $success_message = "User registered successfully!";
            audit_log($conn, $_SESSION['user_id'] ?? null, $_SESSION['username'] ?? 'system', 'USER_REGISTERED', "Registered new user: $new_username (role: $user_role)");
            $_POST = array();
            
        } else {
            $stmt_basic = $conn->prepare("INSERT INTO users (username, password, role, profile_picture) VALUES (?, ?, ?, ?)");
            if ($stmt_basic) {
                $_def_av = "assets/default-avatar.jpg";
                $stmt_basic->bind_param("ssss", $new_username, $hashed_password, $user_role, $_def_av);
                
                if ($stmt_basic->execute()) {
                    $new_user_id = $stmt_basic->insert_id;
                    
                    $details = "Registered new user (basic): $new_username";
                    $log_stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'INSERT', 'Users', ?, ?)");
                    
                    if ($log_stmt) {
                        $log_stmt->bind_param("iis", $_SESSION["user_id"], $new_user_id, $details);
                        if (!$log_stmt->execute()) {
                            error_log("Failed to log user registration: " . $log_stmt->error);
                        }
                        $log_stmt->close();
                    }
                    
                    $success_message = "User registered successfully! (Basic registration - update database for full features)";
                    audit_log($conn, $_SESSION['user_id'] ?? null, $_SESSION['username'] ?? 'system', 'USER_REGISTERED', "Registered new user (basic): $new_username");
                    $_POST = array();
                } else {
                    throw new DatabaseException("Error registering user: " . $stmt_basic->error);
                }
                $stmt_basic->close();
            } else {
                throw new DatabaseException("Error preparing basic registration statement: " . $conn->error);
            }
        }
        
        if (isset($stmt)) {
            $stmt->close();
        }
        
    } catch (CSRFException $e) {
        $error_message = $e->getMessage();
    } catch (DuplicateUserException $e) {
        $error_message = $e->getMessage();
    } catch (InvalidAgeException $e) {
        $error_message = $e->getMessage();
    } catch (WeakPasswordException $e) {
        $error_message = $e->getMessage();
    } catch (InvalidEmailException $e) {
        $error_message = $e->getMessage();
    } catch (UserRegistrationException $e) {
        $error_message = $e->getMessage();
    } catch (DatabaseException $e) {
        error_log("Database error in user registration: " . $e->getMessage());
        $error_message = "A system error occurred. Please try again later.";
    } catch (Exception $e) {
        error_log("Unexpected error in user registration: " . $e->getMessage());
        $error_message = "An unexpected error occurred. Please try again.";
    }
}

try {
    $recent_users_query = "
        SELECT user_id, username, email, surname, last_name, gender, role, created_at 
        FROM users WHERE deleted_at IS NULL
        ORDER BY created_at DESC 
        LIMIT 15";
    
    $recent_users_result = $conn->query($recent_users_query);
    if (!$recent_users_result) {
        throw new DatabaseException("Failed to fetch recent users: " . $conn->error);
    }
} catch (Exception $e) {
    error_log("Error fetching recent users: " . $e->getMessage());
    $recent_users_result = false;
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register User - Motivational Library</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --primary-color: #9c3b2e;
            --primary-dark: #7a2c22;
            --secondary-color: #8a7d68;
            --success-color: #4d7a4a;
            --danger-color: #b0392b;
            --warning-color: #b6883f;
            --info-color: #9c3b2e;
            --text-dark: #1c1712;
            --text-light: #6b5f4d;
            --bg-light: #f1e8d6;
            --border-color: #d8c9a8;
            --shadow: 0 2px 10px rgba(0,0,0,0.1);
            --shadow-lg: 0 10px 30px rgba(0,0,0,0.1);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'IBM Plex Sans', sans-serif;
            background: var(--bg-light);
            color: #241d15;
            padding: clamp(15px, 3vw, 20px);
            line-height: 1.6;
        }

        .container {
            max-width: min(1920px, 100%);
            margin: 0 auto;
        }

        .header {
            margin-bottom: clamp(20px, 4vw, 30px);
            padding: clamp(15px, 3vw, 20px);
            background: #f7f1e3;
            border-radius: 0;
            box-shadow: var(--shadow);
        }

        .header h2 {
            color: var(--text-dark);
            margin-bottom: 10px;
            font-size: clamp(1.5em, 4vw, 1.8em);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .role-badge {
            background: var(--primary-color);
            color: white;
            padding: clamp(3px, 1vw, 4px) clamp(8px, 2vw, 12px);
            border-radius: 0;
            font-size: clamp(14px, 2vw, 15px);
            display: inline-block;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr));
            gap: clamp(15px, 3vw, 20px);
            margin-bottom: clamp(20px, 4vw, 30px);
        }

        .stat-card {
            background: #f7f1e3;
            padding: clamp(15px, 3vw, 20px);
            border-radius: 0;
            box-shadow: var(--shadow);
            text-align: center;
            transition: transform 0.3s ease;
        }

        .stat-card:hover {
            transform: translateY(-3px);
        }

        .stat-card i {
            font-size: clamp(1.5em, 4vw, 2em);
            margin-bottom: 10px;
        }

        .stat-number {
            font-size: clamp(1.5em, 4vw, 2em);
            font-weight: bold;
            color: var(--primary-color);
            margin: 10px 0;
        }

        .stat-label {
            color: var(--text-light);
            font-size: clamp(14px, 2vw, 15px);
        }

        .registration-form, .recent-users {
            background: #f7f1e3;
            padding: clamp(20px, 4vw, 25px);
            border-radius: 0;
            box-shadow: var(--shadow);
            margin-bottom: clamp(20px, 4vw, 25px);
        }

        .registration-form h3, .recent-users h3 {
            margin-top: 0;
            color: var(--text-dark);
            border-bottom: 2px solid var(--bg-light);
            padding-bottom: clamp(8px, 2vw, 10px);
            font-size: clamp(1.2em, 3vw, 1.4em);
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(260px, 100%), 1fr));
            gap: clamp(15px, 3vw, 20px);
        }

        .reg-pair { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(380px, 100%), 1fr)); gap: clamp(15px, 3vw, 20px); margin: clamp(15px, 3vw, 20px) 0; align-items: stretch; }
        .reg-pair > .password-requirements, .reg-pair > .agreement-section { margin: 0; }

        .form-group {
            display: flex;
            flex-direction: column;
            margin-bottom: clamp(12px, 2vw, 15px);
        }

        .form-group label {
            margin-bottom: clamp(6px, 1vw, 8px);
            font-weight: 600;
            color: #4a4034;
            display: flex;
            align-items: center;
            gap: 5px;
            font-size: clamp(0.85em, 2vw, 0.9em);
        }

        .required::after {
            content: '*';
            color: var(--danger-color);
            margin-left: 4px;
        }

        .form-group input, .form-group select {
            padding: clamp(10px, 2vw, 12px);
            border: 2px solid var(--border-color);
            border-radius: 0;
            font-size: clamp(15px, 2vw, 17px);
            transition: all 0.3s ease;
            min-height: clamp(44px, 6vw, 48px);
            width: 100%;
        }

        .form-group input:focus, .form-group select:focus {
            outline: none;
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px rgba(156,59,46, 0.1);
        }

        .form-group input.valid, .form-group select.valid {
            border-color: var(--success-color);
            background-color: #eef2e2;
        }

        .form-group input.invalid, .form-group select.invalid {
            border-color: var(--danger-color);
            background-color: #f6e6e1;
        }

        .form-hint {
            font-size: clamp(14px, 1.8vw, 15px);
            margin-top: 5px;
            height: 15px;
            transition: all 0.3s;
        }

        .hint-valid {
            color: var(--success-color);
        }

        .hint-invalid {
            color: var(--danger-color);
        }

        .hint-info {
            color: var(--info-color);
        }

        .checking {
            color: var(--warning-color);
        }

        .password-strength {
            margin-top: 5px;
            font-size: clamp(14px, 1.8vw, 15px);
            height: 15px;
        }

        .strength-weak { color: var(--danger-color); }
        .strength-medium { color: var(--warning-color); }
        .strength-strong { color: var(--success-color); }

        .btn {
            padding: clamp(10px, 2vw, 12px) clamp(20px, 3vw, 25px);
            border: none;
            border-radius: 0;
            cursor: pointer;
            font-size: clamp(15px, 2vw, 17px);
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: clamp(44px, 6vw, 48px);
            text-decoration: none;
        }

        .btn-primary {
            background: var(--primary-color);
            color: white;
        }

        .btn-primary:hover {
            background: var(--primary-dark);
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
        }

        .btn-secondary {
            background: var(--secondary-color);
            color: white;
        }

        .btn-secondary:hover {
            background: #6b5f4d;
            transform: translateY(-2px);
        }

        .message {
            padding: clamp(12px, 2vw, 15px);
            margin-bottom: clamp(15px, 3vw, 20px);
            border-radius: 0;
            border-left: 4px solid;
            font-size: clamp(15px, 2vw, 17px);
        }

        .success {
            background: #e0e8d2;
            color: #3d5f39;
            border-left-color: var(--success-color);
        }

        .error {
            background: #efd5cf;
            color: #7a2c22;
            border-left-color: var(--danger-color);
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: clamp(12px, 2vw, 15px);
            font-size: clamp(14px, 2vw, 15px);
        }

        table th, table td {
            padding: clamp(8px, 2vw, 12px) clamp(10px, 2vw, 15px);
            text-align: left;
            border-bottom: 1px solid #e3d6b8;
        }

        table th {
            background: #2a2116;
            color: white;
            font-weight: 600;
        }

        table tr:hover {
            background: #f1e8d6;
        }

        .empty-state {
            text-align: center;
            padding: clamp(30px, 6vw, 40px);
            color: var(--text-light);
        }

        .empty-state i {
            font-size: clamp(2em, 6vw, 3em);
            margin-bottom: 15px;
            color: #b8aa8c;
        }

        .timestamp {
            font-size: clamp(14px, 1.8vw, 15px);
            color: var(--text-light);
        }

        .user-badge {
            background: #e8dcc0;
            color: var(--primary-color);
            padding: clamp(3px, 1vw, 4px) clamp(6px, 1.5vw, 8px);
            border-radius: 0;
            font-size: clamp(14px, 1.8vw, 15px);
            font-weight: bold;
        }

        .form-actions {
            display: flex;
            gap: clamp(10px, 2vw, 15px);
            margin-top: clamp(15px, 3vw, 20px);
            flex-wrap: wrap;
        }

        .password-requirements {
            background: #f1e8d6;
            padding: clamp(12px, 2vw, 15px);
            border-radius: 0;
            margin-top: clamp(8px, 2vw, 10px);
            font-size: clamp(14px, 2vw, 15px);
        }

        .password-requirements ul {
            margin: clamp(8px, 2vw, 10px) 0;
            padding-left: 20px;
        }

        .requirement-met {
            color: var(--success-color);
        }

        .requirement-not-met {
            color: var(--text-light);
        }

        .age-display {
            background: #e8dcc0;
            padding: clamp(6px, 1.5vw, 8px) clamp(10px, 2vw, 12px);
            border-radius: 0;
            margin-top: 5px;
            font-size: clamp(14px, 2vw, 15px);
            color: var(--primary-color);
            font-weight: bold;
        }

        .agreement-section {
            background: #f1e8d6;
            padding: clamp(15px, 3vw, 20px);
            border-radius: 0;
            margin: clamp(15px, 3vw, 20px) 0;
            border: 1px solid #e8dcc0;
        }

        .agreement-checkbox {
            display: flex;
            align-items: flex-start;
            gap: clamp(8px, 2vw, 10px);
            margin-bottom: clamp(12px, 2vw, 15px);
        }

        .agreement-checkbox input[type="checkbox"] {
            margin-top: 3px;
            transform: scale(1.2);
        }

        .agreement-checkbox label {
            font-weight: normal;
            cursor: pointer;
            font-size: clamp(15px, 2vw, 17px);
        }

        .agreement-content {
            background: #f7f1e3;
            padding: clamp(12px, 2vw, 15px);
            border-radius: 0;
            border: 1px solid #dee2e6;
            max-height: 200px;
            overflow-y: auto;
            font-size: clamp(14px, 2vw, 15px);
            line-height: 1.5;
        }

        .agreement-content h4 {
            margin-top: 0;
            color: var(--text-dark);
            font-size: clamp(15px, 2vw, 17px);
        }

        .agreement-content ul {
            margin: clamp(8px, 2vw, 10px) 0;
            padding-left: 20px;
        }

        .agreement-content li {
            margin-bottom: clamp(6px, 1.5vw, 8px);
        }

        .gender-badge {
            padding: clamp(3px, 1vw, 4px) clamp(6px, 1.5vw, 8px);
            border-radius: 0;
            font-size: clamp(14px, 1.6vw, 15px);
            font-weight: bold;
        }

        .gender-male {
            background: #e8dcc0;
            color: #7a2c22;
        }

        .gender-female {
            background: #efd5cf;
            color: #8f2d21;
        }

        .gender-other {
            background: #e8dcc0;
            color: #8e44ad;
        }

        .terms-modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .terms-content {
            background: #f7f1e3;
            padding: clamp(20px, 4vw, 30px);
            border-radius: 0;
            max-width: min(600px, 100%);
            max-height: 80vh;
            overflow-y: auto;
            box-shadow: var(--shadow-lg);
        }

        .terms-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: clamp(15px, 3vw, 20px);
            border-bottom: 2px solid var(--bg-light);
            padding-bottom: clamp(8px, 2vw, 10px);
        }

        .terms-header h3 {
            margin: 0;
            color: var(--text-dark);
            font-size: clamp(1.2em, 3vw, 1.4em);
        }

        .close-modal {
            background: none;
            border: none;
            font-size: clamp(20px, 4vw, 24px);
            cursor: pointer;
            color: var(--text-light);
            padding: 5px;
        }

        .close-modal:hover {
            color: var(--danger-color);
        }

        @media (max-width: 768px) {
            .form-grid {
                grid-template-columns: 1fr;
            }
            
            .form-actions {
                flex-direction: column;
            }
            
            .form-actions .btn {
                width: 100%;
                justify-content: center;
            }
            
            table {
                display: block;
                overflow-x: auto;
                white-space: nowrap;
            }
            
            .terms-content {
                margin: 10px;
                padding: 20px;
            }
            
            .stats-grid {
                grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            }
        }

        @media (max-width: 480px) {
            body {
                padding: 10px;
            }
            
            .header, .registration-form, .recent-users {
                padding: 15px;
            }
            
            .form-group input, .form-group select {
                font-size: var(--fs-md,1rem); /* Prevent zoom on iOS */
            }
            
            .btn {
                font-size: var(--fs-md,1rem); /* Prevent zoom on iOS */
            }
            
            .agreement-checkbox {
                align-items: center;
            }
        }

        @media (max-width: 320px) {
            .container {
                padding: 5px;
            }
            
            .header h2 {
                font-size: 1.3em;
            }
            
            .registration-form h3, .recent-users h3 {
                font-size: 1.1em;
            }
        }

        .loading {
            display: inline-block;
            width: 20px;
            height: 20px;
            border: 3px solid rgba(255,255,255,.3);
            border-radius: 50%;
            border-top-color: white;
            animation: spin 1s ease-in-out infinite;
        }

        @keyframes spin {
            to { transform: rotate(360deg); }
        }

        @media (prefers-contrast: high) {
            .form-group input, .form-group select {
                border-width: 2px;
            }
            
            .btn {
                border: 2px solid transparent;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            * {
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script src="localon.js" defer></script>
</head>
<body>
    <div class="container">
        <div class="page-head">
            <h2 class="page-title"><i class="fa fa-user-plus"></i> Register New User</h2>
            <div class="page-actions">
                <span class="role-badge"><?php echo htmlspecialchars($role); ?></span>
                <button type="button" class="page-back" onclick="window.parent.showContent('dashboard')"><i class="fas fa-arrow-left"></i> Back</button>
            </div>
        </div>


        <?php if ($success_message) { ?>
            <div class="message success">
                <i class="fa fa-check-circle"></i> <?php echo htmlspecialchars($success_message); ?>
            </div>
        <?php } ?>
        <?php if ($error_message) { ?>
            <div class="message error">
                <i class="fa fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php } ?>


        <div class="registration-form">
            <h3><i class="fa fa-user-edit"></i> Complete User Registration Form</h3>
            <form method="POST" id="registrationForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="surname" class="required">First Name</label>
                        <input type="text" id="surname" name="surname" 
                               value="<?php echo htmlspecialchars($_POST['surname'] ?? ''); ?>" 
                               placeholder="Enter first name" required
                               oninput="validateName(this, 'surname')">
                        <div id="surname-hint" class="form-hint"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="middle_name">Middle Name</label>
                        <input type="text" id="middle_name" name="middle_name" 
                               value="<?php echo htmlspecialchars($_POST['middle_name'] ?? ''); ?>" 
                               placeholder="Enter middle name"
                               oninput="validateName(this, 'middle')">
                        <div id="middle_name-hint" class="form-hint"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="last_name" class="required">Last Name</label>
                        <input type="text" id="last_name" name="last_name" 
                               value="<?php echo htmlspecialchars($_POST['last_name'] ?? ''); ?>" 
                               placeholder="Enter last name" required
                               oninput="validateName(this, 'lastname')">
                        <div id="last_name-hint" class="form-hint"></div>
                    </div>

                    <div class="form-group">
                        <label for="email" class="required">Email Address</label>
                        <input type="email" id="email" name="email" 
                               value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" 
                               placeholder="Enter email address" required
                               oninput="validateEmail()">
                        <div id="email-hint" class="form-hint"></div>
                    </div>

                    <div class="form-group">
                        <label for="birthday" class="required">Date of Birth</label>
                        <input type="date" id="birthday" name="birthday" 
                               value="<?php echo htmlspecialchars($_POST['birthday'] ?? ''); ?>" 
                               min="<?php echo earliest_birthday(); ?>" max="<?php echo latest_birthday(); ?>"
                               required
                               onchange="calculateAge()">
                        <div id="age-display" class="age-display" style="display: none;"></div>
                        <div id="birthday-hint" class="form-hint"></div>
                    </div>

                    <div class="form-group">
                        <label for="gender" class="required">Gender</label>
                        <select id="gender" name="gender" required onchange="validateGender()">
                            <option value="">Select Gender</option>
                            <option value="Male" <?php echo (isset($_POST['gender']) && $_POST['gender'] == 'Male') ? 'selected' : ''; ?>>Male</option>
                            <option value="Female" <?php echo (isset($_POST['gender']) && $_POST['gender'] == 'Female') ? 'selected' : ''; ?>>Female</option>
                            <option value="Other" <?php echo (isset($_POST['gender']) && $_POST['gender'] == 'Other') ? 'selected' : ''; ?>>Prefer not to say</option>
                        </select>
                        <div id="gender-hint" class="form-hint"></div>
                    </div>

                    <div class="form-group">
                        <label for="username" class="required">Username</label>
                        <input type="text" id="username" name="username" 
                               value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>" 
                               placeholder="Enter username" required
                               oninput="validateUsername()">
                        <div id="username-hint" class="form-hint"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="password" class="required">Password</label>
                        <input type="password" id="password" name="password" 
                               placeholder="Enter password" required
                               oninput="validatePassword()">
                        <div id="password-strength" class="form-hint"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="confirm_password" class="required">Confirm Password</label>
                        <input type="password" id="confirm_password" name="confirm_password" 
                               placeholder="Confirm password" required
                               oninput="validatePasswordMatch()">
                        <div id="password-match" class="form-hint"></div>
                    </div>
                </div>

                <div class="reg-pair">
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

                <div class="agreement-section">
                    <h4 style="margin:0 0 14px;color:#1c1712;font-size:var(--fs-lg,1.125rem);font-weight:700"><i class="fa fa-user-tag"></i> Account Role</h4>
                    <div class="form-grid" style="grid-template-columns:repeat(2,1fr);gap:10px">
                        <label style="display:flex;align-items:center;gap:8px;padding:12px;border:2px solid #d8c9a8;border-radius:0;cursor:pointer;transition:.2s;font-weight:normal"
                               id="roleLabel_user" onclick="selectRole('user')">
                            <input type="radio" name="user_role" value="user" id="role_user"
                                <?php echo (!isset($_POST['user_role']) || $_POST['user_role']==='user') ? 'checked' : ''; ?>
                                onchange="selectRole('user')" style="width:auto;min-height:auto">
                            <span><i class="fa fa-user" style="color:#9c3b2e"></i><br><strong>User</strong><br>
                            <small style="color:#6b5f4d;font-size:var(--fs-sm,0.8125rem)">Browse &amp; rent books</small></span>
                        </label>
                        <label style="display:flex;align-items:center;gap:8px;padding:12px;border:2px solid #d8c9a8;border-radius:0;cursor:pointer;transition:.2s;font-weight:normal"
                               id="roleLabel_admin" onclick="selectRole('admin')">
                            <input type="radio" name="user_role" value="admin" id="role_admin"
                                <?php echo (isset($_POST['user_role']) && $_POST['user_role']==='admin') ? 'checked' : ''; ?>
                                onchange="selectRole('admin')" style="width:auto;min-height:auto">
                            <span><i class="fa fa-user-shield" style="color:#b0392b"></i><br><strong>Admin</strong><br>
                            <small style="color:#6b5f4d;font-size:var(--fs-sm,0.8125rem)">Runs the counter &amp; the system</small></span>
                        </label>
                    </div>
                    <p style="font-size:var(--fs-xs,0.75rem);color:#6b5f4d;margin:10px 0 0"><i class="fa fa-info-circle"></i> The account agreement is automatically accepted for admin-registered accounts.</p>
                </div>

                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary" id="submit-btn">
                        <i class="fa fa-user-plus"></i> Register User
                    </button>
                    <button type="reset" class="btn btn-secondary" onclick="resetForm()">
                        <i class="fa fa-undo"></i> Reset Form
                    </button>
                    <button type="button" class="btn btn-secondary" onclick="fillSampleData()">
                        <i class="fa fa-magic"></i> Fill Sample Data
                    </button>
                </div>
            </form>
        </div>

        <div class="recent-users">
            <h3><i class="fa fa-clock-rotate-left"></i> Recently Registered Users</h3>
            <?php if ($recent_users_result && $recent_users_result->num_rows > 0) { ?>
                <table>
                    <thead>
                        <tr>
                            <th>User ID</th>
                            <th>Name</th>
                            <th>Username</th>
                            <th>Email</th>
                            <th>Gender</th>
                            <th>Role</th>
                            <th>Registered Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($user = $recent_users_result->fetch_assoc()) { 
                            $gender_class = 'gender-' . strtolower($user['gender'] ?? '');
                            $full_name = trim(($user['surname'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                        ?>
                            <tr>
                                <td>#<?php echo $user['user_id']; ?></td>
                                <td><?php echo $full_name !== '' ? htmlspecialchars($full_name) : '<span style="color:#a39679">—</span>'; ?></td>
                                <td><?php echo htmlspecialchars($user['username']); ?></td>
                                <td><?php echo !empty($user['email']) ? htmlspecialchars($user['email']) : '<span style="color:#a39679">—</span>'; ?></td>
                                <td>
                                    <?php if (!empty($user['gender'])): ?>
                                    <span class="gender-badge <?php echo $gender_class; ?>"><?php echo htmlspecialchars($user['gender'] === 'Other' ? 'Prefer not to say' : $user['gender']); ?></span>
                                    <?php else: ?><span style="color:#a39679">—</span><?php endif; ?>
                                </td>
                                <td>
                                    <span class="user-badge"><?php echo htmlspecialchars($user['role']); ?></span>
                                </td>
                                <td class="timestamp">
                                    <?php echo date('M j, Y g:i A', strtotime($user['created_at'])); ?>
                                </td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            <?php } else { ?>
                <div class="empty-state">
                    <i class="fa fa-users"></i>
                    <p>No users registered yet or unable to load user data. Register your first user above.</p>
                </div>
            <?php } ?>
        </div>
    </div>

    <script>
        function debounce(func, delay) {
            let timer;
            return function(...args) {
                clearTimeout(timer);
                timer = setTimeout(() => func.apply(this, args), delay);
            };
        }

        let checkingUsername = false;
        let checkingEmail = false;
        let termsModalOpenedTime = null;

        async function checkAvailability(field, value, hintId) {
            const hint = document.getElementById(hintId);
            hint.textContent = 'Checking...';
            hint.className = 'form-hint checking';

            try {
                const response = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `action=check_${field}&${field}=${encodeURIComponent(value)}`
                });
                
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                
                const data = await response.json();
                
                if (data.error) {
                    hint.textContent = data.error;
                    hint.className = 'form-hint hint-invalid';
                    document.getElementById(field).className = 'invalid';
                } else if (data.exists) {
                    hint.textContent = `${field.charAt(0).toUpperCase() + field.slice(1)} already exists`;
                    hint.className = 'form-hint hint-invalid';
                    document.getElementById(field).className = 'invalid';
                } else {
                    hint.textContent = `✓ ${field.charAt(0).toUpperCase() + field.slice(1)} available`;
                    hint.className = 'form-hint hint-valid';
                    document.getElementById(field).className = 'valid';
                }
            } catch (e) {
                hint.textContent = 'Error checking availability';
                hint.className = 'form-hint hint-invalid';
                console.error('Availability check error:', e);
            }
        }

        function validateName(input, type) {
            const hint = document.getElementById(input.id + '-hint');
            const value = input.value.trim();
            
            if (value.length === 0) {
                if (type === 'middle') {
                    hint.textContent = 'Optional field';
                    hint.className = 'form-hint hint-info';
                    input.className = '';
                } else {
                    hint.textContent = 'This field is required';
                    hint.className = 'form-hint hint-invalid';
                    input.className = 'invalid';
                }
                return;
            }
            
            if (!/^[A-Za-z\s]{2,}$/.test(value)) {
                hint.textContent = 'Only letters and spaces allowed, minimum 2 characters';
                hint.className = 'form-hint hint-invalid';
                input.className = 'invalid';
            } else {
                hint.textContent = '✓ Valid name';
                hint.className = 'form-hint hint-valid';
                input.className = 'valid';
            }
        }
        
        const debouncedValidateEmail = debounce(function() {
            const email = document.getElementById('email').value.trim();
            const hint = document.getElementById('email-hint');
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            
            if (email.length === 0) {
                hint.textContent = 'Email is required';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('email').className = 'invalid';
                return;
            } else if (!emailRegex.test(email)) {
                hint.textContent = 'Please enter a valid email address';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('email').className = 'invalid';
                return;
            }
            
            checkAvailability('email', email, 'email-hint');
        }, 500);
        
        function validateEmail() {
            debouncedValidateEmail();
        }
        
        function validateGender() {
            const gender = document.getElementById('gender').value;
            const hint = document.getElementById('gender-hint');
            
            if (!gender) {
                hint.textContent = 'Please select your gender';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('gender').className = 'invalid';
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
                hint.textContent = 'Please select your date of birth';
                hint.className = 'form-hint hint-invalid';
                document.getElementById('birthday').className = 'invalid';
                return;
            }
            
            const birthDate = new Date(birthday);
            const today = new Date();
            let age = today.getFullYear() - birthDate.getFullYear();
            const monthDiff = today.getMonth() - birthDate.getMonth();
            
            if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < birthDate.getDate())) {
                age--;
            }
            
            if (age < 18) {
                hint.textContent = 'Must be at least 18 years old';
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
                ageDisplay.style.display = 'block';
            }
        }
        
        const debouncedValidateUsername = debounce(function() {
            const username = document.getElementById('username').value.trim();
            const hint = document.getElementById('username-hint');
            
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
            }
            
            checkAvailability('username', username, 'username-hint');
        }, 500);
        
        function validateUsername() {
            debouncedValidateUsername();
        }
        
        function validatePassword() {
            const password = document.getElementById('password').value;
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
                strengthText.textContent = 'Password is required';
                strengthText.className = 'form-hint hint-invalid';
                document.getElementById('password').className = 'invalid';
            } else if (strength < 5) {
                strengthText.textContent = 'Weak password';
                strengthText.className = 'form-hint strength-weak';
                document.getElementById('password').className = 'invalid';
            } else {
                strengthText.textContent = 'Strong password ✓';
                strengthText.className = 'form-hint strength-strong';
                document.getElementById('password').className = 'valid';
            }
            
            validatePasswordMatch();
        }
        
        function validatePasswordMatch() {
            const password = document.getElementById('password').value;
            const confirmPassword = document.getElementById('confirm_password').value;
            const matchText = document.getElementById('password-match');
            
            if (confirmPassword.length === 0) {
                matchText.textContent = 'Please confirm your password';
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
            document.getElementById('registrationForm').reset();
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
        }
        
        function fillSampleData() {
            document.getElementById('surname').value = 'Hexa';
            document.getElementById('middle_name').value = 'Octa';
            document.getElementById('last_name').value = 'Nona';
            document.getElementById('email').value = 'Nona@example.com';
            document.getElementById('birthday').value = '1990-05-15';
            document.getElementById('gender').value = 'Male';
            document.getElementById('username').value = 'Nona_user';
            document.getElementById('password').value = 'Password123!';
            document.getElementById('confirm_password').value = 'Password123!';
            selectRole('user');
            
            validateName(document.getElementById('surname'), 'surname');
            validateName(document.getElementById('middle_name'), 'middle');
            validateName(document.getElementById('last_name'), 'lastname');
            validateEmail();
            calculateAge();
            validateGender();
            validateUsername();
            validatePassword();
            validatePasswordMatch();
            validateAgreement();
        }
        
        setTimeout(function() {
            const messages = document.querySelectorAll('.message');
            messages.forEach(function(message) {
                message.style.display = 'none';
            });
        }, 5000);
        

        function togglePwd(inputId, iconId) {
            const input = document.getElementById(inputId);
            const icon = document.getElementById(iconId);
            if (input.type === 'password') {
                input.type = 'text';
                icon.className = 'fa fa-eye-slash';
            } else {
                input.type = 'password';
                icon.className = 'fa fa-eye';
            }
        }

        function selectRole(role) {
            ['user','admin'].forEach(r => {
                const lbl = document.getElementById('roleLabel_' + r);
                if (lbl) lbl.style.borderColor = r === role ? '#9c3b2e' : '#d8c9a8';
            });
            const el = document.getElementById('role_' + role);
            if (el) el.checked = true;
        }
        document.addEventListener('DOMContentLoaded', function() {
            const checked = document.querySelector('input[name="user_role"]:checked');
            if (checked) selectRole(checked.value);
        });

        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('surname').focus();
        });
        
        document.getElementById('registrationForm').addEventListener('submit', function(e) {
            const requiredFields = document.querySelectorAll('input[required], select[required]');
            let allValid = true;
            
            requiredFields.forEach(field => {
                if (!field.value.trim() && field.type !== 'checkbox') {
                    allValid = false;
                    field.className = 'invalid';
                }
            });
            
            if (!allValid) {
                e.preventDefault();
                alert('Please fill in all required fields before submitting.');
            }
        });
        
        window.onclick = function(event) {
            const modal = document.getElementById('termsModal');
            if (event.target === modal) {
                closeTerms();
            }
        }

        function handleResize() {
            const viewportWidth = window.innerWidth;
            
            if (viewportWidth < 480) {
                document.body.style.padding = '10px';
            } else {
                document.body.style.padding = '20px';
            }
        }

        handleResize();

        window.addEventListener('resize', handleResize);
    </script>
</body>
</html>