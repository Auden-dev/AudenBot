import { apiRequest, el, formatDateTime, formatUsd, showToast } from '../api.js';
import { applySuperadminBootstrap, notify, store } from '../state.js';

const SUB_STATUS_LABELS = {
  active: 'Activa',
  trial: 'En prueba',
  pending_activation: 'Pendiente',
  suspended: 'Suspendida',
  expired: 'Vencida',
  canceled: 'Cancelada',
  revoked: 'Revocada',
  none: 'Sin licencia',
};

const AI_MODE_LABELS = {
  none: 'Solo motor lógico (sin IA)',
  byok: 'Solo clave propia (BYOK)',
  included: 'IA incluida en plan',
  both: 'Híbrida (BYOK + Incluida)',
};

async function refreshSuperadmin() {
  const data = await apiRequest('/api/superadmin/bootstrap');
  applySuperadminBootstrap(data);
}

function statusClass(status) {
  if (status === 'active') return 'nb-status-success';
  if (status === 'trial' || status === 'pending_activation') return 'nb-status-accent';
  if (status === 'suspended' || status === 'expired') return 'nb-status-warning';
  return 'nb-status-danger';
}

export function renderSuperadminView() {
  const tab = store.ui.superadminTab || 'analytics';
  if (tab === 'clients') return renderClientsTab();
  if (tab === 'plans') return renderPlansTab();
  if (tab === 'providers') return renderProvidersTab();
  return renderAnalyticsTab();
}

