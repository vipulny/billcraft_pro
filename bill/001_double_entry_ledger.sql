-- MySQL 8.0+ / InnoDB. Also created idempotently by LedgerService::ensureSchema().
CREATE TABLE IF NOT EXISTS bc_chart_of_accounts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 financial_year VARCHAR(10) NOT NULL,
 code VARCHAR(32) NOT NULL,
 name VARCHAR(160) NOT NULL,
 account_group VARCHAR(80) NOT NULL,
 nature ENUM('ASSET','LIABILITY','EQUITY','INCOME','EXPENSE') NOT NULL,
 parent_id BIGINT UNSIGNED NULL,
 is_system TINYINT(1) NOT NULL DEFAULT 0,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_bc_coa_fy_code(financial_year,code),
 KEY ix_bc_coa_fy_nature(financial_year,nature),
 CONSTRAINT fk_bc_coa_parent FOREIGN KEY(parent_id) REFERENCES bc_chart_of_accounts(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS bc_journal_entries (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 financial_year VARCHAR(10) NOT NULL,
 voucher_no VARCHAR(64) NOT NULL,
 entry_date DATE NOT NULL,
 narration VARCHAR(500) NOT NULL,
 source_type VARCHAR(48) NULL,
 source_id VARCHAR(96) NULL,
 status ENUM('POSTED','REVERSED') NOT NULL DEFAULT 'POSTED',
 reverses_entry_id BIGINT UNSIGNED NULL,
 created_by VARCHAR(190) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_bc_journal_fy_voucher(financial_year,voucher_no),
 KEY ix_bc_journal_date(financial_year,entry_date),
 KEY ix_bc_journal_source(financial_year,source_type,source_id),
 CONSTRAINT fk_bc_journal_reversal FOREIGN KEY(reverses_entry_id) REFERENCES bc_journal_entries(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS bc_journal_lines (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 journal_entry_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NOT NULL,
 line_narration VARCHAR(255) NULL,
 debit DECIMAL(15,2) NOT NULL DEFAULT 0.00,
 credit DECIMAL(15,2) NOT NULL DEFAULT 0.00,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY ix_bc_jline_account(account_id,journal_entry_id),
 CONSTRAINT fk_bc_jline_entry FOREIGN KEY(journal_entry_id) REFERENCES bc_journal_entries(id) ON DELETE RESTRICT,
 CONSTRAINT fk_bc_jline_account FOREIGN KEY(account_id) REFERENCES bc_chart_of_accounts(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS bc_accounting_period_locks (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 financial_year VARCHAR(10) NOT NULL,
 locked_through DATE NOT NULL,
 locked_by VARCHAR(190) NULL,
 reason VARCHAR(255) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_bc_period_lock_fy(financial_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bc_audit_chain (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 financial_year VARCHAR(10) NOT NULL,
 event_type VARCHAR(48) NOT NULL,
 entity_type VARCHAR(48) NOT NULL,
 entity_id VARCHAR(96) NOT NULL,
 payload_json LONGTEXT NOT NULL,
 previous_hash CHAR(64) NULL,
 event_hash CHAR(64) NOT NULL,
 actor VARCHAR(190) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_bc_audit_hash(event_hash),
 KEY ix_bc_audit_entity(financial_year,entity_type,entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
