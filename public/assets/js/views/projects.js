import { apiRequest, clearNode, el, showToast } from '../api.js';
import { applyBootstrap, getScopedFilters, isClientAdmin, notify, store } from '../state.js';

let editingBotId = null;

const FONT_OPTIONS = [
  'DM Sans',
  'Plus Jakarta Sans',
  'Inter',
  'Roboto',
  'Merriweather',
  'JetBrains Mono',
  'system-ui',
];

const RADIUS_OPTIONS = [
  { value: 'rounded', label: 'Redondeado' },
  { value: 'soft', label: 'Suave' },
  { value: 'square', label: 'Recto' },
];

const POSITION_OPTIONS = [
  { value: 'right', label: 'Inferior derecha' },
  { value: 'left', label: 'Inferior izquierda' },
];

const STATUS_OPTIONS = [
  { value: 'active', label: 'Activo' },
  { value: 'maintenance', label: 'En mantenimiento' },
  { value: 'inactive', label: 'Desactivado' },
];

const STATUS_LABELS = {
  active: 'Activo',
  maintenance: 'En mantenimiento',
  inactive: 'Desactivado',
};

const TIMEZONE_OPTIONS = [
  'UTC',
  'America/Mexico_City',
  'America/Bogota',
  'America/Lima',
  'America/Santiago',
  'America/Argentina/Buenos_Aires',
  'America/New_York',
  'Europe/Madrid',
];

const DAYS_OF_WEEK = [
  { key: 'mon', label: 'Lunes' },
  { key: 'tue', label: 'Martes' },
  { key: 'wed', label: 'Miércoles' },
  { key: 'thu', label: 'Jueves' },
  { key: 'fri', label: 'Viernes' },
  { key: 'sat', label: 'Sábado' },
  { key: 'sun', label: 'Domingo' },
];

async function refreshBootstrap() {
  const data = await apiRequest('/api/admin/bootstrap');
  applyBootstrap(data);
}

function getLicenseContext() {
  const sub = (store.license && store.license.subscription) || {};
  const aiMode = sub.aiMode || 'byok';
  const catalogKeys = Object.keys(store.providersCatalog || {});
  const baseProviders = catalogKeys.length > 0 ? catalogKeys : ['gemini', 'openai', 'anthropic', 'ollama'];
  const allowedProviders = Array.isArray(sub.allowedAiProviders) && sub.allowedAiProviders.length > 0
    ? sub.allowedAiProviders
    : baseProviders;
  const allowedModels = Array.isArray(sub.allowedAiModels) ? sub.allowedAiModels : [];
  return { sub, aiMode, allowedProviders, allowedModels };
}

function getSuggestedModel(provider, allowedModels) {
  const catalog = store.providersCatalog && store.providersCatalog[provider];
  const catalogModels = catalog && Array.isArray(catalog.models) ? catalog.models : [];
  if (allowedModels.length > 0) {
    const match = catalogModels.find((m) => allowedModels.includes(m));
    if (match) return match;
    return allowedModels[0];
  }
  return (catalog && catalog.default_model) || catalogModels[0] || '';
}

function getBillingPrefOptions(aiMode) {
  if (aiMode === 'byok') {
    return [{ value: 'byok', label: 'Mi API key (BYOK)' }];
  }
  if (aiMode === 'included') {
    return [{ value: 'included', label: 'IA incluida en el plan' }];
  }
  if (aiMode === 'both') {
    return [
      { value: 'auto', label: 'Automático (BYOK propio o IA incluida)' },
      { value: 'byok', label: 'Solo mi API key (BYOK)' },
      { value: 'included', label: 'Solo IA incluida en el plan' },
    ];
  }
  return [{ value: 'auto', label: 'IA no disponible en este plan' }];
}

