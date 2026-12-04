-- Rollback Script for Migration 0099 (Re-locks Analytics V2 & V3 Feature Flags)
UPDATE settings SET setting_value = '0' WHERE setting_key IN ('analytics_v2_enabled', 'analytics_v3_actions_enabled');