function renderAnalyticsTab() {
  const sa = store.superadmin;
  const analytics = sa.analytics || {};
  const counts = analytics.licenseStatusCounts || {};
  const usage = analytics.platformUsage || {};
  const byProvider = analytics.byProvider || [];
  const logs = sa.auditLogs || [];

  const kpis = el('section', { className: 'nb-kpi-grid' },
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Clientes registrados' }),
      el('div', { className: 'nb-kpi-value', text: String(analytics.totalTenants || 0) }),
      el('div', { className: 'nb-kpi-foot', text: (analytics.activeTenants || 0) + ' activos · ' + (analytics.suspendedTenants || 0) + ' suspendidos' })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Licencias vigentes' }),
      el('div', { className: 'nb-kpi-value', text: String((counts.active || 0) + (counts.trial || 0)) }),
      el('div', { className: 'nb-kpi-foot', text: (counts.trial || 0) + ' en prueba · ' + (analytics.expiringSoonCount || 0) + ' por vencer (7d)' })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Interacciones globales' }),
      el('div', { className: 'nb-kpi-value', text: Number(usage.totalInteractions || 0).toLocaleString('es-ES') }),
      el('div', { className: 'nb-kpi-foot', text: (usage.logicInteractions || 0) + ' automáticas · ' + (usage.aiInteractions || 0) + ' IA · ' + (usage.errorCount || 0) + ' errores' })
    ),
    el('article', { className: 'nb-kpi-card' },
      el('div', { className: 'nb-kpi-label', text: 'Consumo IA (Tokens)' }),
      el('div', { className: 'nb-kpi-value', text: Number(usage.totalTokens || 0).toLocaleString('es-ES') }),
      el('div', { className: 'nb-kpi-foot', text: 'BYOK: ' + Number(usage.byokTokens || 0).toLocaleString('es-ES') + ' · Incluida: ' + Number(usage.includedTokens || 0).toLocaleString('es-ES') })
    )
  );

  const licenseSummaryCard = el('section', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h2', { className: 'nb-card-title', text: 'Estado general de licencias' }),
        el('p', { className: 'nb-card-sub', text: 'Métricas operativas agregadas sin acceso a conversaciones ni mensajes privados de clientes.' })
      ),
      el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-primary nb-btn-sm',
        text: 'Administrar clientes',
        onClick: () => {
          store.ui.superadminTab = 'clients';
          notify();
        },
      })
    ),
    el('div', { className: 'nb-grid-3' },
      ['active', 'trial', 'suspended', 'expired', 'revoked', 'canceled'].map((st) =>
        el('div', { className: 'nb-list-item' },
          el('div', { className: 'nb-row-between' },
            el('span', { className: 'nb-label', text: SUB_STATUS_LABELS[st] || st }),
            el('strong', { className: 'nb-tabular ' + statusClass(st), text: String(counts[st] || 0) })
          )
        )
      )
    )
  );

  const provTable = el('section', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h3', { className: 'nb-card-title', text: 'Rendimiento por proveedor de IA y modalidad' }),
        el('p', { className: 'nb-card-sub', text: 'Desglose técnico de solicitudes BYOK vs cuota incluida.' })
      )
    ),
    el('div', { className: 'nb-table-wrap' },
      el('table', { className: 'nb-table' },
        el('thead', {},
          el('tr', {},
            el('th', { text: 'Proveedor' }),
            el('th', { text: 'Modalidad' }),
            el('th', { text: 'Solicitudes' }),
            el('th', { text: 'Tokens' }),
            el('th', { text: 'Errores' }),
            el('th', { text: 'Latencia prom.' })
          )
        ),
        el('tbody', {},
          byProvider.length === 0
            ? el('tr', {}, el('td', { colSpan: '6', className: 'nb-meta-line', text: 'Sin tráfico de IA registrado todavía.' }))
            : byProvider.map((p) =>
                el('tr', {},
                  el('td', { className: 'nb-mono', text: p.provider }),
                  el('td', { text: p.billingMode === 'byok' ? 'BYOK cliente' : p.billingMode === 'included' ? 'Incluida en plan' : p.billingMode }),
                  el('td', { className: 'nb-tabular', text: String(p.requests) }),
                  el('td', { className: 'nb-tabular', text: Number(p.totalTokens).toLocaleString('es-ES') }),
                  el('td', { className: 'nb-tabular', text: String(p.errors) }),
                  el('td', { className: 'nb-tabular', text: p.avgLatencyMs + ' ms' })
                )
              )
        )
      )
    )
  );

  const auditCard = el('section', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h3', { className: 'nb-card-title', text: 'Bitácora de auditoría de licencias' }),
        el('p', { className: 'nb-card-sub', text: 'Registro inmutable de altas, suspensiones, renovaciones y cambios de plan.' })
      )
    ),
    el('div', { className: 'nb-table-wrap' },
      el('table', { className: 'nb-table' },
        el('thead', {},
          el('tr', {},
            el('th', { text: 'Fecha' }),
            el('th', { text: 'Cliente' }),
            el('th', { text: 'Acción' }),
            el('th', { text: 'Motivo' })
          )
        ),
        el('tbody', {},
          logs.length === 0
            ? el('tr', {}, el('td', { colSpan: '4', className: 'nb-meta-line', text: 'No hay eventos de auditoría registrados.' }))
            : logs.slice(0, 25).map((l) => {
                const t = sa.tenants.find((x) => x.id === l.tenantId);
                return el('tr', {},
                  el('td', { className: 'nb-tabular', text: formatDateTime(l.createdAt) }),
                  el('td', { text: t ? t.name : l.tenantId }),
                  el('td', { className: 'nb-mono', text: l.action }),
                  el('td', { text: l.reason || '—' })
                );
              })
        )
      )
    )
  );

  return el('div', { className: 'nb-form-stack' }, kpis, licenseSummaryCard, provTable, auditCard);
}

