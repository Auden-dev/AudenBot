import { el, formatTimeAgo, formatUsd } from '../api.js';
import { getChatbotById, getProjectById, getScopedFilters, isClientAdmin, notify, store } from '../state.js';

export function renderOverviewView() {
  const scoped = getScopedFilters();

  const totalConversations = scoped.conversations.length;
  let autoResolved = 0;
  let aiResolved = 0;
  let humanQueue = 0;

  scoped.conversations.forEach((c) => {
    autoResolved += Number(c.resolvedByLogicCount || 0);
    aiResolved += Number(c.resolvedByAiCount || 0);
    if (c.status === 'human_required' || c.needsAttention) {
      humanQueue += 1;
    }
  });

  const totalBotReplies = Math.max(1, autoResolved + aiResolved);
  const autoPct = Math.round((autoResolved / totalBotReplies) * 100);
  const aiPct = 100 - autoPct;

  let totalTokens = 0;
  let byokTokens = 0;
  let includedTokens = 0;
  let estCost = 0;
  let latSum = 0;
  let latCount = 0;
  scoped.usageLogs.forEach((l) => {
    const t = Number(l.totalTokens || 0);
    totalTokens += t;
    if (l.billingMode === 'byok') byokTokens += t;
    else if (l.billingMode === 'included') includedTokens += t;
    estCost += Number(l.estimatedCostUsd || 0);
    if (Number(l.latencyMs || 0) > 0) {
      latSum += Number(l.latencyMs);
      latCount += 1;
    }
  });
  const avgLatency = latCount > 0 ? Math.round(latSum / latCount) : 0;

  const activeBotsCount = scoped.chatbots.filter((b) => (b.status || (b.isActive ? 'active' : 'inactive')) === 'active').length;

  const kpiGrid = el('section', { className: 'nb-kpi-grid' },
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Proyectos y asistentes activos' }),
      el('div', { className: 'nb-kpi-value', text: String(scoped.projects.length) + ' · ' + String(activeBotsCount) }),
      el('div', { className: 'nb-kpi-foot', text: 'Espacios de trabajo configurados' })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Respuestas automáticas' }),
      el('div', { className: 'nb-kpi-value', text: autoPct + '%' }),
      el('div', { className: 'nb-kpi-foot', text: autoResolved + ' automáticas · ' + aiResolved + ' con IA' })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Pendientes de asesor' }),
      el('div', { className: 'nb-kpi-value', text: String(humanQueue) }),
      el('div', { className: 'nb-kpi-foot', text: totalConversations + ' conversaciones registradas' })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Consumo IA y latencia' }),
      el('div', { className: 'nb-kpi-value', text: avgLatency + ' ms' }),
      el('div', { className: 'nb-kpi-foot', text: formatUsd(estCost) + ' · BYOK ' + byokTokens.toLocaleString('es-ES') + ' / Plan ' + includedTokens.toLocaleString('es-ES') })
    )
  );

  const firstBot = scoped.chatbots[0] || store.chatbots[0];
  const engineCard = el('section', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h2', { className: 'nb-card-title', text: 'Distribución de respuestas' }),
        el('p', { className: 'nb-card-sub', text: 'Balance entre respuestas por reglas de negocio y asistencia con inteligencia artificial.' })
      ),
      firstBot
        ? el('button', {
            type: 'button',
            className: 'nb-btn nb-btn-primary nb-btn-sm',
            text: 'Vista previa del chatbox',
            onClick: () => {
              store.ui.sandboxBotSlug = firstBot.slug;
              notify();
            },
          })
        : isClientAdmin()
          ? el('button', {
              type: 'button',
              className: 'nb-btn nb-btn-primary nb-btn-sm',
              text: 'Crear primer proyecto',
              onClick: () => {
                store.ui.activeTab = 'projects';
                notify();
              },
            })
          : null
    ),
    el('div', { className: 'nb-bar-track', style: { marginBottom: '12px' } },
      el('div', { className: 'nb-bar-logic', style: { width: autoPct + '%' } }),
      el('div', { className: 'nb-bar-ai', style: { width: aiPct + '%' } })
    ),
    el('div', { className: 'nb-row-between' },
      el('span', { className: 'nb-meta-line', text: 'Reglas automáticas: ' + autoResolved + ' (' + autoPct + '%)' }),
      el('span', { className: 'nb-meta-line', text: 'Asistencia con IA: ' + aiResolved + ' (' + aiPct + '%)' })
    )
  );

  const recentConvs = scoped.conversations.slice(0, 5);
  const convList = el('div', { className: 'nb-list' },
    recentConvs.length === 0
      ? el('p', { className: 'nb-meta-line', text: 'Aún no hay conversaciones registradas.' })
      : recentConvs.map((c) => {
          const bot = getChatbotById(c.chatbotId);
          const proj = getProjectById(c.projectId);
          const statusLabel = c.status === 'human_required'
            ? 'Requiere asesor'
            : c.status === 'escalated_ai'
              ? 'Respondida con IA'
              : c.status === 'human_active'
                ? 'En atención'
                : 'Automática';
          const statusClass = c.status === 'human_required'
            ? 'nb-status-warning'
            : c.status === 'escalated_ai'
              ? 'nb-status-accent'
              : 'nb-status-success';

          return el('div', {
            className: 'nb-list-item is-selectable',
            onClick: () => {
              store.ui.selectedConversationId = c.id;
              store.ui.activeTab = 'conversations';
              notify();
            },
          },
            el('div', { className: 'nb-row-between' },
              el('strong', { text: (bot ? bot.name : c.chatbotId) + ' · ' + c.visitorId }),
              el('span', { className: 'nb-status-text ' + statusClass, text: statusLabel })
            ),
            el('p', { className: 'nb-card-sub', text: c.summary || 'Sin resumen disponible.' }),
            el('div', { className: 'nb-meta-line', text: (proj ? proj.name : '') + ' · ' + c.messageCount + ' mensajes · ' + formatTimeAgo(c.lastMessageAt) })
          );
        })
  );

  const botList = el('div', { className: 'nb-list' },
    scoped.chatbots.length === 0
      ? el('p', { className: 'nb-meta-line', text: 'Todavía no has creado proyectos ni asistentes.' })
      : scoped.chatbots.map((b) => {
          const proj = getProjectById(b.projectId);
          const intentCount = store.intents.filter((i) => i.chatbotId === b.id).length;
          const docCount = store.knowledgeDocuments.filter((d) => d.chatbotId === b.id).length;
          const bStatus = b.status || (b.isActive ? 'active' : 'inactive');
          const statusTxt = bStatus === 'maintenance' ? 'Mantenimiento' : bStatus === 'inactive' ? 'Desactivado' : 'Activo';

          return el('div', { className: 'nb-list-item' },
            el('div', { className: 'nb-row-between' },
              el('div', { className: 'nb-user-chip' },
                b.logoUrl
                  ? el('img', { className: 'nb-bot-badge', src: b.logoUrl, alt: b.name })
                  : el('span', {
                      className: 'nb-bot-badge',
                      style: { background: b.primaryColor || '#2563EB', color: b.userTextColor || '#FFFFFF', borderColor: 'transparent' },
                      text: b.name.slice(0, 1).toUpperCase(),
                    }),
                el('div', {},
                  el('strong', { text: b.name }),
                  el('div', { className: 'nb-meta-line', text: (proj ? proj.name : '') + ' · ' + statusTxt })
                )
              ),
              el('button', {
                type: 'button',
                className: 'nb-btn nb-btn-sm',
                text: 'Vista previa',
                onClick: () => {
                  store.ui.sandboxBotSlug = b.slug;
                  notify();
                },
              })
            ),
            el('div', {
              className: 'nb-meta-line',
              text: (b.aiEnabled ? 'IA habilitada (' + b.aiProvider + ')' : 'Solo reglas automáticas')
                + ' · ' + intentCount + ' reglas · ' + docCount + ' documentos',
            })
          );
        })
  );

  const bottomGrid = el('section', { className: 'nb-grid-2' },
    el('article', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h3', { className: 'nb-card-title', text: 'Actividad reciente' }),
          el('p', { className: 'nb-card-sub', text: 'Selecciona una conversación para responder o cambiar su estado.' })
        ),
        el('button', {
          type: 'button',
          className: 'nb-btn nb-btn-sm',
          text: 'Ver todas',
          onClick: () => {
            store.ui.activeTab = 'conversations';
            notify();
          },
        })
      ),
      convList
    ),
    el('article', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h3', { className: 'nb-card-title', text: 'Asistentes configurados' }),
          el('p', { className: 'nb-card-sub', text: 'Chatbox personalizable e independiente por proyecto.' })
        ),
        isClientAdmin()
          ? el('button', {
              type: 'button',
              className: 'nb-btn nb-btn-sm',
              text: 'Gestionar',
              onClick: () => {
                store.ui.activeTab = 'projects';
                notify();
              },
            })
          : null
      ),
      botList
    )
  );

  return el('div', { className: 'nb-form-stack' }, kpiGrid, engineCard, bottomGrid);
}