function resizeImageToDataUri(file, maxSize = 160) {
  return new Promise((resolve, reject) => {
    const allowed = ['image/png', 'image/jpeg', 'image/webp'];
    if (!allowed.includes(file.type)) {
      reject(new Error('Formato no compatible. Usa una imagen PNG, JPG o WEBP.'));
      return;
    }
    const reader = new FileReader();
    reader.onerror = () => reject(new Error('No se pudo leer el archivo seleccionado.'));
    reader.onload = () => {
      const img = new Image();
      img.onerror = () => reject(new Error('El archivo no es una imagen válida.'));
      img.onload = () => {
        const scale = Math.min(1, maxSize / Math.max(img.width || maxSize, img.height || maxSize));
        const w = Math.max(1, Math.round(img.width * scale));
        const h = Math.max(1, Math.round(img.height * scale));
        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d');
        if (!ctx) {
          reject(new Error('No se pudo procesar la imagen.'));
          return;
        }
        ctx.drawImage(img, 0, 0, w, h);
        const outType = file.type === 'image/jpeg' ? 'image/jpeg' : 'image/png';
        const dataUri = outType === 'image/jpeg'
          ? canvas.toDataURL('image/jpeg', 0.88)
          : canvas.toDataURL('image/png');
        resolve(dataUri);
      };
      img.src = String(reader.result || '');
    };
    reader.readAsDataURL(file);
  });
}

function makeColorPickerField(label, initialHex) {
  let currentHex = initialHex || '#2563EB';
  const hexLabel = el('span', { className: 'nb-color-hex', text: currentHex.toUpperCase() });
  const picker = el('input', {
    className: 'nb-color-picker',
    type: 'color',
    value: currentHex,
    'aria-label': label,
  });
  picker.addEventListener('input', () => {
    currentHex = picker.value;
    hexLabel.textContent = currentHex.toUpperCase();
  });
  const node = el('div', { className: 'nb-color-item' },
    el('span', { className: 'nb-label', text: label }),
    el('div', { className: 'nb-color-control' }, picker, hexLabel)
  );
  return {
    node,
    getValue: () => currentHex,
  };
}

