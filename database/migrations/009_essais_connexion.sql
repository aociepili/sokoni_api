USE duka_app_bd;

-- Essais de connexion récents. Le nom est haché : on y tape parfois son mot de passe par erreur
CREATE TABLE login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username_hash CHAR(64) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    attempted_at DATETIME NOT NULL,

    INDEX idx_login_attempts_ip (ip_address, attempted_at),
    INDEX idx_login_attempts_date (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
