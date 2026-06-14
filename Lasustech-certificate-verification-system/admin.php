<?php
require_once 'config.php';
require_once 'functions.php';

// Handle logout
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    session_destroy();
    header('Location: admin.php?action=login');
    exit;
}

// Handle login
if (isset($_POST['login'])) {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';
    $stmt = $conn->prepare("SELECT admin_id, username, password_hash, role FROM admins WHERE username = ?");
    $stmt->bind_param("s", $username);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        if (password_verify($password, $row['password_hash'])) {
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_username'] = $row['username'];
            $_SESSION['admin_role'] = $row['role'];
            $_SESSION['admin_id'] = $row['admin_id'];
            // Update last login
            $update = $conn->prepare("UPDATE admins SET last_login = NOW() WHERE admin_id = ?");
            $update->bind_param("i", $row['admin_id']);
            $update->execute();
            logAudit('LOGIN', null, "Admin {$username} logged in");
            header('Location: admin.php?action=dashboard');
            exit;
        }
    }
    $login_error = "Invalid username or password.";
}

// All actions below require login
requireAdminLogin();

// Handle Add Certificate
if (isset($_POST['add_certificate'])) {
    $cert_id = trim($_POST['cert_id']);
    $student_name = trim($_POST['student_name']);
    $degree = trim($_POST['degree']);
    $grad_year = intval($_POST['graduation_year']);
    $created_by = $_SESSION['admin_username'];
    
    // Validate
    $errors = [];
    if (empty($cert_id) || empty($student_name) || empty($degree) || empty($grad_year)) $errors[] = "All fields are required.";
    if (!preg_match('/^[A-Za-z0-9\/\-_]+$/', $cert_id)) $errors[] = "Certificate ID contains invalid characters.";
    if ($grad_year < 1900 || $grad_year > date('Y')+5) $errors[] = "Invalid graduation year.";
    if (!isset($_FILES['pdf_file']) || $_FILES['pdf_file']['error'] !== UPLOAD_ERR_OK) $errors[] = "PDF file is required.";
    
    if (empty($errors)) {
        $tmp_path = $_FILES['pdf_file']['tmp_name'];
        $file_hash = computeHash($tmp_path);
        
        // Check duplicate hash
        $check = $conn->prepare("SELECT cert_id FROM certificates WHERE file_hash = ?");
        $check->bind_param("s", $file_hash);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            $errors[] = "This PDF file has already been registered with another certificate.";
        } else {
            // Save PDF file
            if (!is_dir('uploads')) mkdir('uploads', 0755, true);
            $safe_filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', $cert_id) . '.pdf';
            $file_path = 'uploads/' . $safe_filename;
            move_uploaded_file($tmp_path, $file_path);
            
            // Insert into database
            $stmt = $conn->prepare("INSERT INTO certificates (cert_id, student_name, degree, graduation_year, file_hash, file_path, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sssisss", $cert_id, $student_name, $degree, $grad_year, $file_hash, $file_path, $created_by);
            if ($stmt->execute()) {
                // Generate QR code
                $verification_url = "http://" . $_SERVER['HTTP_HOST'] . dirname($_SERVER['SCRIPT_NAME']) . "/index.php?cert_id=" . urlencode($cert_id);
                $qr_path = generateQRCode($cert_id, $verification_url);
                logAudit('ADD_CERT', $cert_id, "Added by {$created_by}");
                $add_success = "Certificate added successfully! <a href='$qr_path' download>Download QR Code (PNG)</a>";
            } else {
                $errors[] = "Database error: " . $conn->error;
            }
        }
    }
}

// Handle Edit Certificate
if (isset($_POST['edit_certificate'])) {
    $old_id = $_POST['old_cert_id'];
    $cert_id = trim($_POST['cert_id']);
    $student_name = trim($_POST['student_name']);
    $degree = trim($_POST['degree']);
    $grad_year = intval($_POST['graduation_year']);
    
    $stmt = $conn->prepare("UPDATE certificates SET cert_id=?, student_name=?, degree=?, graduation_year=? WHERE cert_id=?");
    $stmt->bind_param("sssis", $cert_id, $student_name, $degree, $grad_year, $old_id);
    if ($stmt->execute()) {
        logAudit('EDIT_CERT', $cert_id, "Edited by {$_SESSION['admin_username']}");
        $edit_success = "Certificate updated.";
        // Regenerate QR if cert_id changed
        if ($old_id !== $cert_id) {
            $verification_url = "http://" . $_SERVER['HTTP_HOST'] . dirname($_SERVER['SCRIPT_NAME']) . "/index.php?cert_id=" . urlencode($cert_id);
            generateQRCode($cert_id, $verification_url);
            unlink("qr_codes/$old_id.png");
        }
    } else {
        $edit_error = "Update failed.";
    }
}