export function renderProjectsView() {
  const scoped = getScopedFilters();
  const root = el('div', { className: 'nb-form-stack' });
  const canManage = isClientAdmin();
  const licCtx = getLicenseContext();
  const aiPermittedByPlan = licCtx.aiMode !== 'none';

  if (canManage) {
    const projNameInput = el('input', { className: 'nb-input', type: 'text', placeholder: 'Nombre de tu proyecto o marca', required: true });
    const projIndustryInput = el('input', { className: 'nb-input', type: 'text', placeholder: 'Ej. Comercio, Salud, Servicios', value: 'General' });
    const projDomainsInput = el('input', { className: 'nb-input', type: 'text', placeholder: 'midominio.com, *.midominio.com', value: 'localhost, 127.0.0.1' });
    const projDescInput = el('input', { className: 'nb-input', type: 'text', placeholder: 'Descripción breve del proyecto' });
    const projAiCheckbox = el('input', { type: 'checkbox', checked: aiPermittedByPlan, disabled: !aiPermittedByPlan });
    const projErrBox = el('div', { className: 'nb-alert-error nb-hidden' });
    const projSubmitBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Crear proyecto y asistente' });

    const createProjectForm = el('form', {
      className: 'nb-form-stack',
      onSubmit: async (e) => {
        e.preventDefault();
        projErrBox.classList.add('nb-hidden');
        projSubmitBtn.disabled = true;
        try {
          await apiRequest('/api/admin/projects', {
            method: 'POST',
            body: {
              name: projNameInput.value,
              industry: projIndustryInput.value,
              authorizedDomains: projDomainsInput.value,
              description: projDescInput.value,
              createInitialBot: true,
              initialBotAiEnabled: aiPermittedByPlan && projAiCheckbox.checked,
            },
          });
          await refreshBootstrap();
          projNameInput.value = '';
          projDescInput.value = '';
          showToast('Proyecto y asistente creados correctamente.');
        } catch (err) {
          projErrBox.textContent = err.message;
          projErrBox.classList.remove('nb-hidden');
        } finally {
          projSubmitBtn.disabled = false;
        }
      },
    },
      projErrBox,
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Nombre del proyecto' }), projNameInput),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Rubro' }), projIndustryInput)
      ),
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Sitios web autorizados' }), projDomainsInput),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Descripción' }), projDescInput)
      ),
      el('div', { className: 'nb-row-between' },
        el('label', { className: 'nb-checkbox-row' },
          projAiCheckbox,
          aiPermittedByPlan ? 'Activar asistencia con IA' : 'Solo respuestas automáticas (según tu plan)'
        ),
        projSubmitBtn
      )
    );

    const hasProjects = store.projects.length > 0;
    const botProjectSel = el('select', { className: 'nb-select', disabled: !hasProjects },
      hasProjects
        ? store.projects.map((p) => el('option', { value: p.id, text: p.name }))
        : [el('option', { value: '', text: 'Crea primero un proyecto' })]
    );
    if (hasProjects && store.ui.selectedProjectId !== 'all') {
      botProjectSel.value = store.ui.selectedProjectId;
    }
    const botNameInput = el('input', { className: 'nb-input', type: 'text', placeholder: 'Ej. Soporte Postventa', required: true, disabled: !hasProjects });
    const botWelcomeInput = el('input', { className: 'nb-input', type: 'text', value: 'Hola, ¿cómo puedo ayudarte hoy?', disabled: !hasProjects });
    const botFontSel = el('select', { className: 'nb-select', disabled: !hasProjects },
      FONT_OPTIONS.map((f) => el('option', { value: f, text: f === 'system-ui' ? 'Sistema predeterminada' : f }))
    );
    const botColorInput = el('input', { className: 'nb-color-picker', type: 'color', value: '#2563EB', disabled: !hasProjects, 'aria-label': 'Color principal del asistente' });
    const botAiCheck = el('input', { type: 'checkbox', checked: aiPermittedByPlan, disabled: !hasProjects || !aiPermittedByPlan });
    const botErrBox = el('div', { className: 'nb-alert-error nb-hidden' });
    const botSubmitBtn = el('button', { type: 'submit', className: 'nb-btn', text: 'Añadir asistente', disabled: !hasProjects });

    const defaultProvider = licCtx.allowedProviders[0] || 'gemini';
    const defaultModel = getSuggestedModel(defaultProvider, licCtx.allowedModels);

    const createBotForm = el('form', {
      className: 'nb-form-stack',
      onSubmit: async (e) => {
        e.preventDefault();
        if (!hasProjects) return;
        botErrBox.classList.add('nb-hidden');
        botSubmitBtn.disabled = true;
        try {
          const useAi = aiPermittedByPlan && botAiCheck.checked;
          await apiRequest('/api/admin/chatbots', {
            method: 'POST',
            body: {
              projectId: botProjectSel.value,
              name: botNameInput.value,
              welcomeMessage: botWelcomeInput.value,
              fontFamily: botFontSel.value,
              primaryColor: botColorInput.value,
              aiEnabled: useAi,
              aiProvider: useAi ? defaultProvider : 'none',
              aiModel: useAi ? defaultModel : 'none',
            },
          });
          await refreshBootstrap();
          botNameInput.value = '';
          showToast('Nuevo asistente creado.');
        } catch (err) {
          botErrBox.textContent = err.message;
          botErrBox.classList.remove('nb-hidden');
        } finally {
          botSubmitBtn.disabled = false;
        }
      },
    },
      botErrBox,
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Proyecto' }), botProjectSel),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Nombre del asistente' }), botNameInput)
      ),
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Tipografía inicial' }), botFontSel),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Color principal' }), botColorInput)
      ),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Mensaje de bienvenida' }), botWelcomeInput),
      el('div', { className: 'nb-row-between' },
        el('label', { className: 'nb-checkbox-row' },
          botAiCheck,
          aiPermittedByPlan ? 'Permitir respuestas con IA' : 'Solo motor lógico en este plan'
        ),
        botSubmitBtn
      )
    );

    root.appendChild(
      el('section', { className: 'nb-grid-2' },
        el('article', { className: 'nb-card' },
          el('div', { className: 'nb-card-head' },
            el('div', {},
              el('h2', { className: 'nb-card-title', text: 'Nuevo proyecto' }),
              el('p', { className: 'nb-card-sub', text: 'Cada proyecto administra sus propios asistentes, base de conocimiento y dominios.' })
            )
          ),
          createProjectForm
        ),
        el('article', { className: 'nb-card' },
          el('div', { className: 'nb-card-head' },
            el('div', {},
              el('h2', { className: 'nb-card-title', text: 'Nuevo asistente' }),
              el('p', { className: 'nb-card-sub', text: 'Crea un chatbox independiente dentro de un proyecto existente.' })
            )
          ),
          createBotForm
        )
      )
    );
  }

  if (scoped.projects.length === 0) {
    root.appendChild(
      el('section', { className: 'nb-card' },
        el('h3', { className: 'nb-card-title', text: 'Sin proyectos creados' }),
        el('p', {
          className: 'nb-card-sub',
          text: canManage
            ? 'Crea tu primer proyecto arriba para configurar y personalizar tu primer chatbox.'
            : 'El administrador de tu cuenta aún no ha creado proyectos.',
        })
      )
    );
    return root;
  }

  const projectsCards = scoped.projects.map((p) => {
    const bots = store.chatbots.filter((b) => b.projectId === p.id);
    const domainInput = el('input', {
      className: 'nb-input',
      type: 'text',
      value: (p.authorizedDomains || []).join(', '),
      disabled: !canManage,
      'aria-label': 'Sitios web autorizados de ' + p.name,
    });
    const saveDomainsBtn = canManage
      ? el('button', {
          type: 'button',
          className: 'nb-btn nb-btn-sm',
          text: 'Guardar sitios',
          onClick: async () => {
            saveDomainsBtn.disabled = true;
            try {
              await apiRequest('/api/admin/projects/' + encodeURIComponent(p.id), {
                method: 'PATCH',
                body: { authorizedDomains: domainInput.value },
              });
              await refreshBootstrap();
              showToast('Dominios autorizados actualizados.');
            } catch (err) {
              showToast(err.message);
            } finally {
              saveDomainsBtn.disabled = false;
            }
          },
        })
      : null;

    const delBtn = canManage
      ? el('button', {
          type: 'button',
          className: 'nb-btn nb-btn-danger nb-btn-sm',
          text: 'Eliminar proyecto',
          onClick: async () => {
            delBtn.disabled = true;
            try {
              await apiRequest('/api/admin/projects/' + encodeURIComponent(p.id), { method: 'DELETE' });
              if (store.ui.selectedProjectId === p.id) {
                store.ui.selectedProjectId = 'all';
                store.ui.selectedChatbotId = 'all';
              }
              await refreshBootstrap();
              showToast('Proyecto eliminado.');
            } catch (err) {
              showToast(err.message);
            } finally {
              delBtn.disabled = false;
            }
          },
        })
      : null;

    const botItems = bots.map((b) => {
      const isEditing = canManage && editingBotId === b.id;
      const botStatus = b.status || (b.isActive ? 'active' : 'inactive');
      const statusLabel = STATUS_LABELS[botStatus] || 'Activo';
      const statusCls = botStatus === 'active'
        ? 'nb-status-success'
        : (botStatus === 'maintenance' ? 'nb-status-warning' : 'nb-status-danger');

      const item = el('div', { className: 'nb-list-item' },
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
              el('div', { className: 'nb-meta-line nb-mono', text: 'ID: ' + b.slug + ' · ' + (b.fontFamily || 'DM Sans') })
            )
          ),
          el('div', { className: 'nb-btn-group' },
            canManage
              ? el('button', {
                  type: 'button',
                  className: 'nb-btn nb-btn-sm',
                  text: isEditing ? 'Cerrar editor' : 'Personalizar',
                  onClick: () => {
                    editingBotId = isEditing ? null : b.id;
                    notify();
                  },
                })
              : null,
            el('button', {
              type: 'button',
              className: 'nb-btn nb-btn-primary nb-btn-sm',
              text: 'Vista previa',
              onClick: () => {
                store.ui.sandboxBotSlug = b.slug;
                notify();
              },
            })
          )
        ),
        el('div', { className: 'nb-meta-line' },
          el('span', { className: 'nb-status-text ' + statusCls, text: statusLabel }),
          document.createTextNode(' · ' + (b.aiEnabled ? 'IA (' + b.aiProvider + ' / ' + (b.aiModel || 'auto') + ')' : 'Solo respuestas automáticas'))
        )
      );

      if (isEditing) {
        let currentLogo = b.logoUrl || '';

        const eName = el('input', { className: 'nb-input', type: 'text', value: b.name, required: true });
        const eSubtitle = el('input', { className: 'nb-input', type: 'text', value: b.subtitle || 'En línea', placeholder: 'En línea' });
        const eStatus = el('select', { className: 'nb-select' },
          STATUS_OPTIONS.map((s) => el('option', { value: s.value, text: s.label, selected: botStatus === s.value }))
        );
        const ePersonality = el('input', { className: 'nb-input', type: 'text', value: b.personality || 'Profesional y claro.', placeholder: 'Ej. Amable, directo y resolutivo' });
        const eWelcome = el('textarea', { className: 'nb-textarea', rows: '2' });
        eWelcome.value = b.welcomeMessage || '';
        const ePlaceholder = el('input', { className: 'nb-input', type: 'text', value: b.placeholderText || 'Escribe tu consulta...' });
        const eFallback = el('textarea', { className: 'nb-textarea', rows: '2', placeholder: 'Mensaje cuando no se encuentra respuesta o falla la IA...' });
        eFallback.value = b.fallbackMessage || '';
        const eOffHours = el('textarea', { className: 'nb-textarea', rows: '2', placeholder: 'Mensaje automático fuera del horario de atención...' });
        eOffHours.value = b.offHoursMessage || '';
        const eMaintenance = el('textarea', { className: 'nb-textarea', rows: '2', placeholder: 'Mensaje visible si el asistente está en mantenimiento...' });
        eMaintenance.value = b.maintenanceMessage || 'El asistente se encuentra en mantenimiento temporal. Intenta nuevamente en unos minutos.';
        const eQuickButtons = el('input', {
          className: 'nb-input',
          type: 'text',
          value: Array.isArray(b.quickButtons) ? b.quickButtons.join(', ') : '',
          placeholder: 'Precios, Horarios, Hablar con un asesor (máx. 5)',
        });

        // Logo uploader
        const logoPreviewBox = el('div', { className: 'nb-logo-preview' });
        const logoUrlInput = el('input', {
          className: 'nb-input',
          type: 'url',
          placeholder: 'O pega una URL HTTPS de tu logo',
          value: currentLogo.startsWith('https://') ? currentLogo : '',
        });

        const renderLogoThumb = () => {
          clearNode(logoPreviewBox);
          if (currentLogo) {
            logoPreviewBox.appendChild(el('img', { src: currentLogo, alt: 'Logo del chatbox' }));
          } else {
            logoPreviewBox.textContent = (eName.value || 'A').slice(0, 1).toUpperCase();
          }
        };
        renderLogoThumb();

        const fileInput = el('input', {
          className: 'nb-file-input',
          type: 'file',
          accept: 'image/png,image/jpeg,image/webp',
          id: 'nb-logo-file-' + b.id,
          onChange: async (ev) => {
            const file = ev.target.files && ev.target.files[0];
            if (!file) return;
            try {
              const dataUri = await resizeImageToDataUri(file, 160);
              currentLogo = dataUri;
              logoUrlInput.value = '';
              renderLogoThumb();
              showToast('Logo cargado. Guarda los cambios para aplicarlo.');
            } catch (err) {
              showToast(err.message);
            }
          },
        });

        logoUrlInput.addEventListener('input', () => {
          const val = logoUrlInput.value.trim();
          if (val === '' || val.startsWith('https://')) {
            currentLogo = val;
            renderLogoThumb();
          }
        });

        const clearLogoBtn = el('button', {
          type: 'button',
          className: 'nb-btn nb-btn-sm',
          text: 'Quitar logo',
          onClick: () => {
            currentLogo = '';
            logoUrlInput.value = '';
            fileInput.value = '';
            renderLogoThumb();
          },
        });

        // Tipografía, bordes y posición
        const eFont = el('select', { className: 'nb-select' },
          FONT_OPTIONS.map((f) => el('option', { value: f, text: f === 'system-ui' ? 'Sistema predeterminada' : f, selected: (b.fontFamily || 'DM Sans') === f }))
        );
        const eRadius = el('select', { className: 'nb-select' },
          RADIUS_OPTIONS.map((r) => el('option', { value: r.value, text: r.label, selected: (b.borderRadius || 'rounded') === r.value }))
        );
        const ePos = el('select', { className: 'nb-select' },
          POSITION_OPTIONS.map((pos) => el('option', { value: pos.value, text: pos.label, selected: (b.launcherPosition || 'right') === pos.value }))
        );

        // Colores del chatbox
        const cpPrimary = makeColorPickerField('Principal / Cabecera', b.primaryColor || '#2563EB');
        const cpAccent = makeColorPickerField('Acento / Botones sugeridos', b.accentColor || '#0F172A');
        const cpBoxBg = makeColorPickerField('Fondo del chatbox', b.boxBgColor || '#F8FAFC');
        const cpPanelBg = makeColorPickerField('Fondo del pie de entrada', b.panelBgColor || '#FFFFFF');
        const cpBotBubble = makeColorPickerField('Burbuja del asistente', b.botBubbleColor || '#FFFFFF');
        const cpBotText = makeColorPickerField('Texto del asistente', b.botTextColor || '#0F172A');
        const cpUserText = makeColorPickerField('Texto usuario y cabecera', b.userTextColor || '#FFFFFF');

        // IA y comportamiento
        const ePrompt = el('textarea', { className: 'nb-textarea', rows: '3', placeholder: 'Define qué puede y qué no debe responder el asistente...' });
        ePrompt.value = b.systemPrompt || '';
        const eAi = el('input', { type: 'checkbox', checked: Boolean(b.aiEnabled) && aiPermittedByPlan, disabled: !aiPermittedByPlan });

        const provOptions = ['none', ...licCtx.allowedProviders];
        const eProv = el('select', { className: 'nb-select', disabled: !aiPermittedByPlan },
          provOptions.map((prov) =>
            el('option', { value: prov, text: prov === 'none' ? 'Desactivada' : prov, selected: b.aiProvider === prov })
          )
        );
        const eModel = el('input', {
          className: 'nb-input',
          type: 'text',
          value: b.aiModel || getSuggestedModel(eProv.value, licCtx.allowedModels),
          disabled: !aiPermittedByPlan,
          placeholder: 'Nombre del modelo autorizado',
        });
        eProv.addEventListener('change', () => {
          if (eProv.value !== 'none') {
            const suggested = getSuggestedModel(eProv.value, licCtx.allowedModels);
            if (suggested) eModel.value = suggested;
          }
        });

        const billingOptions = getBillingPrefOptions(licCtx.aiMode);
        const currentPref = billingOptions.some((o) => o.value === b.aiBillingPreference)
          ? b.aiBillingPreference
          : billingOptions[0].value;
        const eBillingPref = el('select', { className: 'nb-select', disabled: !aiPermittedByPlan },
          billingOptions.map((o) => el('option', { value: o.value, text: o.label, selected: currentPref === o.value }))
        );
        const eTemp = el('input', {
          className: 'nb-input',
          type: 'number',
          min: '0',
          max: '1.5',
          step: '0.05',
          value: String(b.temperature !== undefined ? b.temperature : 0.4),
          disabled: !aiPermittedByPlan,
        });
        const eMaxTokens = el('input', {
          className: 'nb-input',
          type: 'number',
          min: '64',
          max: '4096',
          step: '32',
          value: String(b.maxTokens !== undefined ? b.maxTokens : 800),
          disabled: !aiPermittedByPlan,
        });
        const eThresh = el('input', { className: 'nb-input', type: 'number', min: '0.20', max: '0.95', step: '0.05', value: String(b.logicThreshold) });

        // Horarios de atención
        const bh = b.businessHours && typeof b.businessHours === 'object' ? b.businessHours : {};
        const bhSched = bh.schedule && typeof bh.schedule === 'object' ? bh.schedule : {};
        const eBhEnabled = el('input', { type: 'checkbox', checked: Boolean(bh.enabled) });
        const tzList = TIMEZONE_OPTIONS.includes(bh.timezone) ? TIMEZONE_OPTIONS : [bh.timezone || 'UTC', ...TIMEZONE_OPTIONS].filter(Boolean);
        const eBhTz = el('select', { className: 'nb-select' },
          tzList.map((tz) => el('option', { value: tz, text: tz, selected: (bh.timezone || 'UTC') === tz }))
        );

        const dayControls = {};
        const hoursRows = DAYS_OF_WEEK.map(({ key, label }) => {
          const entry = bhSched[key] || { enabled: ['mon', 'tue', 'wed', 'thu', 'fri'].includes(key), start: '09:00', end: '18:00' };
          const chk = el('input', { type: 'checkbox', checked: Boolean(entry.enabled) });
          const startInp = el('input', { className: 'nb-time-input', type: 'time', value: entry.start || '09:00' });
          const endInp = el('input', { className: 'nb-time-input', type: 'time', value: entry.end || '18:00' });
          dayControls[key] = { chk, startInp, endInp };
          return el('div', { className: 'nb-hours-row' },
            el('label', { className: 'nb-checkbox-row' }, chk, label),
            el('div', { className: 'nb-hours-times' },
              startInp,
              el('span', { className: 'nb-meta-line', text: 'a' }),
              endInp
            )
          );
        });

        // Canales de derivación humana
        const hc = b.handoffContact && typeof b.handoffContact === 'object' ? b.handoffContact : {};
        const eHcWhatsapp = el('input', { className: 'nb-input', type: 'text', value: hc.whatsapp || '', placeholder: '+52 55 1234 5678' });
        const eHcPhone = el('input', { className: 'nb-input', type: 'text', value: hc.phone || '', placeholder: '+52 55 0000 0000' });
        const eHcEmail = el('input', { className: 'nb-input', type: 'email', value: hc.email || '', placeholder: 'soporte@tuempresa.com' });
        const eHcUrl = el('input', { className: 'nb-input', type: 'url', value: hc.url || '', placeholder: 'https://tuempresa.com/contacto' });
        const eHcNote = el('input', { className: 'nb-input', type: 'text', value: hc.note || '', placeholder: 'Tiempo estimado de respuesta: 15 min' });

        const saveBotBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Guardar configuración del asistente' });
        const editForm = el('form', {
          className: 'nb-form-stack nb-section-divider',
          onSubmit: async (ev) => {
            ev.preventDefault();
            saveBotBtn.disabled = true;
            try {
              const schedulePayload = {};
              DAYS_OF_WEEK.forEach(({ key }) => {
                schedulePayload[key] = {
                  enabled: dayControls[key].chk.checked,
                  start: dayControls[key].startInp.value || '09:00',
                  end: dayControls[key].endInp.value || '18:00',
                };
              });

              await apiRequest('/api/admin/chatbots/' + encodeURIComponent(b.id), {
                method: 'PATCH',
                body: {
                  name: eName.value,
                  subtitle: eSubtitle.value,
                  status: eStatus.value,
                  personality: ePersonality.value,
                  welcomeMessage: eWelcome.value,
                  placeholderText: ePlaceholder.value,
                  fallbackMessage: eFallback.value,
                  offHoursMessage: eOffHours.value,
                  maintenanceMessage: eMaintenance.value,
                  quickButtons: eQuickButtons.value,
                  logoUrl: currentLogo,
                  fontFamily: eFont.value,
                  borderRadius: eRadius.value,
                  launcherPosition: ePos.value,
                  primaryColor: cpPrimary.getValue(),
                  accentColor: cpAccent.getValue(),
                  boxBgColor: cpBoxBg.getValue(),
                  panelBgColor: cpPanelBg.getValue(),
                  botBubbleColor: cpBotBubble.getValue(),
                  botTextColor: cpBotText.getValue(),
                  userTextColor: cpUserText.getValue(),
                  systemPrompt: ePrompt.value,
                  aiEnabled: aiPermittedByPlan && eAi.checked && eProv.value !== 'none',
                  aiProvider: eProv.value,
                  aiModel: eModel.value,
                  aiBillingPreference: eBillingPref.value,
                  temperature: Number(eTemp.value),
                  maxTokens: Number(eMaxTokens.value),
                  logicThreshold: Number(eThresh.value),
                  businessHours: {
                    enabled: eBhEnabled.checked,
                    timezone: eBhTz.value,
                    schedule: schedulePayload,
                  },
                  handoffContact: {
                    whatsapp: eHcWhatsapp.value,
                    phone: eHcPhone.value,
                    email: eHcEmail.value,
                    url: eHcUrl.value,
                    note: eHcNote.value,
                  },
                },
              });
              editingBotId = null;
              await refreshBootstrap();
              showToast('Configuración del asistente guardada.');
            } catch (err) {
              showToast(err.message);
            } finally {
              saveBotBtn.disabled = false;
            }
          },
        },
          el('div', { className: 'nb-section-subtitle', text: 'Identidad, estado y textos del chatbox' }),
          el('div', { className: 'nb-grid-3' },
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Nombre del asistente' }), eName),
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Subtítulo en cabecera' }), eSubtitle),
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Estado operativo' }), eStatus)
          ),
          el('div', { className: 'nb-form-row' },
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Tono y personalidad' }), ePersonality),
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Botones de acceso rápido (coma, máx. 5)' }), eQuickButtons)
          ),
          el('div', { className: 'nb-field' },
            el('label', { className: 'nb-label', text: 'Logo del chatbox (PNG, JPG o WEBP)' }),
            el('div', { className: 'nb-logo-uploader' },
              logoPreviewBox,
              el('label', { className: 'nb-file-label', for: 'nb-logo-file-' + b.id, text: 'Subir logo' }),
              fileInput,
              clearLogoBtn,
              el('div', { style: { flex: '1 1 200px', minWidth: '180px' } }, logoUrlInput)
            )
          ),
          el('div', { className: 'nb-grid-3' },
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Tipografía' }), eFont),
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Estilo de bordes' }), eRadius),
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Posición en pantalla' }), ePos)
          ),
          el('div', { className: 'nb-field' },
            el('label', { className: 'nb-label', text: 'Colores del chatbox' }),
            el('div', { className: 'nb-color-grid' },
              cpPrimary.node,
              cpAccent.node,
              cpBoxBg.node,
              cpPanelBg.node,
              cpBotBubble.node,
              cpBotText.node,
              cpUserText.node
            )
          ),
          el('div', { className: 'nb-form-row' },
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Mensaje de bienvenida' }), eWelcome),
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Texto guía del campo de mensaje' }), ePlaceholder)
          ),
          el('div', { className: 'nb-form-row' },
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Mensaje alternativo (sin coincidencia)' }), eFallback),
            el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Mensaje en mantenimiento' }), eMaintenance)
          ),
          el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Mensaje automático fuera de horario' }), eOffHours),

          el('div', { className: 'nb-section-divider' },
            el('div', { className: 'nb-section-subtitle', text: 'Inteligencia artificial y generación' }),
            !aiPermittedByPlan
              ? el('div', { className: 'nb-license-banner is-warn', style: { marginBottom: '10px' } },
                  el('span', { text: 'Tu plan actual opera con respuestas automáticas y base de conocimiento sin proveedores IA.' })
                )
              : null,
            el('div', { className: 'nb-grid-3' },
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Modalidad IA del asistente' }), eBillingPref),
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Proveedor IA autorizado' }), eProv),
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Modelo' }), eModel)
            ),
            el('div', { className: 'nb-grid-3', style: { marginTop: '10px' } },
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Creatividad / Temperatura (0 - 1.5)' }), eTemp),
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Límite tokens por respuesta' }), eMaxTokens),
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Coincidencia automática (0.20 - 0.95)' }), eThresh)
            ),
            el('div', { style: { marginTop: '10px' } },
              el('label', { className: 'nb-checkbox-row' }, eAi, 'Activar IA para respuestas abiertas')
            ),
            el('div', { className: 'nb-field', style: { marginTop: '10px' } }, el('label', { className: 'nb-label', text: 'Instrucciones de negocio para el asistente' }), ePrompt)
          ),

          el('div', { className: 'nb-section-divider' },
            el('div', { className: 'nb-section-subtitle', text: 'Horarios de atención y derivación a asesor' }),
            el('div', { className: 'nb-form-row', style: { alignItems: 'center', marginBottom: '10px' } },
              el('label', { className: 'nb-checkbox-row' }, eBhEnabled, 'Aplicar horario comercial configurado'),
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Zona horaria' }), eBhTz)
            ),
            el('div', { className: 'nb-hours-grid', style: { marginBottom: '12px' } }, hoursRows),
            el('div', { className: 'nb-form-row' },
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'WhatsApp de contacto' }), eHcWhatsapp),
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Teléfono de soporte' }), eHcPhone)
            ),
            el('div', { className: 'nb-form-row', style: { marginTop: '10px' } },
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Correo de contacto' }), eHcEmail),
              el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Enlace de contacto o agenda' }), eHcUrl)
            ),
            el('div', { className: 'nb-field', style: { marginTop: '10px' } },
              el('label', { className: 'nb-label', text: 'Nota informativa de derivación' }),
              eHcNote
            )
          ),

          el('div', { style: { display: 'flex', justifyContent: 'flex-end' } }, saveBotBtn)
        );
        item.appendChild(editForm);
      }

      return item;
    });

    return el('article', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h3', { className: 'nb-card-title', text: p.name }),
          el('p', { className: 'nb-meta-line', text: p.industry + ' · ' + bots.length + ' asistente(s)' })
        ),
        delBtn
      ),
      el('p', { className: 'nb-card-sub', style: { marginBottom: '12px' }, text: p.description || 'Sin descripción.' }),
      el('div', { className: 'nb-form-row', style: { marginBottom: '14px', alignItems: 'end' } },
        el('div', { className: 'nb-field' },
          el('label', { className: 'nb-label', text: 'Sitios web autorizados' }),
          domainInput
        ),
        saveDomainsBtn ? el('div', {}, saveDomainsBtn) : null
      ),
      el('div', { className: 'nb-list' }, botItems)
    );
  });

  root.appendChild(el('div', { className: 'nb-form-stack' }, projectsCards));
  return root;
}
