ALTER TABLE audit_log
  ADD INDEX ix_audit_actor_created (actor_id, created_at),
  ADD INDEX ix_audit_entity_created (entity_type, entity_id, created_at);