// Handle Delete Certificate
if (isset($_GET['delete'])) {
    $cert_id = $_GET['delete'];
    $stmt = $conn->prepare("DELETE FROM certificates WHERE cert_id = ?");
    $stmt->bind_param("s", $cert_id);
    if ($stmt->execute()) {
        logAudit('DELETE_CERT', $cert_id, "Deleted by {$_SESSION['admin_username']}");
        // Remove associated files
        if (file_exists("qr_codes/$cert_id.png")) unlink("qr_codes/$cert_id.png");
        $delete_success = "Certificate deleted.";
    } else {
        $delete_error = "Delete failed.";
    }
    header("Location: admin.php?action=manage");
    exit;
}

// Handle Backup Database
if (isset($_GET['backup'])) {
    $filename = "cert_backup_" . date('Ymd_His') . ".sql";
    $command = "mysqldump --user=" . DB_USER . " --password=" . DB_PASS . " --host=" . DB_HOST . " " . DB_NAME . " certificates > $filename";
    // Try exec, if disabled fallback to SELECT INTO OUTFILE
    $output = [];
    $return_var = 0;
    exec($command, $output, $return_var);
    if ($return_var === 0 && file_exists($filename)) {
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        readfile($filename);
        unlink($filename);
        exit;
    } else {
        // Fallback: generate via PHP
        $backup_content = "-- LASUSTECH Certificate Backup\n";
        $result = $conn->query("SELECT * FROM certificates");
        while($row = $result->fetch_assoc()) {
            $backup_content .= "INSERT INTO certificates (cert_id, student_name, degree, graduation_year, file_hash, file_path, created_at, created_by) VALUES ('" . addslashes($row['cert_id']) . "', '" . addslashes($row['student_name']) . "', '" . addslashes($row['degree']) . "', " . $row['graduation_year'] . ", '" . $row['file_hash'] . "', '" . addslashes($row['file_path']) . "', '" . $row['created_at'] . "', '" . addslashes($row['created_by']) . "');\n";
        }
        header('Content-Type: text/plain');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $backup_content;
        exit;
    }
}

// Handle Change Password
if (isset($_POST['change_password'])) {
    $old = $_POST['old_password'];
    $new = $_POST['new_password'];
    $confirm = $_POST['confirm_password'];
    $stmt = $conn->prepare("SELECT password_hash FROM admins WHERE username = ?");
    $stmt->bind_param("s", $_SESSION['admin_username']);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (password_verify($old, $row['password_hash']) && $new === $confirm && strlen($new) >= 6) {
        $new_hash = password_hash($new, PASSWORD_DEFAULT);
        $update = $conn->prepare("UPDATE admins SET password_hash = ? WHERE username = ?");
        $update->bind_param("ss", $new_hash, $_SESSION['admin_username']);
        $update->execute();
        logAudit('CHANGE_PASSWORD', null, "Admin {$_SESSION['admin_username']} changed password");
        $pass_success = "Password changed successfully.";
    } else {
        $pass_error = "Invalid old password or new password does not match / too short.";
    }
}

