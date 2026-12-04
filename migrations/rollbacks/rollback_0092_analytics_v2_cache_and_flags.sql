-- Rollback Script for Migration 0092 (Analytics V2 Cache & Feature Flags)
-- Execute only if rolling back Analytics V2 database additions.
-- Does not affect campaigns_broadcast, campaign_email_queue, campaign_recipients, or campaign_email_events.

DELETE FROM settings WHERE setting_key IN ('analytics_v2_enabled', 'auto_suppress_bounces_complaints');

DROP TABLE IF EXISTS analytics_cache;
