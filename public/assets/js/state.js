export const store = {
  currentUser: null,
  tenant: null,
  license: null,
  providersCatalog: {},
  globalProvidersInfo: [],
  teamUsers: [],
  projects: [],
  chatbots: [],
  intents: [],
  responses: [],
  knowledgeDocuments: [],
  knowledgeChunks: [],
  conversations: [],
  messages: [],
  integrations: [],
  usageLogs: [],
  overview: null,
  superadmin: {
    tenants: [],
    enrichedTenants: [],
    plans: [],
    subscriptions: [],
    globalProviders: [],
    auditLogs: [],
    clientUsers: [],
    analytics: null,
  },
  ui: {
    activeTab: 'overview',
    superadminTab: 'analytics',
    selectedTenantId: null,
    selectedProjectId: 'all',
    selectedChatbotId: 'all',
    selectedConversationId: null,
    sandboxBotSlug: null,
    previewDevice: 'desktop',
    mobileMenuOpen: false,
    knowledgeSubTab: 'logic',
    integrationPlatform: 'html',
  },
};

const listeners = new Set();

export function subscribe(fn) {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

export function notify() {
  listeners.forEach((fn) => fn(store));
}

export function resetStore() {
  store.currentUser = null;
  store.tenant = null;
  store.license = null;
  store.globalProvidersInfo = [];
  store.teamUsers = [];
  store.projects = [];
  store.chatbots = [];
  store.intents = [];
  store.responses = [];
  store.knowledgeDocuments = [];
  store.knowledgeChunks = [];
  store.conversations = [];
  store.messages = [];
  store.integrations = [];
  store.usageLogs = [];
  store.overview = null;
  store.superadmin = {
    tenants: [],
    enrichedTenants: [],
    plans: [],
    subscriptions: [],
    globalProviders: [],
    auditLogs: [],
    clientUsers: [],
    analytics: null,
  };
  store.ui.activeTab = 'overview';
  store.ui.superadminTab = 'analytics';
  store.ui.selectedTenantId = null;
  store.ui.selectedProjectId = 'all';
  store.ui.selectedChatbotId = 'all';
  store.ui.selectedConversationId = null;
  store.ui.sandboxBotSlug = null;
}

export function applyBootstrap(payload) {
  store.currentUser = payload.currentUser || null;
  store.tenant = payload.tenant || null;
  store.license = payload.license || null;
  store.providersCatalog = payload.providersCatalog || {};
  store.globalProvidersInfo = payload.globalProvidersInfo || [];
  store.teamUsers = payload.teamUsers || [];
  store.projects = payload.projects || [];
  store.chatbots = payload.chatbots || [];
  store.intents = payload.intents || [];
  store.responses = payload.responses || [];
  store.knowledgeDocuments = payload.knowledgeDocuments || [];
  store.knowledgeChunks = payload.knowledgeChunks || [];
  store.conversations = payload.conversations || [];
  store.messages = payload.messages || [];
  store.integrations = payload.integrations || [];
  store.usageLogs = payload.usageLogs || [];
  store.overview = payload.overview || null;

  if (store.ui.selectedProjectId !== 'all' && !store.projects.some((p) => p.id === store.ui.selectedProjectId)) {
    store.ui.selectedProjectId = 'all';
    store.ui.selectedChatbotId = 'all';
  }
  if (store.ui.selectedChatbotId !== 'all' && !store.chatbots.some((b) => b.id === store.ui.selectedChatbotId)) {
    store.ui.selectedChatbotId = 'all';
  }
  if (!store.ui.selectedConversationId && store.conversations.length > 0) {
    store.ui.selectedConversationId = store.conversations[0].id;
  }
  notify();
}

export function applySuperadminBootstrap(payload) {
  store.currentUser = payload.currentUser || null;
  store.providersCatalog = payload.providersCatalog || {};
  store.superadmin = {
    tenants: payload.tenants || [],
    enrichedTenants: payload.enrichedTenants || [],
    plans: payload.plans || [],
    subscriptions: payload.subscriptions || [],
    globalProviders: payload.globalProviders || [],
    auditLogs: payload.auditLogs || [],
    clientUsers: payload.clientUsers || [],
    analytics: payload.analytics || null,
  };
  if (
    store.ui.selectedTenantId &&
    !store.superadmin.tenants.some((t) => t.id === store.ui.selectedTenantId)
  ) {
    store.ui.selectedTenantId = null;
  }
  notify();
}

export function getProjectById(id) {
  return store.projects.find((p) => p.id === id) || null;
}

export function getChatbotById(id) {
  return store.chatbots.find((b) => b.id === id) || null;
}

export function isClientAdmin() {
  const role = store.currentUser ? store.currentUser.role : '';
  return role === 'client_admin' || role === 'owner';
}

export function getScopedFilters() {
  const pid = store.ui.selectedProjectId;
  const bid = store.ui.selectedChatbotId;

  const matchScope = (item) => {
    if (pid !== 'all' && item.projectId !== pid) return false;
    if (bid !== 'all' && item.chatbotId && item.chatbotId !== bid) return false;
    return true;
  };

  return {
    projects: pid === 'all' ? store.projects : store.projects.filter((p) => p.id === pid),
    chatbots: store.chatbots.filter((b) => (pid === 'all' || b.projectId === pid) && (bid === 'all' || b.id === bid)),
    intents: store.intents.filter(matchScope),
    responses: store.responses.filter(matchScope),
    documents: store.knowledgeDocuments.filter(matchScope),
    chunks: store.knowledgeChunks.filter(matchScope),
    conversations: store.conversations.filter(matchScope),
    usageLogs: store.usageLogs.filter(matchScope),
    integrations: pid === 'all' ? store.integrations : store.integrations.filter((i) => i.projectId === pid),
  };
}