function renderClientsTab() {
  const sa = store.superadmin;
  const plans = sa.plans || [];
  const enriched = sa.enrichedTenants || [];
  const root = el('div', { className: 'nb-form-stack' });

  // Formulario de alta de nuevo cliente y emisión de licencia
  const companyIn = el('input', { className: 'nb-input', type: 'text', placeholder: 'Ej. Clínica Horizonte S.A.', required: true });
  const contactIn = el('input', { className: 'nb-input', type: 'email', placeholder: 'contacto@empresa.com' });
  const adminNameIn = el('input', { className: 'nb-input', type: 'text', placeholder: 'Nombre del responsable', required: true });
  const adminEmailIn = el('input', { className: 'nb-input', type: 'email', placeholder: 'admin@empresa.com', required: true });
  const adminPassIn = el('input', { className: 'nb-input', type: 'password', placeholder: 'Mínimo 8 caracteres', required: true, autocomplete: 'new-password' });
  const planSel = el('select', { className: 'nb-select' },
    plans.map((p) => el('option', { value: p.id, text: p.name + ' (' + (AI_MODE_LABELS[p.aiMode] || p.aiMode) + ')' }))
  );
  const statusSel = el('select', { className: 'nb-select' },
    el('option', { value: 'active', text: 'Activa inmediatamente' }),
    el('option', { value: 'trial', text: 'Período de prueba (Trial)' }),
    el('option', { value: 'pending_activation', text: 'Pendiente de activación' })
  );
  const daysIn = el('input', { className: 'nb-input', type: 'number', min: '1', max: '3650', value: '30' });
  const errBox = el('div', { className: 'nb-alert-error nb-hidden' });
  const createBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Dar de alta cliente y licencia' });

  const createForm = el('form', {
    className: 'nb-form-stack',
    onSubmit: async (e) => {
      e.preventDefault();
      errBox.classList.add('nb-hidden');
      createBtn.disabled = true;
      try {
        const res = await apiRequest('/api/superadmin/clients', {
          method: 'POST',
          body: {
            companyName: companyIn.value,
            contactEmail: contactIn.value || adminEmailIn.value,
            adminName: adminNameIn.value,
            adminEmail: adminEmailIn.value,
            adminPassword: adminPassIn.value,
            planId: planSel.value,
            status: statusSel.value,
            durationDays: Number(daysIn.value || 30),
            trialDays: Number(daysIn.value || 14),
          },
        });
        companyIn.value = '';
        contactIn.value = '';
        adminNameIn.value = '';
        adminEmailIn.value = '';
        adminPassIn.value = '';
        store.ui.selectedTenantId = res.tenant.id;
        await refreshSuperadmin();
        showToast('Cliente creado y licencia emitida correctamente.');
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove('nb-hidden');
      } finally {
        createBtn.disabled = false;
      }
    },
  },
    errBox,
    el('div', { className: 'nb-form-row' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Empresa / Cliente' }), companyIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Correo de contacto comercial' }), contactIn)
    ),
    el('div', { className: 'nb-grid-3' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Nombre administrador cliente' }), adminNameIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Correo de acceso' }), adminEmailIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Contraseña inicial' }), adminPassIn)
    ),
    el('div', { className: 'nb-grid-3' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Plan asignado' }), planSel),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Estado de licencia' }), statusSel),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Vigencia inicial (días)' }), daysIn)
    ),
    el('div', { style: { display: 'flex', justifyContent: 'flex-end' } }, createBtn)
  );

  root.appendChild(
    el('section', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h2', { className: 'nb-card-title', text: 'Registrar nuevo cliente' }),
          el('p', { className: 'nb-card-sub', text: 'Crea un espacio privado aislado para el cliente, su usuario administrador y su licencia inicial.' })
        )
      ),
      createForm
    )
  );

  // Directorio de clientes y licencias
  const dirCard = el('section', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h2', { className: 'nb-card-title', text: 'Clientes y licencias (' + enriched.length + ')' }),
        el('p', { className: 'nb-card-sub', text: 'Selecciona un cliente para suspender, renovar, autorizar o ajustar sus límites y permisos de IA.' })
      )
    ),
    el('div', { className: 'nb-table-wrap' },
      el('table', { className: 'nb-table' },
        el('thead', {},
          el('tr', {},
            el('th', { text: 'Cliente' }),
            el('th', { text: 'Plan y modalidad' }),
            el('th', { text: 'Estado licencia' }),
            el('th', { text: 'Vencimiento' }),
            el('th', { text: 'Recursos' }),
            el('th', { text: 'Consumo' }),
            el('th', { text: 'Gestión' })
          )
        ),
        el('tbody', {},
          enriched.length === 0
            ? el('tr', {}, el('td', { colSpan: '7', className: 'nb-meta-line', text: 'No hay clientes registrados aún.' }))
            : enriched.map((row) => {
                const t = row.tenant;
                const sub = row.subscription;
                const rc = row.resourceCounts || {};
                const us = row.usageStats || {};
                const plan = plans.find((p) => p.id === (sub && sub.planId));
                const subSt = sub ? sub.status : 'none';
                return el('tr', {},
                  el('td', {},
                    el('strong', { text: t.name }),
                    el('div', { className: 'nb-meta-line', text: t.contactEmail || t.slug }),
                    t.status === 'suspended' ? el('div', { className: 'nb-status-text nb-status-danger', text: 'Cuenta suspendida' }) : null
                  ),
                  el('td', {},
                    el('div', { text: plan ? plan.name : (sub ? sub.planId : '—') }),
                    el('div', { className: 'nb-meta-line', text: sub ? (AI_MODE_LABELS[sub.aiMode] || sub.aiMode) : '' })
                  ),
                  el('td', {},
                    el('span', { className: 'nb-status-text ' + statusClass(subSt), text: SUB_STATUS_LABELS[subSt] || subSt })
                  ),
                  el('td', { className: 'nb-tabular', text: sub && sub.expiresAt ? formatDateTime(sub.expiresAt) : 'Sin expiración' }),
                  el('td', { className: 'nb-tabular', text: (rc.projectsCount || 0) + ' proy · ' + (rc.chatbotsCount || 0) + ' bots · ' + (rc.documentsCount || 0) + ' docs' }),
                  el('td', { className: 'nb-tabular', text: Number(us.interactions || 0) + ' msgs · ' + Number(us.totalTokens || 0).toLocaleString('es-ES') + ' tok' }),
                  el('td', {},
                    el('button', {
                      type: 'button',
                      className: 'nb-btn nb-btn-sm' + (store.ui.selectedTenantId === t.id ? ' nb-btn-primary' : ''),
                      text: store.ui.selectedTenantId === t.id ? 'Editando' : 'Gestionar',
                      onClick: () => {
                        store.ui.selectedTenantId = store.ui.selectedTenantId === t.id ? null : t.id;
                        notify();
                      },
                    })
                  )
                );
              })
        )
      )
    )
  );
  root.appendChild(dirCard);

  if (store.ui.selectedTenantId) {
    const selectedRow = enriched.find((r) => r.tenant.id === store.ui.selectedTenantId);
    if (selectedRow) {
      root.appendChild(renderTenantLicenseEditor(selectedRow, plans));
    }
  }

  return root;
}

