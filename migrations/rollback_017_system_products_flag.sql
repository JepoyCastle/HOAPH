-- Rollback Migration 017: Remove is_system flag from products_services
DROP INDEX idx_ps_is_system ON products_services;
ALTER TABLE products_services DROP COLUMN is_system;
