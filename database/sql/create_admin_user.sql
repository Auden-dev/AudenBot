-- Creación de usuario Superadmin por SQL en PostgreSQL
-- Ejecutar directamente en la consola SQL de PostgreSQL (Neon, Supabase, RDS o Cloud SQL).
-- Requiere la extensión pgcrypto (incluida en 001_initial_schema.sql).

INSERT INTO users (id, tenant_id, name, email, password_hash, global_role, status, permissions_json, created_at)
VALUES (
  'usr_superadmin_1',
  NULL,
  'Superadmin Plataforma',
  'superadmin@tu-dominio.com',
  crypt('REEMPLAZAR_CON_CONTRASEÑA_SEGURA', gen_salt('bf', 12)),
  'superadmin',
  'active',
  '{"manage_tenants":true,"manage_plans":true,"manage_licenses":true,"manage_global_ai":true,"view_analytics":true}'::jsonb,
  NOW()
)
ON CONFLICT (email) DO NOTHING;

-- Nota de seguridad y privacidad:
-- 1. El rol 'superadmin' gestiona clientes, planes, licencias y proveedores globales sin acceso a conversaciones privadas.
-- 2. Desde el panel Superadmin se crean las cuentas de clientes (tenants), usuarios 'client_admin' y sus suscripciones.