// Determine which view to show
$action = $_GET['action'] ?? 'dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>LASUSTECH Admin Panel</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <nav class="navbar navbar-dark bg-dark">
        <div class="container-fluid">
            <span class="navbar-brand">LASUSTECH Certificate Admin</span>
            <div class="d-flex">
                <span class="text-white me-3">Welcome, <?= htmlspecialchars($_SESSION['admin_username']) ?></span>
                <a href="admin.php?action=logout" class="btn btn-outline-light btn-sm">Logout</a>
            </div>
        </div>
    </nav>
    <div class="container-fluid">
        <div class="row">
            <div class="col-md-2 bg-light p-3" style="min-height: 100vh;">
                <div class="nav flex-column nav-pills">
                    <a class="nav-link <?= $action == 'dashboard' ? 'active' : '' ?>" href="admin.php?action=dashboard">Dashboard</a>
                    <a class="nav-link <?= $action == 'add' ? 'active' : '' ?>" href="admin.php?action=add">Add Certificate</a>
                    <a class="nav-link <?= $action == 'manage' ? 'active' : '' ?>" href="admin.php?action=manage">Manage Certificates</a>
                    <a class="nav-link <?= $action == 'logs' ? 'active' : '' ?>" href="admin.php?action=logs">Audit Logs</a>
                    <a class="nav-link <?= $action == 'backup' ? 'active' : '' ?>" href="admin.php?action=backup">Backup DB</a>
                    <a class="nav-link <?= $action == 'password' ? 'active' : '' ?>" href="admin.php?action=password">Change Password</a>
                </div>
            </div>
            <div class="col-md-10 p-4">
                <?php if ($action == 'dashboard'): ?>
                    <h2>Admin Dashboard</h2>
                    <p>Welcome to the certificate management system. Use the sidebar to add, edit, or verify certificates.</p>
                    <div class="row mt-4">
                        <div class="col-md-4">
                            <div class="card text-white bg-primary mb-3">
                                <div class="card-body">
                                    <h5 class="card-title">Total Certificates</h5>
                                    <?php $res = $conn->query("SELECT COUNT(*) as cnt FROM certificates"); $cnt = $res->fetch_assoc()['cnt']; ?>
                                    <h2><?= $cnt ?></h2>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php elseif ($action == 'add'): ?>
                    <h2>Add New Certificate</h2>
                    <?php if (isset($add_success)) echo "<div class='alert alert-success'>$add_success</div>"; ?>
                    <?php if (!empty($errors)) foreach($errors as $e) echo "<div class='alert alert-danger'>$e</div>"; ?>
                    <form method="POST" enctype="multipart/form-data">
                        <div class="mb-3">
                            <label>Certificate ID (unique, e.g., LASU2024/ENG/001)</label>
                            <input type="text" name="cert_id" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label>Student Name</label>
                            <input type="text" name="student_name" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label>Degree</label>
                            <input type="text" name="degree" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label>Graduation Year</label>
                            <input type="number" name="graduation_year" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label>Certificate PDF</label>
                            <input type="file" name="pdf_file" class="form-control" accept=".pdf" required>
                        </div>
                        <button type="submit" name="add_certificate" class="btn btn-success">Add Certificate</button>
                    </form>
                <?php elseif ($action == 'manage'): ?>
                    <h2>Manage Certificates</h2>
                    <form method="GET" class="mb-3">
                        <input type="hidden" name="action" value="manage">
                        <div class="input-group">
                            <input type="text" name="search" class="form-control" placeholder="Search by ID, name, degree..." value="<?= htmlspecialchars($_GET['search'] ?? '') ?>">
                            <button type="submit" class="btn btn-primary">Search</button>
                        </div>
                    </form>
                    <table class="table table-bordered table-striped">
                        <thead>
                            <tr><th>ID</th><th>Name</th><th>Degree</th><th>Year</th><th>QR</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                            <?php
                            $search = $_GET['search'] ?? '';
                            $certs = getCertificates($search);
                            foreach ($certs as $c):
                            ?>
                            <tr>
                                <td><?= htmlspecialchars($c['cert_id']) ?></td>
                                <td><?= htmlspecialchars($c['student_name']) ?></td>
                                <td><?= htmlspecialchars($c['degree']) ?></td>
                                <td><?= $c['graduation_year'] ?></td>
                                <td><a href="qr_codes/<?= $c['cert_id'] ?>.png" target="_blank">View QR</a></td>
                                <td>
                                    <button class="btn btn-sm btn-primary" onclick="editCertificate('<?= htmlspecialchars($c['cert_id']) ?>', '<?= htmlspecialchars($c['student_name']) ?>', '<?= htmlspecialchars($c['degree']) ?>', <?= $c['graduation_year'] ?>)">Edit</button>
                                    <a href="admin.php?action=manage&delete=<?= urlencode($c['cert_id']) ?>" class="btn btn-sm btn-danger" onclick="return confirm('Delete this certificate?')">Delete</a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <!-- Edit Modal -->
                    <div class="modal fade" id="editModal" tabindex="-1">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <form method="POST">
                                    <div class="modal-header"><h5>Edit Certificate</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                                    <div class="modal-body">
                                        <input type="hidden" name="old_cert_id" id="old_cert_id">
                                        <div class="mb-2"><label>Certificate ID</label><input type="text" name="cert_id" id="edit_cert_id" class="form-control" required></div>
                                        <div class="mb-2"><label>Student Name</label><input type="text" name="student_name" id="edit_name" class="form-control" required></div>
                                        <div class="mb-2"><label>Degree</label><input type="text" name="degree" id="edit_degree" class="form-control" required></div>
                                        <div class="mb-2"><label>Graduation Year</label><input type="number" name="graduation_year" id="edit_year" class="form-control" required></div>
                                    </div>
                                    <div class="modal-footer"><button type="submit" name="edit_certificate" class="btn btn-primary">Save changes</button></div>
                                </form>
                            </div>
                        </div>
                    </div>
                    <script>
                        function editCertificate(id, name, degree, year) {
                            document.getElementById('old_cert_id').value = id;
                            document.getElementById('edit_cert_id').value = id;
                            document.getElementById('edit_name').value = name;
                            document.getElementById('edit_degree').value = degree;
                            document.getElementById('edit_year').value = year;
                            new bootstrap.Modal(document.getElementById('editModal')).show();
                        }
                    </script>
                <?php elseif ($action == 'logs'): ?>
                    <h2>Audit Logs</h2>
                    <table class="table table-sm table-bordered">
                        <thead><tr><th>Timestamp</th><th>Action</th><th>IP</th><th>Certificate ID</th><th>Result</th></tr></thead>
                        <tbody>
                            <?php
                            $logs = $conn->query("SELECT * FROM audit_logs ORDER BY timestamp DESC LIMIT 200");
                            while($log = $logs->fetch_assoc()):
                            ?>
                            <tr>
                                <td><?= $log['timestamp'] ?></td>
                                <td><?= $log['action_type'] ?></td>
                                <td><?= $log['user_ip'] ?></td>
                                <td><?= $log['certificate_id'] ?? '-' ?></td>
                                <td><?= htmlspecialchars(substr($log['result'], 0, 100)) ?></td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                <?php elseif ($action == 'backup'): ?>
                    <h2>Backup Database</h2>
                    <p>Click the button below to download an SQL backup of all certificates.</p>
                    <a href="admin.php?backup=1" class="btn btn-primary">Download Backup</a>
                <?php elseif ($action == 'password'): ?>
                    <h2>Change Password</h2>
                    <?php if (isset($pass_success)) echo "<div class='alert alert-success'>$pass_success</div>"; ?>
                    <?php if (isset($pass_error)) echo "<div class='alert alert-danger'>$pass_error</div>"; ?>
                    <form method="POST">
                        <div class="mb-3"><label>Old Password</label><input type="password" name="old_password" class="form-control" required></div>
                        <div class="mb-3"><label>New Password (min 6 chars)</label><input type="password" name="new_password" class="form-control" required></div>
                        <div class="mb-3"><label>Confirm New Password</label><input type="password" name="confirm_password" class="form-control" required></div>
                        <button type="submit" name="change_password" class="btn btn-warning">Change Password</button>
                    </form>
                <?php elseif ($action == 'login'): ?>
                    <div class="row justify-content-center mt-5">
                        <div class="col-md-4">
                            <div class="card">
                                <div class="card-header">Admin Login</div>
                                <div class="card-body">
                                    <?php if (isset($login_error)) echo "<div class='alert alert-danger'>$login_error</div>"; ?>
                                    <form method="POST">
                                        <div class="mb-3"><label>Username</label><input type="text" name="username" class="form-control" required></div>
                                        <div class="mb-3"><label>Password</label><input type="password" name="password" class="form-control" required></div>
                                        <button type="submit" name="login" class="btn btn-primary">Login</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>