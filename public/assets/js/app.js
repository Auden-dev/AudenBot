import { apiRequest, clearAuthToken, clearNode, el, setAuthToken, showToast } from './api.js';
import { applyBootstrap, applySuperadminBootstrap, isClientAdmin, notify, resetStore, store, subscribe } from './state.js';
import { renderAnalyticsView } from './views/analytics.js';
import { renderBillingView } from './views/billing.js';
import { renderConversationsView } from './views/conversations.js';
import { renderIntegrationsView } from './views/integrations.js';
import { renderKnowledgeView } from './views/knowledge.js';
import { renderOverviewView } from './views/overview.js';
import { renderProjectsView } from './views/projects.js';
import { destroySandboxWidget, renderSandboxModal } from './views/sandbox.js';
import { renderSuperadminView } from './views/superadmin.js';

const CLIENT_NAV_ITEMS = [
  { id: 'overview', label: 'Resumen', adminOnly: false },
  { id: 'projects', label: 'Proyectos y Chatbots', adminOnly: true },
  { id: 'conversations', label: 'Conversaciones', adminOnly: false },
  { id: 'knowledge', label: 'Reglas y Conocimiento', adminOnly: true },
  { id: 'integrations', label: 'IA e Integraciones', adminOnly: true },
  { id: 'analytics', label: 'Estadísticas y Consumo', adminOnly: false },
  { id: 'billing', label: 'Plan, Límites y Equipo', adminOnly: false },
];

const SUPERADMIN_NAV_ITEMS = [
  { id: 'analytics', label: 'Analítica General' },
  { id: 'clients', label: 'Clientes y Licencias' },
  { id: 'plans', label: 'Planes' },
  { id: 'providers', label: 'Proveedores IA Globales' },
];

const appRoot = document.getElementById('app');

async function bootstrapByRole(userRole) {
  if (userRole === 'superadmin') {
    const data = await apiRequest('/api/superadmin/bootstrap');
    applySuperadminBootstrap(data);
  } else {
    const data = await apiRequest('/api/admin/bootstrap');
    applyBootstrap(data);
  }
}

function renderAuthScreen() {
  const emailInput = el('input', {
    className: 'nb-input',
    type: 'email',
    placeholder: 'tu-correo@empresa.com',
    autocomplete: 'username',
    required: true,
  });
  const passInput = el('input', {
    className: 'nb-input',
    type: 'password',
    placeholder: 'Ingresa tu contraseña',
    autocomplete: 'current-password',
    required: true,
  });
  const errBox = el('div', { className: 'nb-alert-error nb-hidden' });
  const submitBtn = el('button', {
    type: 'submit',
    className: 'nb-btn nb-btn-primary nb-btn-block',
    text: 'Iniciar sesión',
  });

  const form = el('form', {
    className: 'nb-form-stack',
    onSubmit: async (e) => {
      e.preventDefault();
      errBox.classList.add('nb-hidden');
      submitBtn.disabled = true;
      try {
        const res = await apiRequest('/api/auth/login', {
          method: 'POST',
          body: { email: emailInput.value, password: passInput.value },
        });
        setAuthToken(res.token);
        await bootstrapByRole(res.user ? res.user.role : 'client_admin');
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove('nb-hidden');
      } finally {
        submitBtn.disabled = false;
      }
    },
  },
    errBox,
    el('div', { className: 'nb-field' },
      el('label', { className: 'nb-label', text: 'Correo electrónico' }),
      emailInput
    ),
    el('div', { className: 'nb-field' },
      el('label', { className: 'nb-label', text: 'Contraseña' }),
      passInput
    ),
    submitBtn
  );

  const card = el('div', { className: 'nb-auth-card' },
    el('div', { className: 'nb-auth-head' },
      el('div', { className: 'nb-brand-mark', text: 'N' }),
      el('div', {},
        el('h1', { className: 'nb-auth-title', text: 'NexoBot' }),
        el('p', { className: 'nb-auth-sub', text: 'Acceso privado a la plataforma' })
      )
    ),
    form
  );

  return el('div', { className: 'nb-auth-shell' }, card);
}

function renderActiveClientView() {
  switch (store.ui.activeTab) {
    case 'projects':
      return renderProjectsView();
    case 'conversations':
      return renderConversationsView();
    case 'knowledge':
      return renderKnowledgeView();
    case 'integrations':
      return renderIntegrationsView();
    case 'analytics':
      return renderAnalyticsView();
    case 'billing':
      return renderBillingView();
    default:
      return renderOverviewView();
  }
}

