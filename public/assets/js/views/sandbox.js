import { apiRequest, el } from '../api.js';
import { applyBootstrap, notify, store } from '../state.js';

let mountedInstance = null;

export function destroySandboxWidget() {
  if (mountedInstance && typeof mountedInstance.destroy === 'function') {
    mountedInstance.destroy();
    mountedInstance = null;
  }
}

export function renderSandboxModal() {
  destroySandboxWidget();
  const slug = store.ui.sandboxBotSlug;
  if (!slug) return null;

  const bot = store.chatbots.find((b) => b.slug === slug) || store.chatbots[0];
  if (!bot) return null;

  const device = store.ui.previewDevice || 'desktop';
  const deviceClass = device === 'mobile'
    ? 'nb-device-mobile'
    : device === 'tablet'
      ? 'nb-device-tablet'
      : 'nb-device-desktop';

  const mountContainer = el('div', { className: 'nb-sandbox-mount ' + deviceClass });
  const stage = el('div', { className: 'nb-sandbox-stage' }, mountContainer);

  const botSelect = el('select', {
    className: 'nb-select',
    'aria-label': 'Seleccionar asistente para vista previa',
    onChange: (e) => {
      store.ui.sandboxBotSlug = e.target.value;
      notify();
    },
  },
    store.chatbots.map((b) => el('option', { value: b.slug, text: b.name, selected: b.slug === bot.slug }))
  );

  const deviceSwitcher = el('div', { className: 'nb-btn-group' },
    [
      { id: 'desktop', label: 'Escritorio' },
      { id: 'tablet', label: 'Tablet' },
      { id: 'mobile', label: 'Móvil' },
    ].map((d) =>
      el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-sm' + (device === d.id ? ' nb-btn-primary' : ''),
        text: d.label,
        onClick: () => {
          store.ui.previewDevice = d.id;
          notify();
        },
      })
    )
  );

  const closeModal = async () => {
    destroySandboxWidget();
    store.ui.sandboxBotSlug = null;
    try {
      const data = await apiRequest('/api/admin/bootstrap');
      applyBootstrap(data);
    } catch (_) {
      notify();
    }
  };

  const backdrop = el('div', {
    className: 'nb-modal-backdrop',
    onClick: (e) => {
      if (e.target === backdrop) closeModal();
    },
  },
    el('div', { className: 'nb-modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Vista previa del chatbox' },
      el('div', { className: 'nb-modal-head' },
        el('div', {},
          el('h2', { className: 'nb-card-title', text: 'Vista previa del chatbox' }),
          el('p', { className: 'nb-meta-line', text: 'Visualiza el diseño, tipografía, botones rápidos y formato en distintos dispositivos.' })
        ),
        el('div', { className: 'nb-btn-group' },
          deviceSwitcher,
          el('button', { type: 'button', className: 'nb-btn nb-btn-sm', text: 'Cerrar', onClick: closeModal })
        )
      ),
      el('div', { className: 'nb-modal-body' },
        el('div', { className: 'nb-form-stack' },
          el('div', { className: 'nb-field' },
            el('label', { className: 'nb-label', text: 'Asistente seleccionado' }),
            botSelect
          ),
          el('div', { className: 'nb-list-item' },
            el('strong', { text: bot.name }),
            el('span', { className: 'nb-meta-line', text: 'Estado: ' + (bot.status === 'maintenance' ? 'Mantenimiento' : bot.status === 'inactive' ? 'Desactivado' : 'Activo') }),
            el('span', { className: 'nb-meta-line', text: 'Subtítulo: ' + (bot.subtitle || 'En línea') }),
            el('span', { className: 'nb-meta-line', text: 'Tipografía: ' + (bot.fontFamily || 'DM Sans') }),
            el('span', { className: 'nb-meta-line', text: 'Posición: ' + (bot.launcherPosition === 'left' ? 'Inferior izquierda' : 'Inferior derecha') })
          )
        ),
        stage
      )
    )
  );

  setTimeout(() => {
    if (window.NexoBotWidget && typeof window.NexoBotWidget.mount === 'function' && mountContainer.isConnected) {
      mountedInstance = window.NexoBotWidget.mount({
        chatbotId: bot.slug,
        apiBase: window.location.origin,
        container: mountContainer,
        embedded: true,
        defaultOpen: true,
      });
    }
  }, 0);

  return backdrop;
}
