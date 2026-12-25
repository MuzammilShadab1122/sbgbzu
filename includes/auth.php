<?php
// includes/auth.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function check_auth($require_admin = false) {
    if (!isset($_SESSION['role'])) { header('Location: login.php'); exit; }
    if ($require_admin && !in_array($_SESSION['role'], ['admin', 'super_admin', 'events_admin', 'blog_admin'], true)) { header('Location: index.php'); exit; }
}

function check_admin_access() {
    if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['admin', 'super_admin'], true)) { header('Location: login.php'); exit; }
}

function check_super_admin() {
    if (($_SESSION['role'] ?? '') !== 'super_admin') {
        $role = $_SESSION['role'] ?? '';
        $destination = ['admin' => 'admin_attendees.php', 'events_admin' => 'events_admin.php', 'blog_admin' => 'blog_admin.php'][$role] ?? 'login.php';
        header('Location: ' . $destination);
        exit;
    }
}

function check_role($role) {
    if (($_SESSION['role'] ?? '') !== $role && ($_SESSION['role'] ?? '') !== 'super_admin') {
        $dest = ['admin'=>'admin_attendees.php','events_admin'=>'events_admin.php','blog_admin'=>'blog_admin.php'][$_SESSION['role'] ?? ''] ?? 'login.php';
        header('Location: ' . $dest); exit;
    }
}
function is_admin() { return isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin', 'events_admin', 'blog_admin'], true); }
function is_super_admin() { return isset($_SESSION['role']) && $_SESSION['role'] === 'super_admin'; }

function is_member() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'member' && !empty($_SESSION['member_id']);
}

function get_logged_member() {
    global $db;
    if (!is_member()) return null;
    if (!isset($db)) {
        require_once __DIR__ . '/db.php';
    }
    try {
        $stmt = $db->prepare("SELECT * FROM `members` WHERE `id` = ?");
        $stmt->execute([$_SESSION['member_id']]);
        return $stmt->fetch() ?: null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Unified Login Function:
 * Accepts Member ID / Admin Email / Username / Full Name + Password.
 * 1. Checks `users` table for Admin.
 * 2. Checks `members` table for Member using member_code, id, or name.
 * STRICT: Only credentials created/entered by Admin are permitted (no default passwords).
 */
function login_user($username_or_id, $password) {
    global $db;
    if (!isset($db)) {
        require_once __DIR__ . '/db.php';
    }
    
    $input = trim($username_or_id);
    $pass = trim($password);
    
    if (empty($input) || empty($pass)) {
        return false;
    }
    
    // 1. Try Admin Login (database-backed accounts only)
    try {
        $stmt = $db->prepare("SELECT id, email, password, role FROM users WHERE LOWER(email) = LOWER(?) AND role IN ('admin', 'super_admin', 'events_admin', 'blog_admin') LIMIT 1");
        $stmt->execute([$input]);
        $adminUser = $stmt->fetch();
        if ($adminUser && password_verify($pass, $adminUser['password'])) {
            session_regenerate_id(true);
            $_SESSION['role'] = $adminUser['role'];
            $_SESSION['admin_user_id'] = (int) $adminUser['id'];
            $_SESSION['user_name'] = $adminUser['role'] === 'super_admin' ? 'Super Admin' : $adminUser['email'];
            unset($_SESSION['member_id'], $_SESSION['member_code'], $_SESSION['member_name']);
            return $adminUser['role'];
        }
    } catch (Exception $e) {
        error_log('Admin login lookup failed: ' . $e->getMessage());
    }

    // 2. Try Member Login (members table by Member Code/ID, numeric ID, or Name)
    try {
        $stmt = $db->prepare("SELECT * FROM `members` WHERE LOWER(`member_code`) = LOWER(?) OR `id` = ? OR LOWER(`name`) = LOWER(?) OR `name` LIKE ?");
        $stmt->execute([$input, is_numeric($input) ? intval($input) : 0, $input, '%' . $input . '%']);
        $members = $stmt->fetchAll();
        
        foreach ($members as $mb) {
            // Verify password strictly against database hash
            if (!empty($mb['password']) && password_verify($pass, $mb['password'])) {
                $_SESSION['role'] = 'member';
                $_SESSION['member_id'] = $mb['id'];
                $_SESSION['member_code'] = $mb['member_code'] ?? ('SBG-' . sprintf('%03d', $mb['id']));
                $_SESSION['member_name'] = $mb['name'];
                $_SESSION['user_name'] = $mb['name'];
                return 'member';
            }
        }
    } catch (Exception $e) {}
    
    return false;
}

function login_guest() {
    $_SESSION['role'] = 'guest';
    $_SESSION['user_name'] = 'Guest Explorer';
    unset($_SESSION['member_id']);
}

function logout() {
    $_SESSION = [];
    session_destroy();
}
