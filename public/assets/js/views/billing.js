import { apiRequest, el, formatDateTime, formatUsd, showToast } from '../api.js';
import { applyBootstrap, isClientAdmin, store } from '../state.js';

const STATUS_LABELS = {
  active: 'Activa',
  trial: 'Período de prueba',
  pending_activation: 'Pendiente de activación',
  suspended: 'Suspendida',
  expired: 'Vencida',
  canceled: 'Cancelada',
  revoked: 'Revocada',
};

const AI_MODE_LABELS = {
  none: 'Solo Motor Lógico (sin IA)',
  byok: 'BYOK (tu propia API key)',
  included: 'IA incluida en el plan',
  both: 'Híbrida (BYOK + IA incluida)',
};

async function refreshBootstrap() {
  const data = await apiRequest('/api/admin/bootstrap');
  applyBootstrap(data);
}

function makeQuotaCard(title, current, limit, footnote) {
  const safeLimit = Math.max(1, Number(limit || 0));
  const pct = limit > 0 ? Math.min(100, Math.round((Number(current || 0) / safeLimit) * 100)) : 0;
  const fillClass = pct >= 95 ? 'is-full' : pct >= 75 ? 'is-warn' : '';

  return el('article', { className: 'nb-quota-card' },
    el('div', { className: 'nb-row-between' },
      el('span', { className: 'nb-label', text: title }),
      el('strong', { className: 'nb-tabular', text: Number(current || 0).toLocaleString('es-ES') + ' / ' + (limit > 0 ? Number(limit).toLocaleString('es-ES') : 'Ilimitado') })
    ),
    el('div', { className: 'nb-quota-bar' },
      el('div', { className: 'nb-quota-fill ' + fillClass, style: { width: (limit > 0 ? pct : 15) + '%' } })
    ),
    el('div', { className: 'nb-meta-line', text: footnote })
  );
}

