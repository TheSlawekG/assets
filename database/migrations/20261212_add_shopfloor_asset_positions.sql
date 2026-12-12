CREATE TABLE asset_map_positions (
  asset_id BINARY(16) NOT NULL,
  x_percent DECIMAL(6,3) NOT NULL,
  y_percent DECIMAL(6,3) NOT NULL,
  created_by VARCHAR(128) NOT NULL,
  updated_by VARCHAR(128) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (asset_id),
  CONSTRAINT fk_asset_map_position_asset FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE,
  CONSTRAINT chk_asset_map_position_x CHECK (x_percent >= 0 AND x_percent <= 100),
  CONSTRAINT chk_asset_map_position_y CHECK (y_percent >= 0 AND y_percent <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
