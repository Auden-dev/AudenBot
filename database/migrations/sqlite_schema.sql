-- Esquema equivalente para SQLite PDO (vista previa local y pruebas unitarias)
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS tenants (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  slug TEXT NOT NULL UNIQUE,
  contact_email TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT 'active',
  notes TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS plans (
  id TEXT PRIMARY KEY,
  code TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  is_active INTEGER NOT NULL DEFAULT 1,
  duration_days INTEGER NOT NULL DEFAULT 30,
  price_monthly_usd REAL NOT NULL DEFAULT 0,
  max_projects INTEGER NOT NULL DEFAULT 1,
  max_chatbots INTEGER NOT NULL DEFAULT 1,
  max_messages_per_period INTEGER NOT NULL DEFAULT 1000,
  max_ai_tokens_per_period INTEGER NOT NULL DEFAULT 100000,
  max_knowledge_docs INTEGER NOT NULL DEFAULT 10,
  ai_mode TEXT NOT NULL DEFAULT 'byok',
  allowed_ai_providers TEXT NOT NULL DEFAULT '["gemini","openai","anthropic","ollama"]',
  allowed_ai_models TEXT NOT NULL DEFAULT '[]',
  features_json TEXT NOT NULL DEFAULT '{"custom_branding":true,"knowledge_rag":true,"integrations":true,"webhooks":true,"flows":true,"business_hours":true,"handoff":true}',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS subscriptions (
  id TEXT PRIMARY KEY,
  tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  plan_id TEXT NOT NULL REFERENCES plans(id),
  status TEXT NOT NULL DEFAULT 'active',
  starts_at TEXT NOT NULL,
  expires_at TEXT,
  trial_ends_at TEXT,
  limits_json TEXT NOT NULL DEFAULT '{}',
  features_json TEXT NOT NULL DEFAULT '{}',
  ai_mode TEXT NOT NULL DEFAULT 'byok',
  allowed_ai_providers TEXT NOT NULL DEFAULT '[]',
  allowed_ai_models TEXT NOT NULL DEFAULT '[]',
  renewal_terms TEXT NOT NULL DEFAULT 'Mensual',
  auto_renew INTEGER NOT NULL DEFAULT 0,
  last_validated_at TEXT,
  validation_cache_until TEXT,
  cache_invalidated_at TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS users (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  name TEXT NOT NULL,
  email TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL DEFAULT '',
  global_role TEXT NOT NULL DEFAULT 'client_admin',
  status TEXT NOT NULL DEFAULT 'active',
  permissions_json TEXT NOT NULL DEFAULT '{}',
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS subscription_audit_logs (
  id TEXT PRIMARY KEY,
  subscription_id TEXT NOT NULL REFERENCES subscriptions(id) ON DELETE CASCADE,
  tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  actor_user_id TEXT REFERENCES users(id) ON DELETE SET NULL,
  action TEXT NOT NULL,
  previous_state_json TEXT NOT NULL DEFAULT '{}',
  new_state_json TEXT NOT NULL DEFAULT '{}',
  reason TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS global_ai_providers (
  provider TEXT PRIMARY KEY,
  display_name TEXT NOT NULL,
  is_enabled INTEGER NOT NULL DEFAULT 1,
  encrypted_api_key TEXT,
  api_key_hint TEXT NOT NULL DEFAULT '',
  default_model TEXT NOT NULL DEFAULT '',
  available_models TEXT NOT NULL DEFAULT '[]',
  max_tokens_limit INTEGER NOT NULL DEFAULT 2048,
  allowed_plan_ids TEXT NOT NULL DEFAULT '[]',
  last_error TEXT,
  last_checked_at TEXT,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS auth_sessions (
  token_hash TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  expires_at TEXT NOT NULL,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS projects (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  slug TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  industry TEXT NOT NULL DEFAULT 'General',
  logo_url TEXT NOT NULL DEFAULT '',
  authorized_domains TEXT NOT NULL DEFAULT '["localhost","127.0.0.1"]',
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS project_users (
  id TEXT PRIMARY KEY,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  role TEXT NOT NULL DEFAULT 'client_admin',
  assigned_at TEXT NOT NULL,
  UNIQUE (project_id, user_id)
);

CREATE TABLE IF NOT EXISTS chatbots (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  slug TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL,
  subtitle TEXT NOT NULL DEFAULT 'En línea',
  description TEXT NOT NULL DEFAULT '',
  welcome_message TEXT NOT NULL,
  placeholder_text TEXT NOT NULL DEFAULT 'Escribe tu consulta...',
  fallback_message TEXT NOT NULL DEFAULT '',
  off_hours_message TEXT NOT NULL DEFAULT '',
  maintenance_message TEXT NOT NULL DEFAULT 'El asistente se encuentra en mantenimiento temporal. Intenta nuevamente en unos minutos.',
  primary_color TEXT NOT NULL DEFAULT '#2563EB',
  accent_color TEXT NOT NULL DEFAULT '#0F172A',
  box_bg_color TEXT NOT NULL DEFAULT '#F8FAFC',
  panel_bg_color TEXT NOT NULL DEFAULT '#FFFFFF',
  bot_bubble_color TEXT NOT NULL DEFAULT '#FFFFFF',
  bot_text_color TEXT NOT NULL DEFAULT '#0F172A',
  user_text_color TEXT NOT NULL DEFAULT '#FFFFFF',
  font_family TEXT NOT NULL DEFAULT 'DM Sans',
  border_radius TEXT NOT NULL DEFAULT 'rounded',
  launcher_position TEXT NOT NULL DEFAULT 'right',
  logo_url TEXT NOT NULL DEFAULT '',
  personality TEXT NOT NULL DEFAULT '',
  system_prompt TEXT NOT NULL DEFAULT '',
  ai_enabled INTEGER NOT NULL DEFAULT 1,
  ai_provider TEXT NOT NULL DEFAULT 'gemini',
  ai_model TEXT NOT NULL DEFAULT 'gemini-4-hydrogen',
  ai_billing_preference TEXT NOT NULL DEFAULT 'auto',
  temperature REAL NOT NULL DEFAULT 0.40,
  max_tokens INTEGER NOT NULL DEFAULT 800,
  logic_threshold REAL NOT NULL DEFAULT 0.45,
  rag_top_k INTEGER NOT NULL DEFAULT 3,
  max_history_messages INTEGER NOT NULL DEFAULT 6,
  rate_limit_per_minute INTEGER NOT NULL DEFAULT 30,
  business_hours_json TEXT NOT NULL DEFAULT '{}',
  handoff_contact_json TEXT NOT NULL DEFAULT '{}',
  quick_buttons_json TEXT NOT NULL DEFAULT '[]',
  status TEXT NOT NULL DEFAULT 'active',
  is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS intents (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id TEXT NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  code TEXT NOT NULL,
  name TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  keywords TEXT NOT NULL DEFAULT '[]',
  synonyms TEXT NOT NULL DEFAULT '[]',
  conditions_json TEXT NOT NULL DEFAULT '{}',
  action_type TEXT NOT NULL DEFAULT 'reply',
  action_payload_json TEXT NOT NULL DEFAULT '{}',
  min_confidence REAL NOT NULL DEFAULT 0.45,
  priority INTEGER NOT NULL DEFAULT 5,
  is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL,
  UNIQUE (chatbot_id, code)
);

CREATE TABLE IF NOT EXISTS responses (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id TEXT NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  intent_id TEXT NOT NULL REFERENCES intents(id) ON DELETE CASCADE,
  title TEXT NOT NULL,
  template_text TEXT NOT NULL,
  structured_data TEXT NOT NULL DEFAULT '{}',
  follow_up_suggestions TEXT NOT NULL DEFAULT '[]',
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS knowledge_documents (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id TEXT NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  title TEXT NOT NULL,
  category TEXT NOT NULL DEFAULT 'service',
  content TEXT NOT NULL,
  chunk_count INTEGER NOT NULL DEFAULT 0,
  has_embeddings INTEGER NOT NULL DEFAULT 0,
  embedding_model TEXT NOT NULL DEFAULT 'búsqueda léxica activa',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS knowledge_chunks (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  document_id TEXT NOT NULL REFERENCES knowledge_documents(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id TEXT NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  chunk_index INTEGER NOT NULL,
  content TEXT NOT NULL,
  token_estimate INTEGER NOT NULL DEFAULT 0,
  embedding TEXT,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS conversations (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id TEXT NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  visitor_id TEXT NOT NULL,
  visitor_origin TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT 'active',
  detected_intent TEXT,
  summary TEXT NOT NULL DEFAULT '',
  message_count INTEGER NOT NULL DEFAULT 0,
  resolved_by_logic_count INTEGER NOT NULL DEFAULT 0,
  resolved_by_ai_count INTEGER NOT NULL DEFAULT 0,
  needs_attention INTEGER NOT NULL DEFAULT 0,
  started_at TEXT NOT NULL,
  last_message_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS messages (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  conversation_id TEXT NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id TEXT NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  sender TEXT NOT NULL,
  content TEXT NOT NULL,
  intent_code TEXT,
  confidence REAL,
  rag_chunk_ids TEXT NOT NULL DEFAULT '[]',
  tokens_used INTEGER NOT NULL DEFAULT 0,
  latency_ms INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS integrations (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL UNIQUE REFERENCES projects(id) ON DELETE CASCADE,
  provider TEXT NOT NULL DEFAULT 'gemini',
  ai_billing_mode TEXT NOT NULL DEFAULT 'auto',
  temperature REAL NOT NULL DEFAULT 0.40,
  max_tokens INTEGER NOT NULL DEFAULT 800,
  encrypted_api_key TEXT,
  api_key_hint TEXT NOT NULL DEFAULT '',
  webhook_url TEXT NOT NULL DEFAULT '',
  webhook_enabled INTEGER NOT NULL DEFAULT 0,
  webhook_events TEXT NOT NULL DEFAULT '[]',
  encrypted_webhook_secret TEXT,
  sse_enabled INTEGER NOT NULL DEFAULT 1,
  cache_faq_enabled INTEGER NOT NULL DEFAULT 1,
  last_validated_at TEXT,
  last_error TEXT,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS faq_cache (
  cache_key TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id TEXT NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  response_text TEXT NOT NULL,
  intent_code TEXT,
  suggestions TEXT NOT NULL DEFAULT '[]',
  expires_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket_key TEXT PRIMARY KEY,
  window_start INTEGER NOT NULL,
  request_count INTEGER NOT NULL DEFAULT 0,
  expires_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS usage_logs (
  id TEXT PRIMARY KEY,
  tenant_id TEXT REFERENCES tenants(id) ON DELETE CASCADE,
  project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  chatbot_id TEXT NOT NULL REFERENCES chatbots(id) ON DELETE CASCADE,
  conversation_id TEXT REFERENCES conversations(id) ON DELETE SET NULL,
  engine TEXT NOT NULL,
  billing_mode TEXT NOT NULL DEFAULT 'none',
  provider TEXT NOT NULL,
  model TEXT NOT NULL,
  prompt_tokens INTEGER NOT NULL DEFAULT 0,
  completion_tokens INTEGER NOT NULL DEFAULT 0,
  total_tokens INTEGER NOT NULL DEFAULT 0,
  estimated_cost_usd REAL NOT NULL DEFAULT 0,
  reported_cost_usd REAL,
  latency_ms INTEGER NOT NULL DEFAULT 0,
  status TEXT NOT NULL DEFAULT 'ok',
  error_message TEXT,
  created_at TEXT NOT NULL
);
