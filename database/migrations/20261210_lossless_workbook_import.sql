CREATE TABLE workbook_import_batches (
  id CHAR(36) NOT NULL,
  source_filename VARCHAR(255) NOT NULL,
  source_sha256 CHAR(64) NOT NULL,
  importer_version VARCHAR(32) NOT NULL,
  manifest JSON NOT NULL,
  applied_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_workbook_import_sha256 (source_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE workbook_import_source_rows (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id CHAR(36) NOT NULL,
  source_sheet VARCHAR(128) NOT NULL,
  source_row_number INT UNSIGNED NOT NULL,
  headers JSON NOT NULL,
  cells JSON NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_import_source_rows_batch FOREIGN KEY (batch_id) REFERENCES workbook_import_batches (id) ON DELETE CASCADE,
  UNIQUE KEY uq_import_source_row (batch_id, source_sheet, source_row_number),
  INDEX ix_import_source_sheet (source_sheet, source_row_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE workbook_import_exceptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id CHAR(36) NOT NULL,
  exception_type VARCHAR(64) NOT NULL,
  source_sheet VARCHAR(128) NOT NULL,
  source_row_number INT UNSIGNED NOT NULL,
  source_identifier VARCHAR(255) NULL,
  details JSON NOT NULL,
  resolved_at DATETIME NULL,
  resolved_by VARCHAR(128) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_import_exceptions_batch FOREIGN KEY (batch_id) REFERENCES workbook_import_batches (id) ON DELETE CASCADE,
  UNIQUE KEY uq_import_exception (batch_id, exception_type, source_sheet, source_row_number),
  INDEX ix_import_exceptions_unresolved (resolved_at, exception_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE findings MODIFY asset_id BINARY(16) NULL;