function renderTenantLicenseEditor(row, plans) {
  const t = row.tenant;
  const sub = row.subscription;
  const admins = (store.superadmin.clientUsers || []).filter((u) => u.tenantId === t.id);

  const toggleTenantBtn = el('button', {
    type: 'button',
    className: 'nb-btn nb-btn-sm ' + (t.status === 'active' ? 'nb-btn-danger' : 'nb-btn-primary'),
    text: t.status === 'active' ? 'Suspender cuenta' : 'Reactivar cuenta',
    onClick: async () => {
      toggleTenantBtn.disabled = true;
      try {
        await apiRequest('/api/superadmin/tenants/' + encodeURIComponent(t.id), {
          method: 'PATCH',
          body: { status: t.status === 'active' ? 'suspended' : 'active' },
        });
        await refreshSuperadmin();
        showToast('Estado de cuenta actualizado.');
      } catch (err) {
        showToast(err.message);
      } finally {
        toggleTenantBtn.disabled = false;
      }
    },
  });

  if (!sub) {
    return el('section', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {}, el('h3', { className: 'nb-card-title', text: t.name })),
        toggleTenantBtn
      ),
      el('p', { className: 'nb-meta-line', text: 'Este cliente no tiene una suscripción asociada.' })
    );
  }

  const runSubAction = async (action, extraBody = {}) => {
    try {
      await apiRequest('/api/superadmin/subscriptions/' + encodeURIComponent(sub.id), {
        method: 'PATCH',
        body: Object.assign({ action }, extraBody),
      });
      await refreshSuperadmin();
      showToast('Licencia actualizada y caché invalidada.');
    } catch (err) {
      showToast(err.message);
    }
  };

  const quickActions = el('div', { className: 'nb-btn-group' },
    el('button', { type: 'button', className: 'nb-btn nb-btn-primary nb-btn-sm', text: 'Activar licencia', onClick: () => runSubAction('activate', { reason: 'Activación manual desde consola' }) }),
    el('button', { type: 'button', className: 'nb-btn nb-btn-sm', text: 'Renovar +30 días', onClick: () => runSubAction('renew', { extendDays: 30, reason: 'Renovación de 30 días' }) }),
    el('button', { type: 'button', className: 'nb-btn nb-btn-danger nb-btn-sm', text: 'Suspender licencia', onClick: () => runSubAction('suspend', { reason: 'Suspensión administrativa' }) }),
    el('button', { type: 'button', className: 'nb-btn nb-btn-danger nb-btn-sm', text: 'Revocar', onClick: () => runSubAction('revoke', { reason: 'Revocación de licencia' }) })
  );

  const planSel = el('select', { className: 'nb-select' },
    plans.map((p) => el('option', { value: p.id, text: p.name, selected: sub.planId === p.id }))
  );
  const changePlanBtn = el('button', {
    type: 'button',
    className: 'nb-btn nb-btn-sm',
    text: 'Aplicar cambio de plan',
    onClick: () => runSubAction('change_plan', { planId: planSel.value, reason: 'Cambio de plan desde consola' }),
  });

  const lim = sub.limits || {};
  const feat = sub.features || {};

  const aiModeSel = el('select', { className: 'nb-select' },
    ['none', 'byok', 'included', 'both'].map((m) =>
      el('option', { value: m, text: AI_MODE_LABELS[m] || m, selected: sub.aiMode === m })
    )
  );
  const provIn = el('input', { className: 'nb-input', type: 'text', value: (sub.allowedAiProviders || []).join(', '), placeholder: 'gemini, openai, anthropic, ollama' });
  const modelsIn = el('input', { className: 'nb-input', type: 'text', value: (sub.allowedAiModels || []).join(', '), placeholder: 'Vacío = todos los modelos del proveedor' });
  const maxProjIn = el('input', { className: 'nb-input', type: 'number', min: '1', value: String(lim.maxProjects || 1) });
  const maxBotIn = el('input', { className: 'nb-input', type: 'number', min: '1', value: String(lim.maxChatbots || 1) });
  const maxDocsIn = el('input', { className: 'nb-input', type: 'number', min: '1', value: String(lim.maxKnowledgeDocs || 10) });
  const maxMsgIn = el('input', { className: 'nb-input', type: 'number', min: '50', value: String(lim.maxMessagesPerPeriod || 1000) });
  const maxTokIn = el('input', { className: 'nb-input', type: 'number', min: '0', value: String(lim.maxAiTokensPerPeriod || 100000) });
  const termsIn = el('input', { className: 'nb-input', type: 'text', value: sub.renewalTerms || 'Mensual' });
  const reasonIn = el('input', { className: 'nb-input', type: 'text', placeholder: 'Motivo del ajuste (auditoría)' });

  const fBranding = el('input', { type: 'checkbox', checked: feat.custom_branding !== false });
  const fWebhooks = el('input', { type: 'checkbox', checked: feat.webhooks !== false });
  const fRag = el('input', { type: 'checkbox', checked: feat.rag !== false });
  const fHours = el('input', { type: 'checkbox', checked: feat.business_hours !== false });

  const saveOverridesBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Guardar límites y permisos del cliente' });
  const overrideForm = el('form', {
    className: 'nb-form-stack nb-section-divider',
    onSubmit: async (e) => {
      e.preventDefault();
      saveOverridesBtn.disabled = true;
      await runSubAction('update', {
        aiMode: aiModeSel.value,
        allowedAiProviders: provIn.value,
        allowedAiModels: modelsIn.value,
        limits: {
          maxProjects: Number(maxProjIn.value),
          maxChatbots: Number(maxBotIn.value),
          maxKnowledgeDocs: Number(maxDocsIn.value),
          maxMessagesPerPeriod: Number(maxMsgIn.value),
          maxAiTokensPerPeriod: Number(maxTokIn.value),
        },
        features: {
          custom_branding: fBranding.checked,
          webhooks: fWebhooks.checked,
          rag: fRag.checked,
          business_hours: fHours.checked,
        },
        renewalTerms: termsIn.value,
        reason: reasonIn.value || 'Ajuste personalizado de permisos y cuotas',
      });
      saveOverridesBtn.disabled = false;
    },
  },
    el('div', { className: 'nb-section-subtitle', text: 'Permisos de IA y límites personalizados de esta licencia' }),
    el('div', { className: 'nb-grid-3' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Modalidad de IA' }), aiModeSel),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Proveedores autorizados' }), provIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Modelos restringidos (opcional)' }), modelsIn)
    ),
    el('div', { className: 'nb-grid-3' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Máx. proyectos' }), maxProjIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Máx. chatbots' }), maxBotIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Máx. documentos RAG' }), maxDocsIn)
    ),
    el('div', { className: 'nb-grid-3' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Mensajes por período' }), maxMsgIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Tokens IA por período' }), maxTokIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Condición de renovación' }), termsIn)
    ),
    el('div', { className: 'nb-btn-group' },
      el('label', { className: 'nb-checkbox-row' }, fBranding, 'Personalización visual'),
      el('label', { className: 'nb-checkbox-row' }, fWebhooks, 'Webhooks'),
      el('label', { className: 'nb-checkbox-row' }, fRag, 'Base de conocimiento'),
      el('label', { className: 'nb-checkbox-row' }, fHours, 'Horarios de atención')
    ),
    el('div', { className: 'nb-form-row', style: { alignItems: 'end' } },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Motivo del cambio' }), reasonIn),
      el('div', { style: { display: 'flex', justifyContent: 'flex-end' } }, saveOverridesBtn)
    )
  );

  return el('section', { className: 'nb-card' },
    el('div', { className: 'nb-card-head' },
      el('div', {},
        el('h3', { className: 'nb-card-title', text: 'Gestión de cliente: ' + t.name }),
        el('p', {
          className: 'nb-meta-line',
          text: 'Licencia ' + (SUB_STATUS_LABELS[sub.status] || sub.status)
            + ' · Vence: ' + (sub.expiresAt ? formatDateTime(sub.expiresAt) : 'Sin expiración')
            + (admins.length ? ' · Admin: ' + admins.map((a) => a.email).join(', ') : ''),
        })
      ),
      toggleTenantBtn
    ),
    el('div', { className: 'nb-row-between', style: { marginBottom: '12px' } },
      quickActions,
      el('div', { className: 'nb-btn-group' }, planSel, changePlanBtn)
    ),
    overrideForm
  );
}

