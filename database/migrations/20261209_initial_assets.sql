CREATE TABLE assets (
  id BINARY(16) NOT NULL,
  legacy_register_record_id VARCHAR(128) NULL,
  old_plant_number VARCHAR(128) NULL,
  plant_number VARCHAR(128) NULL,
  serial_number VARCHAR(255) NULL,
  asset_group VARCHAR(128) NULL,
  description VARCHAR(500) NOT NULL,
  manufacturer VARCHAR(255) NULL,
  year_manufactured SMALLINT NULL,
  in_service TINYINT(1) NOT NULL DEFAULT 1,
  lifecycle_status ENUM('active','decommissioned') NOT NULL DEFAULT 'active',
  parent_asset_id BINARY(16) NULL,
  masterdata_machine_id BIGINT NULL,
  location_name VARCHAR(255) NULL,
  sub_location VARCHAR(255) NULL,
  grid_position VARCHAR(128) NULL,
  owner_name VARCHAR(255) NULL,
  responsible_employee_id BIGINT NULL,
  policy_number VARCHAR(128) NULL,
  notes TEXT NULL,
  comments TEXT NULL,
  source_sheet VARCHAR(128) NULL,
  source_row_number INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_by VARCHAR(128) NOT NULL,
  PRIMARY KEY (id),
  CONSTRAINT fk_assets_parent FOREIGN KEY (parent_asset_id) REFERENCES assets (id),
  INDEX ix_assets_plant_number (plant_number),
  INDEX ix_assets_serial_number (serial_number),
  INDEX ix_assets_group (asset_group),
  INDEX ix_assets_lifecycle (lifecycle_status),
  INDEX ix_assets_machine (masterdata_machine_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE asset_properties (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BINARY(16) NOT NULL,
  property_key VARCHAR(96) NOT NULL,
  property_value TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_asset_properties_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE,
  UNIQUE KEY uq_asset_property (asset_id, property_key),
  INDEX ix_asset_property_key (property_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inspection_requirements (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BINARY(16) NOT NULL,
  inspection_type VARCHAR(128) NOT NULL,
  interval_months SMALLINT UNSIGNED NULL,
  provider_name VARCHAR(255) NULL,
  last_completed_on DATE NULL,
  next_due_on DATE NULL,
  status_override ENUM('normal','out_of_service') NOT NULL DEFAULT 'normal',
  source_sheet VARCHAR(128) NULL,
  source_row_number INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_requirement_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE,
  UNIQUE KEY uq_asset_inspection_type (asset_id, inspection_type),
  INDEX ix_requirements_due (next_due_on),
  INDEX ix_requirements_type (inspection_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inspection_bookings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  inspection_requirement_id BIGINT UNSIGNED NOT NULL,
  booked_for DATE NOT NULL,
  service_type VARCHAR(128) NOT NULL,
  booking_status VARCHAR(64) NOT NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_booking_requirement FOREIGN KEY (inspection_requirement_id) REFERENCES inspection_requirements (id) ON DELETE CASCADE,
  INDEX ix_booking_date (booked_for),
  INDEX ix_booking_status (booking_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inspection_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  inspection_requirement_id BIGINT UNSIGNED NOT NULL,
  completed_on DATE NOT NULL,
  outcome VARCHAR(64) NOT NULL,
  report_reference VARCHAR(255) NULL,
  notes TEXT NULL,
  completed_by VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_event_requirement FOREIGN KEY (inspection_requirement_id) REFERENCES inspection_requirements (id) ON DELETE CASCADE,
  INDEX ix_event_completed (completed_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE findings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BINARY(16) NOT NULL,
  inspection_event_id BIGINT UNSIGNED NULL,
  legacy_defect_id VARCHAR(128) NULL,
  finding_type VARCHAR(64) NOT NULL,
  hse_priority VARCHAR(64) NULL,
  finding_text TEXT NOT NULL,
  observation_text TEXT NULL,
  recommendation_text TEXT NULL,
  report_reference VARCHAR(255) NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  action_owner_name VARCHAR(255) NULL,
  action_owner_employee_id BIGINT NULL,
  target_completion_on DATE NULL,
  actual_completion_on DATE NULL,
  action_progress VARCHAR(64) NULL,
  engineer_notes TEXT NULL,
  she_notes TEXT NULL,
  source_sheet VARCHAR(128) NULL,
  source_row_number INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_finding_asset FOREIGN KEY (asset_id) REFERENCES assets (id),
  CONSTRAINT fk_finding_event FOREIGN KEY (inspection_event_id) REFERENCES inspection_events (id) ON DELETE SET NULL,
  INDEX ix_findings_status_due (status, target_completion_on),
  INDEX ix_findings_asset (asset_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE documents (
  id BINARY(16) NOT NULL,
  asset_id BINARY(16) NULL,
  inspection_event_id BIGINT UNSIGNED NULL,
  finding_id BIGINT UNSIGNED NULL,
  original_filename VARCHAR(255) NOT NULL,
  storage_filename CHAR(36) NOT NULL,
  content_type VARCHAR(128) NOT NULL,
  byte_size INT UNSIGNED NOT NULL,
  uploaded_by VARCHAR(128) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_document_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE,
  CONSTRAINT fk_document_event FOREIGN KEY (inspection_event_id) REFERENCES inspection_events (id) ON DELETE CASCADE,
  CONSTRAINT fk_document_finding FOREIGN KEY (finding_id) REFERENCES findings (id) ON DELETE CASCADE,
  INDEX ix_documents_asset (asset_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_id VARCHAR(128) NOT NULL,
  action VARCHAR(96) NOT NULL,
  entity_type VARCHAR(64) NOT NULL,
  entity_id VARCHAR(128) NOT NULL,
  details JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  INDEX ix_audit_entity (entity_type, entity_id),
  INDEX ix_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notification_outbox (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  delivery_key CHAR(64) NOT NULL,
  event_type VARCHAR(64) NOT NULL,
  recipient_employee_id BIGINT NULL,
  payload JSON NOT NULL,
  next_attempt_at DATETIME NOT NULL,
  delivered_at DATETIME NULL,
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_outbox_delivery_key (delivery_key),
  INDEX ix_outbox_pending (delivered_at, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