function renderSuperadminShell() {
  const user = store.currentUser;
  const saTab = store.ui.superadminTab || 'analytics';
  const currentNav = SUPERADMIN_NAV_ITEMS.find((n) => n.id === saTab) || SUPERADMIN_NAV_ITEMS[0];

  const sidebar = el('aside', {
    className: 'nb-sidebar' + (store.ui.mobileMenuOpen ? ' is-open' : ''),
    'aria-label': 'Navegación de plataforma',
  },
    el('div', { className: 'nb-sidebar-top' },
      el('div', { className: 'nb-logo-row' },
        el('div', { className: 'nb-brand-mark', text: 'N' }),
        el('div', {},
          el('div', { className: 'nb-logo-title', text: 'NexoBot' }),
          el('div', { className: 'nb-logo-meta', text: 'Administración General' })
        )
      ),
      el('nav', { className: 'nb-nav' },
        SUPERADMIN_NAV_ITEMS.map((item) =>
          el('button', {
            type: 'button',
            className: 'nb-nav-btn' + (saTab === item.id ? ' is-active' : ''),
            onClick: () => {
              store.ui.superadminTab = item.id;
              store.ui.mobileMenuOpen = false;
              notify();
            },
          }, el('span', { text: item.label }))
        )
      )
    ),
    el('div', { className: 'nb-sidebar-foot' },
      el('div', { className: 'nb-user-info' },
        el('div', { className: 'nb-user-name', text: user.name }),
        el('div', { className: 'nb-user-role', text: 'Superadmin' })
      ),
      el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-sm',
        text: 'Salir',
        onClick: async () => {
          try {
            await apiRequest('/api/auth/logout', { method: 'POST' });
          } catch (_) {}
          destroySandboxWidget();
          clearAuthToken();
          resetStore();
          notify();
        },
      })
    )
  );

  const topbar = el('header', { className: 'nb-topbar' },
    el('div', { className: 'nb-topbar-left' },
      el('button', {
        type: 'button',
        className: 'nb-mobile-menu-btn',
        text: 'Menú',
        onClick: () => {
          store.ui.mobileMenuOpen = !store.ui.mobileMenuOpen;
          notify();
        },
      }),
      el('h1', { className: 'nb-page-heading', text: currentNav.label })
    ),
    el('div', { className: 'nb-topbar-controls' },
      el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-sm',
        text: 'Actualizar métricas',
        onClick: async () => {
          try {
            await bootstrapByRole('superadmin');
            showToast('Analítica general actualizada.');
          } catch (err) {
            showToast(err.message);
          }
        },
      })
    )
  );

  const backdrop = store.ui.mobileMenuOpen
    ? el('div', {
        className: 'nb-drawer-backdrop',
        onClick: () => {
          store.ui.mobileMenuOpen = false;
          notify();
        },
      })
    : null;

  const main = el('div', { className: 'nb-main' },
    topbar,
    el('main', { className: 'nb-content' }, renderSuperadminView())
  );

  return el('div', { className: 'nb-shell' }, backdrop, sidebar, main);
}