function renderPlansTab() {
  const plans = store.superadmin.plans || [];
  const root = el('div', { className: 'nb-form-stack' });

  const nameIn = el('input', { className: 'nb-input', type: 'text', placeholder: 'Ej. Plan Growth', required: true });
  const descIn = el('input', { className: 'nb-input', type: 'text', placeholder: 'Descripción comercial del plan' });
  const priceIn = el('input', { className: 'nb-input', type: 'number', step: '0.01', min: '0', value: '39' });
  const durIn = el('input', { className: 'nb-input', type: 'number', min: '1', value: '30' });
  const aiModeSel = el('select', { className: 'nb-select' },
    ['byok', 'included', 'both', 'none'].map((m) => el('option', { value: m, text: AI_MODE_LABELS[m] || m }))
  );
  const provIn = el('input', { className: 'nb-input', type: 'text', value: 'gemini, openai' });
  const maxProjIn = el('input', { className: 'nb-input', type: 'number', min: '1', value: '3' });
  const maxBotIn = el('input', { className: 'nb-input', type: 'number', min: '1', value: '5' });
  const maxMsgsIn = el('input', { className: 'nb-input', type: 'number', min: '50', value: '5000' });
  const maxTokIn = el('input', { className: 'nb-input', type: 'number', min: '0', value: '500000' });
  const maxDocsIn = el('input', { className: 'nb-input', type: 'number', min: '1', value: '30' });
  const submitBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Crear plan' });

  const createPlanForm = el('form', {
    className: 'nb-form-stack',
    onSubmit: async (e) => {
      e.preventDefault();
      submitBtn.disabled = true;
      try {
        await apiRequest('/api/superadmin/plans', {
          method: 'POST',
          body: {
            name: nameIn.value,
            description: descIn.value,
            priceMonthlyUsd: Number(priceIn.value),
            durationDays: Number(durIn.value),
            aiMode: aiModeSel.value,
            allowedAiProviders: provIn.value,
            maxProjects: Number(maxProjIn.value),
            maxChatbots: Number(maxBotIn.value),
            maxMessagesPerPeriod: Number(maxMsgsIn.value),
            maxAiTokensPerPeriod: Number(maxTokIn.value),
            maxKnowledgeDocs: Number(maxDocsIn.value),
          },
        });
        nameIn.value = '';
        descIn.value = '';
        await refreshSuperadmin();
        showToast('Plan creado correctamente.');
      } catch (err) {
        showToast(err.message);
      } finally {
        submitBtn.disabled = false;
      }
    },
  },
    el('div', { className: 'nb-form-row' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Nombre del plan' }), nameIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Descripción' }), descIn)
    ),
    el('div', { className: 'nb-grid-3' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Precio mensual (USD)' }), priceIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Duración base (días)' }), durIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Modalidad IA' }), aiModeSel)
    ),
    el('div', { className: 'nb-grid-3' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Proveedores permitidos' }), provIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Máx. proyectos' }), maxProjIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Máx. chatbots' }), maxBotIn)
    ),
    el('div', { className: 'nb-grid-3' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Mensajes / período' }), maxMsgsIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Tokens IA / período' }), maxTokIn),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Documentos máx.' }), maxDocsIn)
    ),
    el('div', { style: { display: 'flex', justifyContent: 'flex-end' } }, submitBtn)
  );

  root.appendChild(
    el('section', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h2', { className: 'nb-card-title', text: 'Crear plan comercial' }),
          el('p', { className: 'nb-card-sub', text: 'Los cambios futuros en un plan no alteran suscripciones vigentes salvo cambio explícito.' })
        )
      ),
      createPlanForm
    )
  );

  const cards = plans.map((p) => {
    const pPrice = el('input', { className: 'nb-input', type: 'number', step: '0.01', value: String(p.priceMonthlyUsd) });
    const pMsgs = el('input', { className: 'nb-input', type: 'number', value: String(p.maxMessagesPerPeriod) });
    const pToks = el('input', { className: 'nb-input', type: 'number', value: String(p.maxAiTokensPerPeriod) });
    const pMode = el('select', { className: 'nb-select' },
      ['none', 'byok', 'included', 'both'].map((m) => el('option', { value: m, text: AI_MODE_LABELS[m] || m, selected: p.aiMode === m }))
    );
    const savePlanBtn = el('button', {
      type: 'button',
      className: 'nb-btn nb-btn-sm',
      text: 'Actualizar plantilla',
      onClick: async () => {
        savePlanBtn.disabled = true;
        try {
          await apiRequest('/api/superadmin/plans/' + encodeURIComponent(p.id), {
            method: 'PATCH',
            body: {
              priceMonthlyUsd: Number(pPrice.value),
              maxMessagesPerPeriod: Number(pMsgs.value),
              maxAiTokensPerPeriod: Number(pToks.value),
              aiMode: pMode.value,
            },
          });
          await refreshSuperadmin();
          showToast('Plan actualizado para futuras altas.');
        } catch (err) {
          showToast(err.message);
        } finally {
          savePlanBtn.disabled = false;
        }
      },
    });

    return el('article', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h3', { className: 'nb-card-title', text: p.name }),
          el('p', { className: 'nb-meta-line', text: p.description || p.code })
        ),
        el('strong', { className: 'nb-tabular', text: formatUsd(p.priceMonthlyUsd) + ' / ' + p.durationDays + ' días' })
      ),
      el('div', { className: 'nb-meta-line', style: { marginBottom: '12px' } },
        'Límites base: ' + p.maxProjects + ' proy · ' + p.maxChatbots + ' bots · ' + p.maxKnowledgeDocs + ' docs · Proveedores: ' + (p.allowedAiProviders || []).join(', ')
      ),
      el('div', { className: 'nb-grid-3' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Precio (USD)' }), pPrice),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Mensajes / período' }), pMsgs),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Tokens IA / período' }), pToks)
      ),
      el('div', { className: 'nb-row-between', style: { marginTop: '12px' } },
        el('div', { style: { minWidth: '220px', flex: '1 1 220px' } }, pMode),
        savePlanBtn
      )
    );
  });

  root.appendChild(el('div', { className: 'nb-form-stack' }, cards));
  return root;
}