export function renderBillingView() {
  const lic = store.license || {};
  const sub = lic.subscription || {};
  const plan = lic.plan || {};
  const usage = lic.usage || {};
  const limits = sub.limits || {};
  const features = sub.features || {};

  const root = el('div', { className: 'nb-form-stack' });

  const bannerClass = !lic.valid
    ? 'is-danger'
    : sub.status === 'trial'
      ? 'is-trial'
      : 'is-ok';

  root.appendChild(
    el('section', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h2', { className: 'nb-card-title', text: 'Licencia y suscripción: ' + (plan.name || sub.planId || 'Sin plan') }),
          el('p', {
            className: 'nb-card-sub',
            text: (store.tenant ? store.tenant.name + ' · ' : '')
              + 'Estado: ' + (STATUS_LABELS[sub.status] || sub.status || 'Sin licencia')
              + (sub.expiresAt ? ' · Vence: ' + formatDateTime(sub.expiresAt) : ''),
          })
        ),
        el('span', {
          className: 'nb-status-text ' + (lic.valid ? 'nb-status-success' : 'nb-status-danger'),
          text: lic.valid ? 'Licencia validada' : (lic.reason || 'Licencia inactiva'),
        })
      ),
      el('div', { className: 'nb-license-banner ' + bannerClass },
        el('div', {},
          el('strong', { text: 'Modalidad de IA: ' + (AI_MODE_LABELS[sub.aiMode] || sub.aiMode || 'none') }),
          el('div', {
            className: 'nb-meta-line',
            text: 'Proveedores permitidos: ' + ((sub.allowedAiProviders || []).join(', ') || 'Ninguno')
              + ' · Renovación: ' + (sub.renewalTerms || 'Mensual'),
          })
        ),
        el('div', { className: 'nb-tabular', text: 'Consumo período — BYOK: ' + Number(usage.byokTokens || 0).toLocaleString('es-ES') + ' tok · Incluida: ' + Number(usage.includedTokens || 0).toLocaleString('es-ES') + ' tok · Est.: ' + formatUsd(usage.estimatedCostUsd) })
      )
    )
  );

  root.appendChild(
    el('section', { className: 'nb-quota-grid' },
      makeQuotaCard('Proyectos', usage.projectsCount, limits.maxProjects, 'Espacios de trabajo independientes'),
      makeQuotaCard('Asistentes virtuales', usage.chatbotsCount, limits.maxChatbots, 'Chatboxes publicados o pausados'),
      makeQuotaCard('Documentos de ayuda', usage.documentsCount, limits.maxKnowledgeDocs, 'Fuentes de conocimiento'),
      makeQuotaCard('Mensajes del período', usage.messagesCount, limits.maxMessagesPerPeriod, 'Consultas procesadas en el ciclo'),
      makeQuotaCard('Tokens de IA del período', usage.totalTokens, limits.maxAiTokensPerPeriod, 'Suma BYOK + IA incluida'),
      el('article', { className: 'nb-quota-card' },
        el('span', { className: 'nb-label', text: 'Capacidades incluidas' }),
        el('div', { className: 'nb-meta-line', text: 'Personalización visual: ' + (features.custom_branding !== false ? 'Sí' : 'No') }),
        el('div', { className: 'nb-meta-line', text: 'Webhooks: ' + (features.webhooks !== false ? 'Sí' : 'No') + ' · Horarios: ' + (features.business_hours !== false ? 'Sí' : 'No') })
      )
    )
  );

  if (isClientAdmin()) {
    const members = store.teamUsers || [];
    const nameIn = el('input', { className: 'nb-input', type: 'text', placeholder: 'Nombre del operador', required: true });
    const emailIn = el('input', { className: 'nb-input', type: 'email', placeholder: 'operador@empresa.com', required: true });
    const passIn = el('input', { className: 'nb-input', type: 'password', placeholder: 'Mínimo 8 caracteres', required: true, autocomplete: 'new-password' });
    const roleSel = el('select', { className: 'nb-select' },
      el('option', { value: 'client_operator', text: 'Operador (atención de conversaciones)' }),
      el('option', { value: 'client_admin', text: 'Administrador del cliente' })
    );
    const addBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary nb-btn-sm', text: 'Agregar al equipo' });

    const teamForm = el('form', {
      className: 'nb-form-stack',
      onSubmit: async (e) => {
        e.preventDefault();
        addBtn.disabled = true;
        try {
          await apiRequest('/api/admin/team', {
            method: 'POST',
            body: {
              name: nameIn.value,
              email: emailIn.value,
              password: passIn.value,
              role: roleSel.value,
            },
          });
          nameIn.value = '';
          emailIn.value = '';
          passIn.value = '';
          await refreshBootstrap();
          showToast('Miembro agregado al equipo.');
        } catch (err) {
          showToast(err.message);
        } finally {
          addBtn.disabled = false;
        }
      },
    },
      el('div', { className: 'nb-grid-3' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Nombre' }), nameIn),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Correo electrónico' }), emailIn),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Contraseña' }), passIn)
      ),
      el('div', { className: 'nb-row-between' },
        el('div', { style: { minWidth: '240px', flex: '1 1 240px' } }, roleSel),
        addBtn
      )
    );

    const memberRows = members.map((m) =>
      el('div', { className: 'nb-list-item' },
        el('div', { className: 'nb-row-between' },
          el('div', {},
            el('strong', { text: m.name }),
            el('div', { className: 'nb-meta-line', text: m.email + ' · ' + (m.role === 'client_admin' ? 'Administrador' : 'Operador') })
          ),
          m.id === store.currentUser.id
            ? el('span', { className: 'nb-status-text nb-status-success', text: 'Tu sesión' })
            : el('button', {
                type: 'button',
                className: 'nb-btn nb-btn-sm ' + (m.status === 'active' ? 'nb-btn-danger' : ''),
                text: m.status === 'active' ? 'Suspender' : 'Activar',
                onClick: async () => {
                  try {
                    await apiRequest('/api/admin/team/' + encodeURIComponent(m.id), {
                      method: 'PATCH',
                      body: { status: m.status === 'active' ? 'suspended' : 'active' },
                    });
                    await refreshBootstrap();
                    showToast('Estado del miembro actualizado.');
                  } catch (err) {
                    showToast(err.message);
                  }
                },
              })
        )
      )
    );

    root.appendChild(
      el('section', { className: 'nb-card' },
        el('div', { className: 'nb-card-head' },
          el('div', {},
            el('h2', { className: 'nb-card-title', text: 'Equipo de trabajo' }),
            el('p', { className: 'nb-card-sub', text: 'Agrega operadores para responder conversaciones derivadas o administradores para gestionar tu cuenta.' })
          )
        ),
        teamForm,
        el('div', { className: 'nb-list', style: { marginTop: '14px' } }, memberRows)
      )
    );
  }

  return root;
}
