CREATE TABLE IF NOT EXISTS mail_state (
    id TINYINT UNSIGNED PRIMARY KEY,
    halted_at DATETIME(3) NULL,
    resumed_at DATETIME(3) NULL,
    resumed_after_id BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;

INSERT INTO mail_state (id) VALUES (1) ON DUPLICATE KEY UPDATE id=1;

CREATE TABLE IF NOT EXISTS mail_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    `function` ENUM('dispatch','transactional','broadcast') NOT NULL,
    category ENUM('transactional','internal','broadcast') NOT NULL,
    transport ENUM('none','smtp','postmark','eml') NOT NULL,
    stream VARCHAR(64),
    template VARCHAR(64) NOT NULL,
    ref_type VARCHAR(32),
    ref_id VARCHAR(64),
    recipient VARCHAR(254),
    recipient_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    dedupe_key CHAR(64) CHARACTER SET ascii NOT NULL,
    status ENUM('pending','accepted','failed','unknown','blocked','stored') NOT NULL,
    error_code VARCHAR(32),
    error_detail TEXT,
    provider_message_id VARCHAR(64),
    origin ENUM('web','cli') NOT NULL,
    origin_ip VARBINARY(16),
    origin_script VARCHAR(255),
    user_triggered TINYINT(1) NOT NULL,
    duration_ms INT UNSIGNED,
    resend_of BIGINT UNSIGNED,
    config_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    attempted TINYINT(1) GENERATED ALWAYS AS (status <> 'blocked') STORED,
    INDEX (recipient_hash,created_at),
    INDEX (template,ref_type,ref_id,status),
    INDEX (status,created_at),
    INDEX (origin_ip,created_at),
    INDEX (created_at),
    INDEX (dedupe_key,id),
    INDEX (dedupe_key,status,created_at),
    INDEX (error_code,updated_at),
    INDEX (attempted,created_at),
    INDEX (recipient_hash,attempted,created_at),
    INDEX (origin_ip,user_triggered,attempted,created_at),
    INDEX (ref_type,ref_id,id),
    INDEX (`function`,status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mail_alert (
    `function` ENUM('dispatch','transactional','broadcast') NOT NULL,
    error_code VARCHAR(32) NOT NULL,
    last_log_id BIGINT UNSIGNED NOT NULL,
    config_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY (`function`,error_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Reference-bound acceptance survives the retention period of the detailed history.
CREATE TABLE IF NOT EXISTS mail_receipt (
    dedupe_key CHAR(64) CHARACTER SET ascii PRIMARY KEY,
    recipient_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    last_log_id BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;
