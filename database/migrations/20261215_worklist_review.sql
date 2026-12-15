ALTER TABLE findings
    ADD COLUMN review_requested_at DATETIME NULL,
    ADD INDEX ix_findings_import_row (source_sheet, source_row_number),
    ADD INDEX ix_findings_review (status, review_requested_at);

ALTER TABLE inspection_events
    ADD INDEX ix_events_requirement_date (inspection_requirement_id, completed_on, id);
