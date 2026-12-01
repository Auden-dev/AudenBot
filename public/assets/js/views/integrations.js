import { apiRequest, clearNode, el, showToast } from '../api.js';
import { applyBootstrap, getProjectById, getScopedFilters, isClientAdmin, notify, store } from '../state.js';

async function refreshBootstrap() {
  const data = await apiRequest('/api/admin/bootstrap');
  applyBootstrap(data);
}

const PLATFORMS = [
  { id: 'html', label: 'Sitio Web (HTML)' },
  { id: 'wordpress', label: 'WordPress' },
  { id: 'php', label: 'PHP' },
  { id: 'laravel', label: 'Laravel' },
  { id: 'node', label: 'Node.js' },
  { id: 'python', label: 'Python' },
  { id: 'rest', label: 'API REST' },
];

const AI_MODE_LABELS = {
  none: 'Solo Motor Lógico (sin IA externa)',
  byok: 'BYOK — Usa tus propias API keys',
  included: 'IA Incluida en tu plan',
  both: 'Flexible — Elige entre tu API key (BYOK) o la IA incluida en tu plan',
};

function buildSnippet(platform, origin, botSlug) {
  const safeSlug = botSlug || 'mi-asistente';
  switch (platform) {
    case 'php':
      return `<?php\n$chatbotSlug = '${safeSlug}';\n$widgetUrl = '${origin}/widget.js';\n?>\n<script src="<?= htmlspecialchars($widgetUrl) ?>" data-chatbot-id="<?= htmlspecialchars($chatbotSlug) ?>" defer></script>`;
    case 'laravel':
      return `<script\n  src="${origin}/widget.js"\n  data-chatbot-id="${safeSlug}"\n  defer\n></script>`;
    case 'wordpress':
      return `<?php\nadd_action('wp_footer', function () {\n    echo '<script src="${origin}/widget.js" data-chatbot-id="${safeSlug}" defer></script>';\n});`;
    case 'node':
      return `const res = await fetch('${origin}/api/widget/chat', {\n  method: 'POST',\n  headers: { 'Content-Type': 'application/json' },\n  body: JSON.stringify({\n    chatbotId: '${safeSlug}',\n    visitorId: 'usuario_web',\n    message: 'Hola, ¿cuáles son los horarios de atención?'\n  })\n});\nconst data = await res.json();\nconsole.log(data.reply.content);`;
    case 'python':
      return `import requests\n\nresp = requests.post(\n    '${origin}/api/widget/chat',\n    json={\n        'chatbotId': '${safeSlug}',\n        'visitorId': 'usuario_web',\n        'message': 'Hola, ¿cuáles son los horarios de atención?',\n    },\n    timeout=15,\n)\nprint(resp.json()['reply']['content'])`;
    case 'rest':
      return `curl -X POST '${origin}/api/widget/chat' \\\n  -H 'Content-Type: application/json' \\\n  -d '{"chatbotId":"${safeSlug}","visitorId":"usuario_web","message":"Hola, ¿cuáles son los horarios de atención?"}'`;
    default:
      return `<script\n  src="${origin}/widget.js"\n  data-chatbot-id="${safeSlug}"\n  defer\n></script>`;
  }
}

