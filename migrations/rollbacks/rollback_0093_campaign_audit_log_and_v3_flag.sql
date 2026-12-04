-- Rollback Script for Migration 0093 (Campaign Audit Log & Analytics V3 Actions Flag)
-- Safe additive rollback: does not affect campaign_audit_logs, campaigns_broadcast, or queue tables.

DELETE FROM settings WHERE setting_key = 'analytics_v3_actions_enabled';

DROP TABLE IF EXISTS campaign_audit_log;
