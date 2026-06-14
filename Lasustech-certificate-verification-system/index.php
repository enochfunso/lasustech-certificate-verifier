<?php
require_once 'config.php';
require_once 'functions.php';

$result_message = '';
$result_type = ''; // success, error, warning

// Handle ID verification
if (isset($_GET['cert_id']) && !empty($_GET['cert_id'])) {
    $cert_id = trim($_GET['cert_id']);
    $stmt = $conn->prepare("SELECT student_name, degree, graduation_year FROM certificates WHERE cert_id = ?");
    $stmt->bind_param("s", $cert_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        $result_message = "<strong>✓ Authentic Certificate</strong><br>
                           Name: " . htmlspecialchars($row['student_name']) . "<br>
                           Degree: " . htmlspecialchars($row['degree']) . "<br>
                           Graduation Year: " . $row['graduation_year'];
        $result_type = 'success';
        logAudit('VERIFY_ID', $cert_id, 'Authentic');
    } else {
        $result_message = "✗ Certificate not found. Please contact LASUSTECH registry.";
        $result_type = 'error';
        logAudit('VERIFY_ID', $cert_id, 'Not found');
    }
    $stmt->close();
}

// Handle file upload verification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['cert_file'])) {
    $cert_id = trim($_POST['cert_id'] ?? '');
    if (empty($cert_id)) {
        $result_message = "Please enter the Certificate ID.";
        $result_type = 'error';
    } elseif ($_FILES['cert_file']['error'] !== UPLOAD_ERR_OK) {
        $result_message = "File upload failed. Error code: " . $_FILES['cert_file']['error'];
        $result_type = 'error';
    } else {
        $tmp_path = $_FILES['cert_file']['tmp_name'];
        $uploaded_hash = computeHash($tmp_path);
        
        $stmt = $conn->prepare("SELECT student_name, degree, graduation_year, file_hash FROM certificates WHERE cert_id = ?");
        $stmt->bind_param("s", $cert_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        
        if ($row) {
            if ($row['file_hash'] === $uploaded_hash) {
                $result_message = "<strong>✓ Document authentic – unaltered</strong><br>
                                   Name: " . htmlspecialchars($row['student_name']) . "<br>
                                   Degree: " . htmlspecialchars($row['degree']) . "<br>
                                   Graduation Year: " . $row['graduation_year'];
                $result_type = 'success';
                logAudit('VERIFY_UPLOAD', $cert_id, 'Hash match – authentic');
            } else {
                $result_message = "<strong>⚠ Warning – document does not match our records.</strong><br>
                                   The certificate with ID " . htmlspecialchars($cert_id) . " exists but the uploaded file has been altered or is a forgery.";
                $result_type = 'warning';
                logAudit('VERIFY_UPLOAD', $cert_id, 'Hash mismatch – forged/altered');
            }
        } else {
            $result_message = "✗ Certificate ID not found in our database.";
            $result_type = 'error';
            logAudit('VERIFY_UPLOAD', $cert_id, 'Certificate ID not found');
        }
        $stmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <title>LASUSTECH Certificate Verification System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f8f9fa; padding-bottom: 2rem; }
        .header { background: #800000; color: white; padding: 1.5rem 0; margin-bottom: 2rem; }
        .card { border-radius: 1rem; box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
        .result-box { margin-top: 1.5rem; padding: 1rem; border-radius: 0.5rem; }
        .success { background: #d4edda; color: #155724; border-left: 5px solid #28a745; }
        .error { background: #f8d7da; color: #721c24; border-left: 5px solid #dc3545; }
        .warning { background: #fff3cd; color: #856404; border-left: 5px solid #ffc107; }
        .nav-tabs .nav-link { font-weight: 500; }
        footer { text-align: center; margin-top: 3rem; color: #6c757d; }
    </style>
</head>
<body>
    <div class="header text-center">
        <h1>LASUSTECH Certificate Verification System</h1>
        <p class="mb-0">Official verification portal – Lagos State University of Science and Technology, Ikorodu</p>
    </div>
    <div class="container">
        <div class="card">
            <div class="card-body">
                <ul class="nav nav-tabs" id="verifyTab" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="id-tab" data-bs-toggle="tab" data-bs-target="#id-verify" type="button" role="tab">Verify by ID / QR</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="file-tab" data-bs-toggle="tab" data-bs-target="#file-verify" type="button" role="tab">Verify by Uploading PDF</button>
                    </li>
                </ul>
                <div class="tab-content mt-3">
                    <!-- Tab 1: ID verification -->
                    <div class="tab-pane fade show active" id="id-verify" role="tabpanel">
                        <form method="GET" action="index.php">
                            <div class="mb-3">
                                <label for="cert_id" class="form-label">Enter Certificate ID</label>
                                <input type="text" class="form-control" id="cert_id" name="cert_id" placeholder="e.g., LASU2024/ENG/001" required>
                                <div class="form-text">You can also scan the QR code on your certificate.</div>
                            </div>
                            <button type="submit" class="btn btn-primary">Verify Certificate</button>
                        </form>
                    </div>
                    <!-- Tab 2: File upload verification -->
                    <div class="tab-pane fade" id="file-verify" role="tabpanel">
                        <form method="POST" action="index.php" enctype="multipart/form-data">
                            <div class="mb-3">
                                <label for="cert_id_upload" class="form-label">Certificate ID</label>
                                <input type="text" class="form-control" id="cert_id_upload" name="cert_id" placeholder="e.g., LASU2024/ENG/001" required>
                            </div>
                            <div class="mb-3">
                                <label for="cert_file" class="form-label">Upload Certificate PDF</label>
                                <input type="file" class="form-control" id="cert_file" name="cert_file" accept=".pdf" required>
                            </div>
                            <button type="submit" class="btn btn-warning">Verify by File</button>
                        </form>
                    </div>
                </div>
                <?php if ($result_message): ?>
                <div class="result-box <?php echo $result_type; ?>">
                    <?php echo $result_message; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <footer>
            <small>© <?php echo date('Y'); ?> LASUSTECH. All certificates are cryptographically hashed for integrity.</small>
        </footer>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>