export function renderIntegrationsView() {
  const scoped = getScopedFilters();
  const root = el('div', { className: 'nb-form-stack' });
  const origin = window.location.origin;
  const canManage = isClientAdmin();

  const sub = (store.license && store.license.subscription) || {};
  const aiMode = sub.aiMode || 'byok';
  const permitsByok = aiMode === 'byok' || aiMode === 'both';
  const permitsIncluded = aiMode === 'included' || aiMode === 'both';
  const webhooksAllowed = !(sub.features && sub.features.webhooks === false);
  const catalogKeys = Object.keys(store.providersCatalog || {});
  const baseProviders = catalogKeys.length > 0 ? catalogKeys : ['gemini', 'openai', 'anthropic', 'ollama'];
  const allowedProviders = Array.isArray(sub.allowedAiProviders) && sub.allowedAiProviders.length > 0
    ? sub.allowedAiProviders
    : baseProviders;

  const readyGlobal = (store.globalProvidersInfo || []).filter((gp) => gp.availableForIncluded);

  root.appendChild(
    el('section', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h2', { className: 'nb-card-title', text: 'Modalidad de Inteligencia Artificial de tu licencia' }),
          el('p', { className: 'nb-card-sub', text: AI_MODE_LABELS[aiMode] || aiMode })
        )
      ),
      el('div', { className: 'nb-meta-line' },
        'Proveedores permitidos: ' + (aiMode === 'none' ? 'Ninguno (solo reglas y documentos)' : allowedProviders.join(', '))
        + (permitsIncluded
          ? ' · IA incluida disponible: ' + (readyGlobal.length > 0 ? readyGlobal.map((g) => g.displayName).join(', ') : 'Pendiente de activación global')
          : '')
      )
    )
  );

  if (scoped.integrations.length === 0) {
    root.appendChild(
      el('section', { className: 'nb-card' },
        el('h2', { className: 'nb-card-title', text: 'Sin proyectos configurados' }),
        el('p', { className: 'nb-card-sub', text: 'Crea un proyecto para configurar credenciales de IA, webhooks y obtener el código de inserción.' })
      )
    );
  } else {
    const intgCards = scoped.integrations.map((intg) => {
      const proj = getProjectById(intg.projectId);

      const billingChoices = aiMode === 'byok'
        ? [{ value: 'byok', label: 'Usar mi API key (BYOK)' }]
        : aiMode === 'included'
          ? [{ value: 'included', label: 'Usar IA incluida en el plan' }]
          : aiMode === 'both'
            ? [
                { value: 'auto', label: 'Automático (BYOK propio o IA incluida)' },
                { value: 'byok', label: 'Solo mi API key (BYOK)' },
                { value: 'included', label: 'Solo IA incluida en el plan' },
              ]
            : [{ value: 'auto', label: 'IA desactivada en este plan' }];

      const billingSel = el('select', { className: 'nb-select', disabled: !canManage || aiMode === 'none' },
        billingChoices.map((opt) =>
          el('option', { value: opt.value, text: opt.label, selected: (intg.aiBillingMode || 'auto') === opt.value })
        )
      );

      const provChoices = [...allowedProviders, 'none'];
      const provSel = el('select', { className: 'nb-select', disabled: !canManage || aiMode === 'none' },
        provChoices.map((p) =>
          el('option', { value: p, text: p === 'none' ? 'Desactivado' : p, selected: intg.provider === p })
        )
      );

      const apiKeyInput = el('input', {
        className: 'nb-input nb-mono',
        type: 'password',
        disabled: !canManage || !permitsByok,
        placeholder: !permitsByok
          ? 'Tu plan usa IA incluida (no requiere API key propia)'
          : intg.hasApiKey
            ? 'Guardada (' + intg.maskedHint + ') · escribe para actualizar'
            : 'Ingresa tu clave API privada (BYOK)',
        autocomplete: 'new-password',
      });

      const tempInput = el('input', {
        className: 'nb-input',
        type: 'number',
        min: '0',
        max: '1.5',
        step: '0.05',
        disabled: !canManage || aiMode === 'none',
        value: String(intg.temperature !== undefined ? intg.temperature : 0.4),
      });
      const maxTokensInput = el('input', {
        className: 'nb-input',
        type: 'number',
        min: '64',
        max: '4096',
        step: '32',
        disabled: !canManage || aiMode === 'none',
        value: String(intg.maxTokens !== undefined ? intg.maxTokens : 800),
      });

      const webhookUrlInput = el('input', {
        className: 'nb-input nb-mono',
        type: 'url',
        disabled: !canManage || !webhooksAllowed,
        value: intg.webhookUrl || '',
        placeholder: webhooksAllowed ? 'https://tu-sistema.com/webhooks/nexobot' : 'Webhooks no incluidos en tu plan',
      });
      const webhookSecretInput = el('input', {
        className: 'nb-input nb-mono',
        type: 'password',
        disabled: !canManage || !webhooksAllowed,
        placeholder: intg.webhookSecretSet ? 'Clave secreta configurada · escribe para reemplazar' : 'Clave secreta opcional para firmar envíos',
        autocomplete: 'new-password',
      });
      const webhookEventsInput = el('input', {
        className: 'nb-input',
        type: 'text',
        disabled: !canManage || !webhooksAllowed,
        value: (intg.webhookEvents || []).join(', '),
        placeholder: 'conversation.escalated, human.requested, lead.pricing_inquiry',
      });
      const webhookCheck = el('input', { type: 'checkbox', checked: Boolean(intg.webhookEnabled) && webhooksAllowed, disabled: !canManage || !webhooksAllowed });
      const sseCheck = el('input', { type: 'checkbox', checked: Boolean(intg.sseEnabled), disabled: !canManage });
      const cacheCheck = el('input', { type: 'checkbox', checked: Boolean(intg.cacheFaqEnabled), disabled: !canManage });

      const aiTestStatusBox = el('div', { className: 'nb-hidden' });
      const testAiBtn = el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-sm',
        disabled: !canManage || aiMode === 'none',
        text: 'Validar conexión IA',
        onClick: async () => {
          testAiBtn.disabled = true;
          clearNode(aiTestStatusBox);
          aiTestStatusBox.className = 'nb-hidden';
          try {
            const targetMode = billingSel.value === 'auto'
              ? (apiKeyInput.value.trim() !== '' || (permitsByok && intg.hasApiKey) ? 'byok' : 'included')
              : billingSel.value;
            const res = await apiRequest('/api/admin/integrations/' + encodeURIComponent(intg.projectId) + '/test-ai', {
              method: 'POST',
              body: {
                provider: provSel.value,
                mode: targetMode,
                apiKey: apiKeyInput.value.trim() || undefined,
              },
            });
            aiTestStatusBox.className = 'nb-alert-ok';
            aiTestStatusBox.textContent = (res.result && res.result.message) || 'Conexión IA verificada correctamente.';
            showToast('Conexión IA válida (' + ((res.result && res.result.latencyMs) || 0) + ' ms).');
            await refreshBootstrap();
          } catch (err) {
            aiTestStatusBox.className = 'nb-alert-error';
            aiTestStatusBox.textContent = err.message;
            showToast(err.message);
          } finally {
            testAiBtn.disabled = false;
          }
        },
      });

      const clearKeyBtn = canManage && permitsByok && intg.hasApiKey
        ? el('button', {
            type: 'button',
            className: 'nb-btn nb-btn-danger nb-btn-sm',
            text: 'Quitar API key',
            onClick: async () => {
              clearKeyBtn.disabled = true;
              try {
                await apiRequest('/api/admin/integrations/' + encodeURIComponent(intg.projectId), {
                  method: 'PATCH',
                  body: {
                    provider: provSel.value,
                    aiBillingMode: billingSel.value,
                    clearApiKey: true,
                  },
                });
                await refreshBootstrap();
                showToast('API key eliminada del proyecto.');
              } catch (err) {
                showToast(err.message);
              } finally {
                clearKeyBtn.disabled = false;
              }
            },
          })
        : null;

      const saveBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary nb-btn-sm', text: 'Guardar configuración', disabled: !canManage });
      const pingBtn = el('button', {
        type: 'button',
        className: 'nb-btn nb-btn-sm',
        disabled: !canManage || !webhooksAllowed,
        text: 'Probar webhook',
        onClick: async () => {
          pingBtn.disabled = true;
          try {
            const res = await apiRequest('/api/admin/integrations/' + encodeURIComponent(intg.projectId) + '/test-webhook', {
              method: 'POST',
              body: { webhookUrl: webhookUrlInput.value },
            });
            showToast('Notificación enviada correctamente (HTTP ' + res.statusCode + ').');
          } catch (err) {
            showToast(err.message);
          } finally {
            pingBtn.disabled = false;
          }
        },
      });

      const form = el('form', {
        className: 'nb-form-stack',
        onSubmit: async (e) => {
          e.preventDefault();
          if (!canManage) return;
          saveBtn.disabled = true;
          try {
            const body = {
              provider: provSel.value,
              aiBillingMode: billingSel.value,
              temperature: Number(tempInput.value),
              maxTokens: Number(maxTokensInput.value),
              webhookUrl: webhookUrlInput.value,
              webhookEnabled: webhookCheck.checked,
              webhookEvents: webhookEventsInput.value,
              sseEnabled: sseCheck.checked,
              cacheFaqEnabled: cacheCheck.checked,
            };
            if (apiKeyInput.value.trim() !== '') body.apiKey = apiKeyInput.value.trim();
            if (webhookSecretInput.value.trim() !== '') body.webhookSecret = webhookSecretInput.value.trim();

            await apiRequest('/api/admin/integrations/' + encodeURIComponent(intg.projectId), {
              method: 'PATCH',
              body,
            });
            apiKeyInput.value = '';
            webhookSecretInput.value = '';
            await refreshBootstrap();
            showToast('Credenciales y preferencias guardadas.');
          } catch (err) {
            showToast(err.message);
          } finally {
            saveBtn.disabled = false;
          }
        },
      },
        el('div', { className: 'nb-form-row' },
          el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Modalidad de consumo IA' }), billingSel),
          el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Proveedor IA predeterminado' }), provSel)
        ),
        el('div', { className: 'nb-grid-3' },
          el('div', { className: 'nb-field' },
            el('label', { className: 'nb-label', text: 'Clave API privada (BYOK)' }),
            apiKeyInput
          ),
          el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Temperatura (0 - 1.5)' }), tempInput),
          el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Máximo tokens' }), maxTokensInput)
        ),
        aiTestStatusBox,
        el('div', { className: 'nb-form-row' },
          el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'URL de notificaciones (Webhook)' }), webhookUrlInput),
          el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Clave secreta de firma (opcional)' }), webhookSecretInput)
        ),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Eventos suscritos' }), webhookEventsInput),
        el('div', { className: 'nb-row-between' },
          el('div', { style: { display: 'flex', gap: '16px', flexWrap: 'wrap' } },
            el('label', { className: 'nb-checkbox-row' }, webhookCheck, 'Notificaciones activas'),
            el('label', { className: 'nb-checkbox-row' }, sseCheck, 'Respuestas en tiempo real'),
            el('label', { className: 'nb-checkbox-row' }, cacheCheck, 'Caché de preguntas frecuentes')
          ),
          canManage
            ? el('div', { className: 'nb-btn-group' }, clearKeyBtn, testAiBtn, pingBtn, saveBtn)
            : null
        )
      );

      const validationInfo = intg.lastValidatedAt
        ? ' · Última validación: ' + intg.lastValidatedAt + (intg.lastError ? ' (Error: ' + intg.lastError + ')' : ' (OK)')
        : '';

      return el('article', { className: 'nb-card' },
        el('div', { className: 'nb-card-head' },
          el('div', {},
            el('h3', { className: 'nb-card-title', text: proj ? proj.name : intg.projectId }),
            el('p', {
              className: 'nb-meta-line',
              text: (intg.hasApiKey ? 'Credencial BYOK activa (' + intg.maskedHint + ')' : 'Sin clave API propia')
                + ' · Modo: ' + (intg.aiBillingMode || 'auto')
                + validationInfo,
            })
          )
        ),
        form
      );
    });

    root.appendChild(el('div', { className: 'nb-form-stack' }, intgCards));
  }

  const activeBots = scoped.chatbots.length > 0 ? scoped.chatbots : store.chatbots;
  const snippetBotSel = el('select', {
    className: 'nb-select nb-select-compact',
    'aria-label': 'Asistente para generar código de inserción',
  },
    activeBots.length > 0
      ? activeBots.map((b) => el('option', { value: b.slug, text: b.name }))
      : [el('option', { value: 'mi-asistente', text: 'Asistente de ejemplo' })]
  );
  const codePre = el('pre', { className: 'nb-code-block', text: buildSnippet(store.ui.integrationPlatform, origin, snippetBotSel.value) });

  snippetBotSel.addEventListener('change', () => {
    codePre.textContent = buildSnippet(store.ui.integrationPlatform, origin, snippetBotSel.value);
  });

  const platformTabs = el('div', { className: 'nb-subtabs', style: { marginBottom: '12px' } },
    PLATFORMS.map((pl) =>
      el('button', {
        type: 'button',
        className: 'nb-subtab' + (store.ui.integrationPlatform === pl.id ? ' is-active' : ''),
        text: pl.label,
        onClick: () => {
          store.ui.integrationPlatform = pl.id;
          notify();
        },
      })
    )
  );

  root.appendChild(
    el('section', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h2', { className: 'nb-card-title', text: 'Código de inserción del chatbox' }),
          el('p', { className: 'nb-card-sub', text: 'Pega este fragmento en tu sitio web para mostrar el chatbox personalizado.' })
        ),
        el('div', { className: 'nb-btn-group' },
          snippetBotSel,
          el('button', {
            type: 'button',
            className: 'nb-btn nb-btn-sm',
            text: 'Copiar código',
            onClick: async () => {
              try {
                await navigator.clipboard.writeText(codePre.textContent || '');
                showToast('Código copiado al portapapeles.');
              } catch (_) {
                showToast('Copia manualmente el bloque de código.');
              }
            },
          })
        )
      ),
      platformTabs,
      codePre
    )
  );

  return root;
}