function renderClientShell() {
  const user = store.currentUser;
  const adminFlag = isClientAdmin();
  const visibleNav = CLIENT_NAV_ITEMS.filter((item) => !item.adminOnly || adminFlag);
  if (!visibleNav.some((item) => item.id === store.ui.activeTab)) {
    store.ui.activeTab = 'overview';
  }

  const attentionCount = store.conversations.filter((c) => c.status === 'human_required' || c.needsAttention).length;

  const sidebar = el('aside', {
    className: 'nb-sidebar' + (store.ui.mobileMenuOpen ? ' is-open' : ''),
    'aria-label': 'Navegación principal',
  },
    el('div', { className: 'nb-sidebar-top' },
      el('div', { className: 'nb-logo-row' },
        el('div', { className: 'nb-brand-mark', text: 'N' }),
        el('div', {},
          el('div', { className: 'nb-logo-title', text: store.tenant ? store.tenant.name : 'NexoBot' }),
          el('div', { className: 'nb-logo-meta', text: 'Espacio privado del cliente' })
        )
      ),
      el('nav', { className: 'nb-nav' },
        visibleNav.map((item) =>
          el('button', {
            type: 'button',
            className: 'nb-nav-btn' + (store.ui.activeTab === item.id ? ' is-active' : ''),
            onClick: () => {
              store.ui.activeTab = item.id;
              store.ui.mobileMenuOpen = false;
              notify();
            },
          },
            el('span', { text: item.label }),
            item.id === 'conversations' && attentionCount > 0
              ? el('span', { className: 'nb-nav-count', text: String(attentionCount) })
              : null
          )
        )
      )
    ),
    el('div', { className: 'nb-sidebar-foot' },
      el('div', { className: 'nb-user-info' },
        el('div', { className: 'nb-user-name', text: user.name }),
        el('div', { className: 'nb-user-role', text: adminFlag ? 'Administrador' : 'Operador' })
      ),
      el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-sm',
        text: 'Salir',
        onClick: async () => {
          try {
            await apiRequest('/api/auth/logout', { method: 'POST' });
          } catch (_) {}
          destroySandboxWidget();
          clearAuthToken();
          resetStore();
          notify();
        },
      })
    )
  );

  const projSelect = el('select', {
    className: 'nb-select nb-select-compact',
    'aria-label': 'Filtrar por proyecto',
    onChange: (e) => {
      store.ui.selectedProjectId = e.target.value;
      store.ui.selectedChatbotId = 'all';
      notify();
    },
  },
    [
      el('option', { value: 'all', text: 'Todos los proyectos', selected: store.ui.selectedProjectId === 'all' }),
      ...store.projects.map((p) =>
        el('option', { value: p.id, text: p.name, selected: store.ui.selectedProjectId === p.id })
      ),
    ]
  );

  const visibleBots = store.ui.selectedProjectId === 'all'
    ? store.chatbots
    : store.chatbots.filter((b) => b.projectId === store.ui.selectedProjectId);

  const botSelect = el('select', {
    className: 'nb-select nb-select-compact',
    'aria-label': 'Filtrar por asistente',
    onChange: (e) => {
      store.ui.selectedChatbotId = e.target.value;
      notify();
    },
  },
    [
      el('option', { value: 'all', text: 'Todos los asistentes', selected: store.ui.selectedChatbotId === 'all' }),
      ...visibleBots.map((b) =>
        el('option', { value: b.id, text: b.name, selected: store.ui.selectedChatbotId === b.id })
      ),
    ]
  );

  const currentNav = visibleNav.find((n) => n.id === store.ui.activeTab) || visibleNav[0];

  const topbar = el('header', { className: 'nb-topbar' },
    el('div', { className: 'nb-topbar-left' },
      el('button', {
        type: 'button',
        className: 'nb-mobile-menu-btn',
        text: 'Menú',
        onClick: () => {
          store.ui.mobileMenuOpen = !store.ui.mobileMenuOpen;
          notify();
        },
      }),
      el('h1', { className: 'nb-page-heading', text: currentNav.label })
    ),
    el('div', { className: 'nb-topbar-controls' },
      projSelect,
      botSelect,
      el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-primary nb-btn-sm',
        text: 'Vista previa',
        onClick: () => {
          const targetBot = visibleBots.find((b) => b.id === store.ui.selectedChatbotId) || visibleBots[0] || store.chatbots[0];
          if (targetBot) {
            store.ui.sandboxBotSlug = targetBot.slug;
            notify();
          } else {
            showToast('Crea primero un proyecto y un asistente para ver la vista previa.');
          }
        },
      })
    )
  );

  const lic = store.license;
  let licenseBanner = null;
  if (lic && !lic.valid) {
    licenseBanner = el('div', { className: 'nb-license-banner is-danger' },
      el('div', {},
        el('strong', { text: 'Licencia inactiva — Modo solo lectura' }),
        el('div', { text: lic.reason || 'Tu suscripción requiere activación o renovación para publicar cambios y responder mensajes.' })
      ),
      el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-sm',
        text: 'Ver estado del plan',
        onClick: () => {
          store.ui.activeTab = 'billing';
          notify();
        },
      })
    );
  } else if (lic && lic.subscription && lic.subscription.status === 'trial') {
    licenseBanner = el('div', { className: 'nb-license-banner is-trial' },
      el('span', { text: 'Cuenta en período de prueba · Plan ' + (lic.plan ? lic.plan.name : '') }),
      el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-sm',
        text: 'Ver límites',
        onClick: () => {
          store.ui.activeTab = 'billing';
          notify();
        },
      })
    );
  }

  const main = el('div', { className: 'nb-main' },
    topbar,
    el('main', { className: 'nb-content' }, licenseBanner, renderActiveClientView())
  );

  const backdrop = store.ui.mobileMenuOpen
    ? el('div', {
        className: 'nb-drawer-backdrop',
        onClick: () => {
          store.ui.mobileMenuOpen = false;
          notify();
        },
      })
    : null;

  const shell = el('div', { className: 'nb-shell' }, backdrop, sidebar, main);
  const sandboxModal = renderSandboxModal();
  return sandboxModal ? el('div', {}, shell, sandboxModal) : shell;
}

function render() {
  if (!appRoot) return;
  clearNode(appRoot);
  if (!store.currentUser) {
    appRoot.appendChild(renderAuthScreen());
  } else if (store.currentUser.role === 'superadmin') {
    appRoot.appendChild(renderSuperadminShell());
  } else {
    appRoot.appendChild(renderClientShell());
  }
}

subscribe(render);
render();
