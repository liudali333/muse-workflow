CREATE TABLE users (
 id BIGINT PRIMARY KEY AUTO_INCREMENT,
 name VARCHAR(254) UNIQUE NOT NULL,
 hash VARCHAR(255) NOT NULL,
 admin BOOLEAN DEFAULT FALSE,
 balance BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE orders (
 id CHAR(32) PRIMARY KEY,
 owner BIGINT NOT NULL,
 amount INT NOT NULL,
 points INT NOT NULL,
 trade VARCHAR(80) UNIQUE,
 paid DATETIME,
 INDEX idx_orders_owner(owner, paid),
 INDEX idx_orders_paid(paid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE boards (
 id BIGINT PRIMARY KEY AUTO_INCREMENT,
 owner BIGINT NOT NULL,
 shared BOOLEAN NOT NULL,
 title VARCHAR(80) NOT NULL,
 graph JSON NOT NULL,
 version INT DEFAULT 1,
 INDEX idx_boards_owner(owner, id),
 INDEX idx_boards_shared(shared, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE muse_accounts (
 id BIGINT PRIMARY KEY AUTO_INCREMENT,
 owner_id BIGINT NOT NULL DEFAULT 0,
 name VARCHAR(64) UNIQUE NOT NULL,
 mode VARCHAR(16) NOT NULL DEFAULT 'muse_cookie',
 base_url VARCHAR(255) NOT NULL DEFAULT 'https://muse.ai',
 cookie TEXT,
 api_key VARCHAR(255) DEFAULT '',
 proxy VARCHAR(255) DEFAULT '',
 status VARCHAR(16) NOT NULL DEFAULT 'active',
 max_concurrency INT NOT NULL DEFAULT 1,
 active_jobs INT NOT NULL DEFAULT 0,
 fail_count INT NOT NULL DEFAULT 0,
 total_ok INT NOT NULL DEFAULT 0,
 total_fail INT NOT NULL DEFAULT 0,
 cooldown_until DATETIME NULL,
 last_used_at DATETIME NULL,
 last_check_at DATETIME NULL,
 last_error VARCHAR(500) DEFAULT '',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX(status, cooldown_until, active_jobs, last_used_at),
 INDEX idx_pool_owner(owner_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE jobs (
 id BIGINT PRIMARY KEY AUTO_INCREMENT,
 owner BIGINT NOT NULL,
 board BIGINT NOT NULL,
 token CHAR(36) NOT NULL,
 UNIQUE(owner, token),
 kind VARCHAR(8) NOT NULL,
 prompt TEXT NOT NULL,
 ratio VARCHAR(8) NOT NULL,
 duration TINYINT UNSIGNED NOT NULL DEFAULT 10,
 cost INT NOT NULL,
 state VARCHAR(16) DEFAULT 'queued',
 account_id BIGINT NULL,
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 poll_started_at DATETIME NULL,
 INDEX idx_jobs_poll(state, poll_started_at),
 remote VARCHAR(255) NULL,
 media TEXT NULL,
 local_media VARCHAR(120) NULL,
 asset_name VARCHAR(120) NOT NULL DEFAULT '',
 error VARCHAR(500) NULL,
 node VARCHAR(40),
 source_id BIGINT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX(state, updated, id),
 INDEX(board, owner),
 INDEX idx_jobs_owner_board_node(owner, board, node, state),
 INDEX(account_id, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE admin_credits (
 token CHAR(32) PRIMARY KEY,
 operator_id BIGINT NOT NULL,
 owner BIGINT NOT NULL,
 delta BIGINT NOT NULL,
 old_balance BIGINT NOT NULL,
 new_balance BIGINT NOT NULL,
 reason VARCHAR(255) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_admin_credits_owner(owner, created_at),
 INDEX idx_admin_credits_created(created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE muse_mail (
 id INT PRIMARY KEY,
 host VARCHAR(255) NOT NULL,
 port INT NOT NULL,
 security VARCHAR(12) NOT NULL,
 sender VARCHAR(254) NOT NULL,
 username VARCHAR(254) NOT NULL,
 secret TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE muse_codes (
 ticket VARCHAR(64) PRIMARY KEY,
 digest VARCHAR(255) NOT NULL,
 expires BIGINT NOT NULL,
 attempts INT NOT NULL,
 INDEX idx_muse_codes_expires(expires)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
