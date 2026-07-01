UPDATE settings SET setting_value='1' WHERE setting_key='mod_event_bus_enabled';
SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('mod_event_bus_enabled','mod_audit_chain_enabled');
