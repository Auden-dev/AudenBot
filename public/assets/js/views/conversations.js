import { apiRequest, el, formatDateTime, formatTimeAgo, showToast } from '../api.js';
import { applyBootstrap, getChatbotById, getProjectById, getScopedFilters, notify, store } from '../state.js';

let statusFilter = 'all';

async function refreshBootstrap() {
  const data = await apiRequest('/api/admin/bootstrap');
  applyBootstrap(data);
}

const STATUS_LABELS = {
  all: 'Todas',
  human_required: 'Requiere asesor',
  resolved_logic: 'Respuesta automática',
  escalated_ai: 'Respondida con IA',
  human_active: 'En atención',
  closed: 'Cerrada',
  active: 'Activa',
};

export function renderConversationsView() {
  const scoped = getScopedFilters();
  const filteredConvs = scoped.conversations.filter((c) => {
    if (statusFilter === 'all') return true;
    if (statusFilter === 'human_required') return c.status === 'human_required' || Boolean(c.needsAttention);
    return c.status === statusFilter;
  });

  if (filteredConvs.length > 0 && !filteredConvs.some((c) => c.id === store.ui.selectedConversationId)) {
    store.ui.selectedConversationId = filteredConvs[0].id;
  }

  const activeConv = filteredConvs.find((c) => c.id === store.ui.selectedConversationId) || null;

  const filterSelect = el('select', {
    className: 'nb-select',
    'aria-label': 'Filtrar por estado de conversación',
    onChange: (e) => {
      statusFilter = e.target.value;
      notify();
    },
  },
    ['all', 'human_required', 'resolved_logic', 'escalated_ai', 'human_active', 'closed'].map((k) =>
      el('option', { value: k, text: STATUS_LABELS[k] || k, selected: statusFilter === k })
    )
  );

  const listNodes = filteredConvs.length === 0
    ? el('p', { className: 'nb-meta-line', text: 'No hay conversaciones para este filtro.' })
    : filteredConvs.map((c) => {
        const bot = getChatbotById(c.chatbotId);
        const proj = getProjectById(c.projectId);
        const isSel = activeConv && activeConv.id === c.id;
        return el('div', {
          className: 'nb-list-item is-selectable' + (isSel ? ' is-selected' : ''),
          onClick: () => {
            store.ui.selectedConversationId = c.id;
            notify();
          },
        },
          el('div', { className: 'nb-row-between' },
            el('strong', { text: bot ? bot.name : c.chatbotId }),
            el('span', {
              className: 'nb-status-text ' + (c.status === 'human_required' ? 'nb-status-warning' : c.status === 'escalated_ai' ? 'nb-status-accent' : 'nb-status-success'),
              text: STATUS_LABELS[c.status] || c.status,
            })
          ),
          el('div', { className: 'nb-meta-line', text: (proj ? proj.name : '') + ' · ' + c.visitorId + ' · ' + formatTimeAgo(c.lastMessageAt) }),
          el('p', { className: 'nb-card-sub', text: c.summary || 'Sin resumen.' })
        );
      });

  const leftPane = el('aside', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h2', { className: 'nb-card-title', text: 'Conversaciones' }),
        el('p', { className: 'nb-meta-line', text: filteredConvs.length + ' hilo(s)' })
      )
    ),
    el('div', { className: 'nb-field', style: { marginBottom: '12px' } }, filterSelect),
    el('div', { className: 'nb-list' }, listNodes)
  );

  if (!activeConv) {
    return el('div', { className: 'nb-split-inbox' },
      leftPane,
      el('section', { className: 'nb-card' },
        el('p', { className: 'nb-meta-line', text: 'Selecciona una conversación de la lista para ver sus mensajes.' })
      )
    );
  }

  const activeBot = getChatbotById(activeConv.chatbotId);
  const activeProj = getProjectById(activeConv.projectId);
  const threadMsgs = store.messages.filter((m) => m.conversationId === activeConv.id);

  const statusSel = el('select', {
    className: 'nb-select nb-select-compact',
    'aria-label': 'Cambiar estado de la conversación',
    onChange: async (e) => {
      try {
        await apiRequest('/api/admin/conversations/' + encodeURIComponent(activeConv.id) + '/status', {
          method: 'PATCH',
          body: { status: e.target.value },
        });
        await refreshBootstrap();
        showToast('Estado de conversación actualizado.');
      } catch (err) {
        showToast(err.message);
      }
    },
  },
    ['active', 'resolved_logic', 'escalated_ai', 'human_required', 'human_active', 'closed'].map((st) =>
      el('option', { value: st, text: STATUS_LABELS[st] || st, selected: activeConv.status === st })
    )
  );

  const threadBox = el('div', { className: 'nb-thread' },
    threadMsgs.map((m) => {
      const isUser = m.sender === 'user';
      const isHuman = m.sender === 'human_operator';
      const senderLabel = isUser
        ? 'Visitante'
        : isHuman
          ? 'Asesor'
          : m.sender === 'bot_ai'
            ? 'Asistente IA'
            : 'Respuesta automática';

      const metaParts = [senderLabel, formatDateTime(m.createdAt)];
      if (m.latencyMs > 0) metaParts.push(m.latencyMs + ' ms');

      return el('div', {
        style: {
          display: 'flex',
          flexDirection: 'column',
          alignItems: isUser ? 'flex-end' : 'flex-start',
        },
      },
        el('div', {
          className: 'nb-msg ' + (isUser ? 'nb-msg-user' : isHuman ? 'nb-msg-human' : 'nb-msg-bot'),
          text: m.content,
        }),
        el('div', { className: 'nb-msg-meta', text: metaParts.join(' · ') })
      );
    })
  );

  const replyInput = el('textarea', {
    className: 'nb-textarea',
    rows: '2',
    placeholder: 'Escribe una respuesta directa para el visitante...',
    required: true,
  });
  const replyBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Enviar respuesta' });

  const replyForm = el('form', {
    className: 'nb-form-stack',
    onSubmit: async (e) => {
      e.preventDefault();
      if (!replyInput.value.trim()) return;
      replyBtn.disabled = true;
      try {
        await apiRequest('/api/admin/conversations/' + encodeURIComponent(activeConv.id) + '/reply', {
          method: 'POST',
          body: { message: replyInput.value },
        });
        replyInput.value = '';
        await refreshBootstrap();
        showToast('Respuesta enviada.');
      } catch (err) {
        showToast(err.message);
      } finally {
        replyBtn.disabled = false;
      }
    },
  },
    el('div', { className: 'nb-field' },
      el('label', { className: 'nb-label', text: 'Responder como asesor' }),
      replyInput
    ),
    el('div', { className: 'nb-row-between' },
      el('span', { className: 'nb-meta-line', text: 'Origen: ' + (activeConv.visitorOrigin || 'directo') + ' · Inicio: ' + formatDateTime(activeConv.startedAt) }),
      replyBtn
    )
  );

  const rightPane = el('section', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h2', { className: 'nb-card-title', text: (activeProj ? activeProj.name : '') + ' · ' + (activeBot ? activeBot.name : '') }),
        el('p', { className: 'nb-meta-line', text: 'Visitante ' + activeConv.visitorId + ' · ' + activeConv.messageCount + ' mensajes' })
      ),
      statusSel
    ),
    threadBox,
    replyForm
  );

  return el('div', { className: 'nb-split-inbox' }, leftPane, rightPane);
}
