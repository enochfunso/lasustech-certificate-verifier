<?php
// functions.php - Shared utility functions
// QR codes are generated using an external API (internet connection required)

require_once 'config.php';

/**
 * Log an action to audit_logs table
 */
function logAudit($action_type, $certificate_id = null, $result = '') {
    global $conn;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $stmt = $conn->prepare("INSERT INTO audit_logs (action_type, user_ip, certificate_id, result) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("ssss", $action_type, $ip, $certificate_id, $result);
    $stmt->execute();
    $stmt->close();
}

/**
 * Compute SHA-256 hash of a file
 */
function computeHash($file_tmp_path) {
    return hash_file('sha256', $file_tmp_path);
}

/**
 * Generate QR code PNG using an external API (requires internet)
 * Returns the path to the saved image file
 */
function generateQRCode($cert_id, $verification_url) {
    // Ensure qr_codes directory exists
    if (!is_dir('qr_codes')) {
        mkdir('qr_codes', 0755, true);
    }
    
    $qr_path = "qr_codes/" . $cert_id . ".png";
    
    // Use free QR API (no library required)
    $api_url = "https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=" . urlencode($verification_url);
    
    // Download the QR code image
    $qr_image = file_get_contents($api_url);
    if ($qr_image !== false) {
        file_put_contents($qr_path, $qr_image);
    } else {
        // Fallback: create a simple error message image (optional)
        $qr_path = '';
    }
    
    return $qr_path;
}

/**
 * Check if admin is logged in, redirect if not
 */
function requireAdminLogin() {
    if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
        header('Location: admin.php?action=login');
        exit;
    }
}

/**
 * Get all certificates with optional search
 */
function getCertificates($search = '') {
    global $conn;
    if ($search) {
        $search = "%$search%";
        $stmt = $conn->prepare("SELECT * FROM certificates WHERE cert_id LIKE ? OR student_name LIKE ? OR degree LIKE ? ORDER BY created_at DESC");
        $stmt->bind_param("sss", $search, $search, $search);
    } else {
        $stmt = $conn->prepare("SELECT * FROM certificates ORDER BY created_at DESC");
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $certificates = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $certificates;
}
?>