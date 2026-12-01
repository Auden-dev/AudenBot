import { el, formatDateTime, formatUsd } from '../api.js';
import { getChatbotById, getProjectById, getScopedFilters } from '../state.js';

const ENGINE_LABELS = {
  logic: 'Automática',
  cache: 'Frecuente',
  ai: 'IA',
  human: 'Asesor',
};

const BILLING_LABELS = {
  byok: 'BYOK',
  included: 'Plan',
  none: '—',
};

export function renderAnalyticsView() {
  const scoped = getScopedFilters();
  const logs = scoped.usageLogs;

  let autoCount = 0;
  let aiCount = 0;
  let totalTokens = 0;
  let byokTokens = 0;
  let includedTokens = 0;
  let estCost = 0;
  let latSum = 0;
  let latN = 0;

  logs.forEach((l) => {
    if (l.engine === 'logic' || l.engine === 'cache') autoCount += 1;
    else if (l.engine === 'ai') aiCount += 1;

    const t = Number(l.totalTokens || 0);
    totalTokens += t;
    if (l.billingMode === 'byok') byokTokens += t;
    else if (l.billingMode === 'included') includedTokens += t;

    estCost += Number(l.estimatedCostUsd || 0);
    if (Number(l.latencyMs || 0) > 0) {
      latSum += Number(l.latencyMs);
      latN += 1;
    }
  });

  const kpis = el('section', { className: 'nb-kpi-grid' },
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Consultas automáticas' }),
      el('div', { className: 'nb-kpi-value', text: String(autoCount) }),
      el('div', { className: 'nb-kpi-foot', text: 'Resueltas sin consumo de IA' })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Consultas con IA' }),
      el('div', { className: 'nb-kpi-value', text: String(aiCount) }),
      el('div', { className: 'nb-kpi-foot', text: totalTokens.toLocaleString('es-ES') + ' tokens totales' })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Desglose BYOK vs Plan' }),
      el('div', { className: 'nb-kpi-value', text: formatUsd(estCost) }),
      el('div', { className: 'nb-kpi-foot', text: 'BYOK: ' + byokTokens.toLocaleString('es-ES') + ' · Plan: ' + includedTokens.toLocaleString('es-ES') })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Tiempo promedio de respuesta' }),
      el('div', { className: 'nb-kpi-value', text: (latN > 0 ? Math.round(latSum / latN) : 0) + ' ms' }),
      el('div', { className: 'nb-kpi-foot', text: logs.length + ' interacciones registradas' })
    )
  );

  const tableRows = logs.length === 0
    ? el('tr', {}, el('td', { colSpan: '8', className: 'nb-meta-line', text: 'Sin actividad registrada todavía.' }))
    : logs.slice(0, 80).map((l) => {
        const proj = getProjectById(l.projectId);
        const bot = getChatbotById(l.chatbotId);
        return el('tr', {},
          el('td', { className: 'nb-tabular', text: formatDateTime(l.createdAt) }),
          el('td', { text: (proj ? proj.name : l.projectId) + ' / ' + (bot ? bot.name : l.chatbotId) }),
          el('td', { text: ENGINE_LABELS[l.engine] || l.engine }),
          el('td', { text: BILLING_LABELS[l.billingMode] || '—' }),
          el('td', { className: 'nb-mono', text: l.provider + ' · ' + l.model }),
          el('td', { className: 'nb-tabular', text: String(l.totalTokens) }),
          el('td', { className: 'nb-tabular', text: formatUsd(l.estimatedCostUsd) }),
          el('td', { className: 'nb-tabular', text: l.latencyMs + ' ms · ' + (l.status === 'ok' ? 'Correcto' : 'Error') })
        );
      });

  const tableCard = el('section', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h2', { className: 'nb-card-title', text: 'Historial de actividad y consumo' }),
        el('p', { className: 'nb-card-sub', text: 'Detalle por proyecto, modalidad de consumo (BYOK o incluida), tiempos y costo estimado.' })
      )
    ),
    el('div', { className: 'nb-table-wrap' },
      el('table', { className: 'nb-table' },
        el('thead', {},
          el('tr', {},
            el('th', { text: 'Fecha' }),
            el('th', { text: 'Proyecto / Asistente' }),
            el('th', { text: 'Tipo' }),
            el('th', { text: 'Modalidad' }),
            el('th', { text: 'Servicio / Modelo' }),
            el('th', { text: 'Tokens' }),
            el('th', { text: 'Costo est.' }),
            el('th', { text: 'Tiempo / Estado' })
          )
        ),
        el('tbody', {}, tableRows)
      )
    )
  );

  return el('div', { className: 'nb-form-stack' }, kpis, tableCard);
}
