-- Create database
CREATE DATABASE IF NOT EXISTS cert_system;
USE cert_system;

-- Table: certificates
CREATE TABLE certificates (
    cert_id VARCHAR(50) PRIMARY KEY,
    student_name VARCHAR(100) NOT NULL,
    degree VARCHAR(100) NOT NULL,
    graduation_year YEAR NOT NULL,
    file_hash CHAR(64) NOT NULL UNIQUE,
    file_path VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(50) NOT NULL
);

-- Table: admins
CREATE TABLE admins (
    admin_id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('registry', 'super_admin') DEFAULT 'registry',
    last_login TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Table: audit_logs
CREATE TABLE audit_logs (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    action_type VARCHAR(50) NOT NULL,
    user_ip VARCHAR(45) NOT NULL,
    certificate_id VARCHAR(50) DEFAULT NULL,
    result TEXT,
    FOREIGN KEY (certificate_id) REFERENCES certificates(cert_id) ON DELETE SET NULL
);

-- Insert default admin (password = 'admin123')
-- Hash generated using password_hash('admin123', PASSWORD_DEFAULT)
INSERT INTO admins (username, password_hash, role) 
VALUES ('admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'super_admin');