function renderProvidersTab() {
  const providers = store.superadmin.globalProviders || [];
  const plans = store.superadmin.plans || [];
  const root = el('div', { className: 'nb-form-stack' });

  root.appendChild(
    el('section', { className: 'nb-card' },
      el('h2', { className: 'nb-card-title', text: 'Proveedores globales de IA (Plan Incluido)' }),
      el('p', { className: 'nb-card-sub', text: 'Configura las credenciales maestras cifradas para clientes con modalidad de IA incluida. Estas claves nunca son visibles para los clientes.' })
    )
  );

  const cards = providers.map((gp) => {
    const enabledCheck = el('input', { type: 'checkbox', checked: Boolean(gp.isEnabled) });
    const keyInput = el('input', {
      className: 'nb-input nb-mono',
      type: 'password',
      placeholder: gp.hasGlobalKey ? 'Configurada (' + gp.maskedHint + ') · escribe para reemplazar' : 'Ingresa API key o URL de endpoint',
      autocomplete: 'new-password',
    });
    const modelInput = el('input', { className: 'nb-input', type: 'text', value: gp.defaultModel || '' });
    const modelsInput = el('input', { className: 'nb-input', type: 'text', value: (gp.availableModels || []).join(', ') });
    const maxTokInput = el('input', { className: 'nb-input', type: 'number', min: '64', max: '8192', value: String(gp.maxTokensLimit || 2048) });
    const plansInput = el('input', {
      className: 'nb-input',
      type: 'text',
      value: (gp.allowedPlanIds || []).join(', '),
      placeholder: 'Vacío = todos los planes · IDs: ' + plans.map((p) => p.id).join(', '),
    });

    const testBtn = el('button', {
      type: 'button',
      className: 'nb-btn nb-btn-sm',
      text: 'Validar conexión',
      onClick: async () => {
        testBtn.disabled = true;
        try {
          const body = { model: modelInput.value };
          if (keyInput.value.trim() !== '') body.apiKey = keyInput.value.trim();
          const res = await apiRequest('/api/superadmin/providers/' + encodeURIComponent(gp.provider) + '/test', {
            method: 'POST',
            body,
          });
          await refreshSuperadmin();
          showToast((res.result && res.result.message) || 'Conexión verificada.');
        } catch (err) {
          await refreshSuperadmin();
          showToast(err.message);
        } finally {
          testBtn.disabled = false;
        }
      },
    });

    const saveBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary nb-btn-sm', text: 'Guardar proveedor' });

    const form = el('form', {
      className: 'nb-form-stack',
      onSubmit: async (e) => {
        e.preventDefault();
        saveBtn.disabled = true;
        try {
          const body = {
            isEnabled: enabledCheck.checked,
            defaultModel: modelInput.value,
            availableModels: modelsInput.value,
            maxTokensLimit: Number(maxTokInput.value),
            allowedPlanIds: plansInput.value,
          };
          if (keyInput.value.trim() !== '') body.apiKey = keyInput.value.trim();

          await apiRequest('/api/superadmin/providers/' + encodeURIComponent(gp.provider), {
            method: 'PATCH',
            body,
          });
          keyInput.value = '';
          await refreshSuperadmin();
          showToast('Proveedor global actualizado.');
        } catch (err) {
          showToast(err.message);
        } finally {
          saveBtn.disabled = false;
        }
      },
    },
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Credencial global cifrada' }), keyInput),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Modelo predeterminado' }), modelInput)
      ),
      el('div', { className: 'nb-grid-3' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Modelos habilitados (coma)' }), modelsInput),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Tope máximo tokens / respuesta' }), maxTokInput),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Planes autorizados (IDs)' }), plansInput)
      ),
      el('div', { className: 'nb-row-between' },
        el('label', { className: 'nb-checkbox-row' }, enabledCheck, 'Habilitado para modalidad IA incluida'),
        el('div', { className: 'nb-btn-group' }, testBtn, saveBtn)
      )
    );

    return el('article', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h3', { className: 'nb-card-title', text: gp.displayName }),
          el('p', {
            className: 'nb-meta-line',
            text: (gp.hasGlobalKey ? 'Clave activa (' + gp.keySource + ' · ' + gp.maskedHint + ')' : 'Sin credencial configurada')
              + (gp.lastCheckedAt ? ' · Última verificación: ' + formatDateTime(gp.lastCheckedAt) : '')
              + (gp.lastError ? ' · Error: ' + gp.lastError : ''),
          })
        ),
        el('span', { className: 'nb-status-text ' + (gp.isEnabled ? 'nb-status-success' : 'nb-status-muted'), text: gp.isEnabled ? 'Disponible' : 'Deshabilitado' })
      ),
      form
    );
  });

  root.appendChild(el('div', { className: 'nb-form-stack' }, cards));
  return root;
}
