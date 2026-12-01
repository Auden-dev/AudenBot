-- NexoBot Multi-Tenant SaaS · Migración PostgreSQL 16 + pgvector
-- Ejecutar en PostgreSQL externo (Neon, Supabase, AWS RDS, Google Cloud SQL) con soporte pgvector

CREATE EXTENSION IF NOT EXISTS vector;
CREATE EXTENSION IF NOT EXISTS pgcrypto;

-- 1. Clientes / Organizaciones (Tenants)
CREATE TABLE IF NOT EXISTS tenants (
  id VARCHAR(64) PRIMARY KEY,
  name VARCHAR(140) NOT NULL,
  slug VARCHAR(90) NOT NULL UNIQUE,
  contact_email VARCHAR(180) NOT NULL DEFAULT '',
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  notes TEXT NOT NULL DEFAULT '',
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_tenants_status ON tenants(status);

-- 2. Planes SaaS configurables por Superadmin
CREATE TABLE IF NOT EXISTS plans (
  id VARCHAR(64) PRIMARY KEY,
  code VARCHAR(64) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  duration_days INT NOT NULL DEFAULT 30,
  price_monthly_usd NUMERIC(10,2) NOT NULL DEFAULT 0,
  max_projects INT NOT NULL DEFAULT 1,
  max_chatbots INT NOT NULL DEFAULT 1,
  max_messages_per_period INT NOT NULL DEFAULT 1000,
  max_ai_tokens_per_period INT NOT NULL DEFAULT 100000,
  max_knowledge_docs INT NOT NULL DEFAULT 10,
  ai_mode VARCHAR(24) NOT NULL DEFAULT 'byok',
  allowed_ai_providers JSONB NOT NULL DEFAULT '["gemini","openai","anthropic","ollama"]'::jsonb,
  allowed_ai_models JSONB NOT NULL DEFAULT '[]'::jsonb,
  features_json JSONB NOT NULL DEFAULT '{"custom_branding":true,"knowledge_rag":true,"integrations":true,"webhooks":true,"flows":true,"business_hours":true,"handoff":true}'::jsonb,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- 3. Suscripciones / Licencias por cliente (con snapshot de límites y caché invalidable)
CREATE TABLE IF NOT EXISTS subscriptions (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  plan_id VARCHAR(64) NOT NULL REFERENCES plans(id),
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  starts_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  expires_at TIMESTAMPTZ,
  trial_ends_at TIMESTAMPTZ,
  limits_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  features_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  ai_mode VARCHAR(24) NOT NULL DEFAULT 'byok',
  allowed_ai_providers JSONB NOT NULL DEFAULT '[]'::jsonb,
  allowed_ai_models JSONB NOT NULL DEFAULT '[]'::jsonb,
  renewal_terms VARCHAR(120) NOT NULL DEFAULT 'Mensual',
  auto_renew BOOLEAN NOT NULL DEFAULT FALSE,
  last_validated_at TIMESTAMPTZ,
  validation_cache_until TIMESTAMPTZ,
  cache_invalidated_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_subscriptions_tenant_status ON subscriptions(tenant_id, status, expires_at);

-- 4. Usuarios (Superadmin sin tenant_id, Clientes con tenant_id obligatorio)
CREATE TABLE IF NOT EXISTS users (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(180) NOT NULL UNIQUE,
  password_hash TEXT NOT NULL DEFAULT '',
  global_role VARCHAR(32) NOT NULL DEFAULT 'client_admin',
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  permissions_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_users_tenant ON users(tenant_id, global_role);

-- 5. Auditoría de licencias, cambios de plan, suspensiones y renovaciones
CREATE TABLE IF NOT EXISTS subscription_audit_logs (
  id VARCHAR(64) PRIMARY KEY,
  subscription_id VARCHAR(64) NOT NULL REFERENCES subscriptions(id) ON DELETE CASCADE,
  tenant_id VARCHAR(64) NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  actor_user_id VARCHAR(64) REFERENCES users(id) ON DELETE SET NULL,
  action VARCHAR(64) NOT NULL,
  previous_state_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  new_state_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  reason TEXT NOT NULL DEFAULT '',
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_sub_audit_tenant ON subscription_audit_logs(tenant_id, created_at DESC);

-- 6. Proveedores globales de IA administrados por Superadmin
CREATE TABLE IF NOT EXISTS global_ai_providers (
  provider VARCHAR(32) PRIMARY KEY,
  display_name VARCHAR(80) NOT NULL,
  is_enabled BOOLEAN NOT NULL DEFAULT TRUE,
  encrypted_api_key TEXT,
  api_key_hint VARCHAR(32) NOT NULL DEFAULT '',
  default_model VARCHAR(80) NOT NULL DEFAULT '',
  available_models JSONB NOT NULL DEFAULT '[]'::jsonb,
  max_tokens_limit INT NOT NULL DEFAULT 2048,
  allowed_plan_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
  last_error TEXT,
  last_checked_at TIMESTAMPTZ,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- 7. Sesiones de autenticación en PostgreSQL
CREATE TABLE IF NOT EXISTS auth_sessions (
  token_hash VARCHAR(128) PRIMARY KEY,
  user_id VARCHAR(64) NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  expires_at TIMESTAMPTZ NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_auth_sessions_exp ON auth_sessions(expires_at);

-- 8. Proyectos / Negocios por cliente
CREATE TABLE IF NOT EXISTS projects (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  slug VARCHAR(80) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  industry VARCHAR(80) NOT NULL DEFAULT 'General',
  logo_url TEXT NOT NULL DEFAULT '',
  authorized_domains JSONB NOT NULL DEFAULT '["localhost","127.0.0.1"]'::jsonb,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_projects_tenant ON projects(tenant_id);

-- 9. Permisos por proyecto dentro de un cliente
CREATE TABLE IF NOT EXISTS project_users (
  id VARCHAR(64) PRIMARY KEY,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  user_id VARCHAR(64) NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  role VARCHAR(32) NOT NULL DEFAULT 'client_admin',
  assigned_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (project_id, user_id)
);
CREATE INDEX IF NOT EXISTS idx_project_users_user ON project_users(user_id);

-- 10. Chatbots por proyecto y cliente
CREATE TABLE IF NOT EXISTS chatbots (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  slug VARCHAR(80) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  subtitle VARCHAR(120) NOT NULL DEFAULT 'En línea',
  description TEXT NOT NULL DEFAULT '',
  welcome_message TEXT NOT NULL,
  placeholder_text VARCHAR(160) NOT NULL DEFAULT 'Escribe tu consulta...',
  fallback_message TEXT NOT NULL DEFAULT '',
  off_hours_message TEXT NOT NULL DEFAULT '',
  maintenance_message TEXT NOT NULL DEFAULT 'El asistente se encuentra en mantenimiento temporal. Intenta nuevamente en unos minutos.',
  primary_color VARCHAR(16) NOT NULL DEFAULT '#2563EB',
  accent_color VARCHAR(16) NOT NULL DEFAULT '#0F172A',
  box_bg_color VARCHAR(16) NOT NULL DEFAULT '#F8FAFC',
  panel_bg_color VARCHAR(16) NOT NULL DEFAULT '#FFFFFF',
  bot_bubble_color VARCHAR(16) NOT NULL DEFAULT '#FFFFFF',
  bot_text_color VARCHAR(16) NOT NULL DEFAULT '#0F172A',
  user_text_color VARCHAR(16) NOT NULL DEFAULT '#FFFFFF',
  font_family VARCHAR(64) NOT NULL DEFAULT 'DM Sans',
  border_radius VARCHAR(16) NOT NULL DEFAULT 'rounded',
  launcher_position VARCHAR(16) NOT NULL DEFAULT 'right',
  logo_url TEXT NOT NULL DEFAULT '',
  personality TEXT NOT NULL DEFAULT '',
  system_prompt TEXT NOT NULL DEFAULT '',
  ai_enabled BOOLEAN NOT NULL DEFAULT TRUE,
  ai_provider VARCHAR(32) NOT NULL DEFAULT 'gemini',
  ai_model VARCHAR(80) NOT NULL DEFAULT 'gemini-4-hydrogen',
  ai_billing_preference VARCHAR(24) NOT NULL DEFAULT 'auto',
  temperature NUMERIC(3,2) NOT NULL DEFAULT 0.40,
  max_tokens INT NOT NULL DEFAULT 800,
  logic_threshold NUMERIC(3,2) NOT NULL DEFAULT 0.45,
  rag_top_k SMALLINT NOT NULL DEFAULT 3,
  max_history_messages SMALLINT NOT NULL DEFAULT 6,
  rate_limit_per_minute SMALLINT NOT NULL DEFAULT 30,
  business_hours_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  handoff_contact_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  quick_buttons_json JSONB NOT NULL DEFAULT '[]'::jsonb,
  status VARCHAR(24) NOT NULL DEFAULT 'active',
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_chatbots_project ON chatbots(project_id);
CREATE INDEX IF NOT EXISTS idx_chatbots_tenant ON chatbots(tenant_id);

-- 11. Reglas de negocio, flujos e intenciones programadas
CREATE TABLE IF NOT EXISTS intents (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id VARCHAR(64) NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  code VARCHAR(80) NOT NULL,
  name VARCHAR(120) NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  keywords JSONB NOT NULL DEFAULT '[]'::jsonb,
  synonyms JSONB NOT NULL DEFAULT '[]'::jsonb,
  conditions_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  action_type VARCHAR(32) NOT NULL DEFAULT 'reply',
  action_payload_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  min_confidence NUMERIC(3,2) NOT NULL DEFAULT 0.45,
  priority INT NOT NULL DEFAULT 5,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE (chatbot_id, code)
);
CREATE INDEX IF NOT EXISTS idx_intents_scope ON intents(project_id, chatbot_id, is_active);

-- 12. Respuestas predefinidas y datos estructurados
CREATE TABLE IF NOT EXISTS responses (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id VARCHAR(64) NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  intent_id VARCHAR(64) NOT NULL REFERENCES intents(id) ON DELETE CASCADE,
  title VARCHAR(120) NOT NULL,
  template_text TEXT NOT NULL,
  structured_data JSONB NOT NULL DEFAULT '{}'::jsonb,
  follow_up_suggestions JSONB NOT NULL DEFAULT '[]'::jsonb,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- 13. Documentos de conocimiento (RAG)
CREATE TABLE IF NOT EXISTS knowledge_documents (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id VARCHAR(64) NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  title VARCHAR(180) NOT NULL,
  category VARCHAR(40) NOT NULL DEFAULT 'service',
  content TEXT NOT NULL,
  chunk_count INT NOT NULL DEFAULT 0,
  has_embeddings BOOLEAN NOT NULL DEFAULT FALSE,
  embedding_model VARCHAR(80) NOT NULL DEFAULT 'búsqueda léxica activa',
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_kdocs_scope ON knowledge_documents(project_id, chatbot_id);

-- 14. Fragmentos y vectores (pgvector 768 dimensiones + índice HNSW)
CREATE TABLE IF NOT EXISTS knowledge_chunks (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  document_id VARCHAR(64) NOT NULL REFERENCES knowledge_documents(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id VARCHAR(64) NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  chunk_index INT NOT NULL,
  content TEXT NOT NULL,
  token_estimate INT NOT NULL DEFAULT 0,
  embedding VECTOR(768),
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_kchunks_scope ON knowledge_chunks(project_id, chatbot_id);
CREATE INDEX IF NOT EXISTS idx_kchunks_hnsw ON knowledge_chunks USING hnsw (embedding vector_cosine_ops);

-- 15. Conversaciones (acceso exclusivo del cliente propietario)
CREATE TABLE IF NOT EXISTS conversations (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id VARCHAR(64) NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  visitor_id VARCHAR(100) NOT NULL,
  visitor_origin TEXT NOT NULL DEFAULT '',
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  detected_intent VARCHAR(80),
  summary TEXT NOT NULL DEFAULT '',
  message_count INT NOT NULL DEFAULT 0,
  resolved_by_logic_count INT NOT NULL DEFAULT 0,
  resolved_by_ai_count INT NOT NULL DEFAULT 0,
  needs_attention BOOLEAN NOT NULL DEFAULT FALSE,
  started_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  last_message_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_conversations_scope ON conversations(project_id, chatbot_id, last_message_at DESC);

-- 16. Historial de mensajes (acceso exclusivo del cliente propietario)
CREATE TABLE IF NOT EXISTS messages (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  conversation_id VARCHAR(64) NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id VARCHAR(64) NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  sender VARCHAR(32) NOT NULL,
  content TEXT NOT NULL,
  intent_code VARCHAR(80),
  confidence NUMERIC(4,2),
  rag_chunk_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
  tokens_used INT NOT NULL DEFAULT 0,
  latency_ms INT NOT NULL DEFAULT 0,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_messages_conv ON messages(conversation_id, created_at ASC);

-- 17. Integraciones y credenciales BYOK cifradas por proyecto
CREATE TABLE IF NOT EXISTS integrations (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL UNIQUE REFERENCES projects(id) ON DELETE CASCADE,
  provider VARCHAR(32) NOT NULL DEFAULT 'gemini',
  ai_billing_mode VARCHAR(24) NOT NULL DEFAULT 'auto',
  temperature NUMERIC(3,2) NOT NULL DEFAULT 0.40,
  max_tokens INT NOT NULL DEFAULT 800,
  encrypted_api_key TEXT,
  api_key_hint VARCHAR(32) NOT NULL DEFAULT '',
  webhook_url TEXT NOT NULL DEFAULT '',
  webhook_enabled BOOLEAN NOT NULL DEFAULT FALSE,
  webhook_events JSONB NOT NULL DEFAULT '[]'::jsonb,
  encrypted_webhook_secret TEXT,
  sse_enabled BOOLEAN NOT NULL DEFAULT TRUE,
  cache_faq_enabled BOOLEAN NOT NULL DEFAULT TRUE,
  last_validated_at TIMESTAMPTZ,
  last_error TEXT,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- 18. Caché de preguntas frecuentes
CREATE TABLE IF NOT EXISTS faq_cache (
  cache_key VARCHAR(255) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id VARCHAR(64) NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  response_text TEXT NOT NULL,
  intent_code VARCHAR(80),
  suggestions JSONB NOT NULL DEFAULT '[]'::jsonb,
  expires_at TIMESTAMPTZ NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_faq_cache_exp ON faq_cache(expires_at);

-- 19. Control de frecuencia
CREATE TABLE IF NOT EXISTS rate_limits (
  bucket_key VARCHAR(180) PRIMARY KEY,
  window_start BIGINT NOT NULL,
  request_count INT NOT NULL DEFAULT 0,
  expires_at BIGINT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_rate_limits_exp ON rate_limits(expires_at);

-- 20. Logs agregables de consumo (sin contenido de mensajes)
CREATE TABLE IF NOT EXISTS usage_logs (
  id VARCHAR(64) PRIMARY KEY,
  tenant_id VARCHAR(64) REFERENCES tenants(id) ON DELETE CASCADE,
  project_id VARCHAR(64) NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id VARCHAR(64) NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  conversation_id VARCHAR(64) REFERENCES conversations(id) ON DELETE SET NULL,
  engine VARCHAR(24) NOT NULL,
  billing_mode VARCHAR(24) NOT NULL DEFAULT 'none',
  provider VARCHAR(32) NOT NULL,
  model VARCHAR(80) NOT NULL,
  prompt_tokens INT NOT NULL DEFAULT 0,
  completion_tokens INT NOT NULL DEFAULT 0,
  total_tokens INT NOT NULL DEFAULT 0,
  estimated_cost_usd NUMERIC(12,6) NOT NULL DEFAULT 0,
  reported_cost_usd NUMERIC(12,6),
  latency_ms INT NOT NULL DEFAULT 0,
  status VARCHAR(24) NOT NULL DEFAULT 'ok',
  error_message TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_usage_scope ON usage_logs(project_id, chatbot_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_usage_tenant ON usage_logs(tenant_id, created_at DESC);
