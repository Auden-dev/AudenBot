import { apiRequest, clearNode, el, showToast } from '../api.js';
import { applyBootstrap, getChatbotById, getScopedFilters, isClientAdmin, notify, store } from '../state.js';

async function refreshBootstrap() {
  const data = await apiRequest('/api/admin/bootstrap');
  applyBootstrap(data);
}

const CATEGORY_LABELS = {
  service: 'Servicios',
  faq: 'Preguntas frecuentes',
  product: 'Productos',
  policy: 'Políticas',
  guide: 'Guías',
};

const ACTION_LABELS = {
  reply: 'Responder directamente',
  handoff: 'Derivar con datos de contacto',
  capture_contact: 'Solicitar datos de contacto',
};

export function renderKnowledgeView() {
  const scoped = getScopedFilters();
  const bots = scoped.chatbots.length > 0 ? scoped.chatbots : store.chatbots;
  const defaultBot = bots[0] || null;
  const canManage = isClientAdmin();

  const subTabs = el('div', { className: 'nb-subtabs' },
    el('button', {
      type: 'button',
      className: 'nb-subtab' + (store.ui.knowledgeSubTab === 'logic' ? ' is-active' : ''),
      text: 'Reglas y respuestas rápidas',
      onClick: () => {
        store.ui.knowledgeSubTab = 'logic';
        notify();
      },
    }),
    el('button', {
      type: 'button',
      className: 'nb-subtab' + (store.ui.knowledgeSubTab === 'rag' ? ' is-active' : ''),
      text: 'Documentos de ayuda',
      onClick: () => {
        store.ui.knowledgeSubTab = 'rag';
        notify();
      },
    })
  );

  const root = el('div', { className: 'nb-form-stack' }, subTabs);

  if (bots.length === 0) {
    root.appendChild(
      el('section', { className: 'nb-card' },
        el('h2', { className: 'nb-card-title', text: 'Sin asistentes disponibles' }),
        el('p', { className: 'nb-card-sub', text: 'Crea un proyecto y un asistente primero para cargar reglas de negocio y documentos de ayuda.' })
      )
    );
    return root;
  }

  if (store.ui.knowledgeSubTab === 'logic') {
    root.appendChild(renderQuickRepliesSection(scoped, bots, defaultBot, canManage));
  } else {
    root.appendChild(renderDocumentsSection(scoped, bots, defaultBot, canManage));
  }

  return root;
}

function formatRuleConditionBadge(intent) {
  const cond = intent.conditions && typeof intent.conditions === 'object' ? intent.conditions : {};
  const parts = [];
  parts.push(cond.matchMode === 'all' ? 'Requiere todas las palabras' : 'Cualquier palabra clave');
  if (cond.businessHoursOnly) {
    parts.push('Solo en horario comercial');
  } else if (cond.offHoursOnly) {
    parts.push('Solo fuera de horario');
  }
  const actLabel = ACTION_LABELS[intent.actionType || 'reply'] || 'Responder directamente';
  parts.push(actLabel);
  return parts.join(' · ');
}

function renderQuickRepliesSection(scoped, bots, defaultBot, canManage) {
  const wrap = el('div', { className: 'nb-form-stack' });

  const simBotSel = el('select', { className: 'nb-select' },
    bots.map((b) => el('option', { value: b.id, text: b.name }))
  );
  if (defaultBot) simBotSel.value = defaultBot.id;

  const simQueryInput = el('input', {
    className: 'nb-input',
    type: 'text',
    placeholder: 'Escribe una pregunta frecuente de tus clientes...',
  });
  const simResultBox = el('div', { className: 'nb-list-item nb-hidden' });
  const simBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Comprobar regla' });

  const simForm = el('form', {
    className: 'nb-form-stack',
    onSubmit: async (e) => {
      e.preventDefault();
      const targetBot = getChatbotById(simBotSel.value);
      if (!targetBot || !simQueryInput.value.trim()) return;
      simBtn.disabled = true;
      try {
        const res = await apiRequest('/api/admin/logic/simulate', {
          method: 'POST',
          body: {
            projectId: targetBot.projectId,
            chatbotId: targetBot.id,
            query: simQueryInput.value,
          },
        });
        clearNode(simResultBox);
        simResultBox.classList.remove('nb-hidden');
        if (res.matched) {
          simResultBox.appendChild(
            el('div', { className: 'nb-row-between' },
              el('strong', { className: 'nb-status-success', text: 'Coincidencia: ' + (res.intentName || res.intentCode) }),
              el('span', { className: 'nb-meta-line nb-tabular', text: 'Precisión ' + Math.round(res.confidence * 100) + '%' })
            )
          );
          simResultBox.appendChild(el('div', { className: 'nb-meta-line', text: 'Palabras detectadas: ' + (res.matchedTerms || []).join(', ') + ' · Acción: ' + (ACTION_LABELS[res.actionType || 'reply'] || 'Responder') }));
          simResultBox.appendChild(el('p', { style: { whiteSpace: 'pre-wrap', marginTop: '6px' }, text: res.renderedText }));
        } else {
          simResultBox.appendChild(
            el('div', { className: 'nb-status-warning', text: 'No coincide con una regla rápida; se consultará la base de documentos o al asistente IA.' })
          );
        }
      } catch (err) {
        showToast(err.message);
      } finally {
        simBtn.disabled = false;
      }
    },
  },
    el('div', { className: 'nb-form-row' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Asistente' }), simBotSel),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Pregunta de ejemplo' }), simQueryInput)
    ),
    el('div', { style: { display: 'flex', justifyContent: 'flex-end' } }, simBtn),
    simResultBox
  );

  if (canManage) {
    const newBotSel = el('select', { className: 'nb-select' },
      bots.map((b) => el('option', { value: b.id, text: b.name }))
    );
    if (defaultBot) newBotSel.value = defaultBot.id;

    const newName = el('input', { className: 'nb-input', type: 'text', placeholder: 'Ej. Medios de pago', required: true });
    const newCode = el('input', { className: 'nb-input', type: 'text', placeholder: 'Ej. consultar_pagos' });
    const newKeywords = el('input', { className: 'nb-input', type: 'text', placeholder: 'pago, tarjeta, transferencia, factura', required: true });
    const newSynonyms = el('input', { className: 'nb-input', type: 'text', placeholder: 'cuotas, abonar, efectivo' });
    const newMatchMode = el('select', { className: 'nb-select' },
      el('option', { value: 'any', text: 'Al menos una palabra clave' }),
      el('option', { value: 'all', text: 'Todas las palabras clave' })
    );
    const newScheduleCond = el('select', { className: 'nb-select' },
      el('option', { value: 'always', text: 'Aplicar en todo horario' }),
      el('option', { value: 'business_hours', text: 'Solo dentro del horario comercial' }),
      el('option', { value: 'off_hours', text: 'Solo fuera del horario comercial' })
    );
    const newActionType = el('select', { className: 'nb-select' },
      el('option', { value: 'reply', text: 'Responder directamente' }),
      el('option', { value: 'handoff', text: 'Derivar con datos de contacto' }),
      el('option', { value: 'capture_contact', text: 'Solicitar datos de contacto' })
    );
    const newPriority = el('input', { className: 'nb-input', type: 'number', min: '1', max: '20', value: '8' });
    const newTemplate = el('textarea', {
      className: 'nb-textarea',
      rows: '3',
      placeholder: 'Ej. Aceptamos tarjetas de crédito, débito y transferencia bancaria.',
      required: true,
    });
    const newData = el('input', {
      className: 'nb-input nb-mono',
      type: 'text',
      placeholder: '{"clave":"valor"} (opcional)',
    });
    const createBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Guardar regla de negocio' });

    const createForm = el('form', {
      className: 'nb-form-stack',
      onSubmit: async (e) => {
        e.preventDefault();
        const targetBot = getChatbotById(newBotSel.value);
        if (!targetBot) return;
        createBtn.disabled = true;
        try {
          await apiRequest('/api/admin/intents', {
            method: 'POST',
            body: {
              projectId: targetBot.projectId,
              chatbotId: targetBot.id,
              name: newName.value,
              code: newCode.value,
              keywords: newKeywords.value,
              synonyms: newSynonyms.value,
              priority: Number(newPriority.value || 8),
              conditions: {
                matchMode: newMatchMode.value,
                businessHoursOnly: newScheduleCond.value === 'business_hours',
                offHoursOnly: newScheduleCond.value === 'off_hours',
              },
              actionType: newActionType.value,
              templateText: newTemplate.value,
              structuredData: newData.value || '{}',
            },
          });
          newName.value = '';
          newCode.value = '';
          newKeywords.value = '';
          newSynonyms.value = '';
          newTemplate.value = '';
          newData.value = '';
          await refreshBootstrap();
          showToast('Regla de negocio guardada.');
        } catch (err) {
          showToast(err.message);
        } finally {
          createBtn.disabled = false;
        }
      },
    },
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Asistente' }), newBotSel),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Nombre de la regla' }), newName)
      ),
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Palabras clave (coma)' }), newKeywords),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Sinónimos (coma)' }), newSynonyms)
      ),
      el('div', { className: 'nb-grid-3' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Condición de palabras' }), newMatchMode),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Condición horaria' }), newScheduleCond),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Acción al coincidir' }), newActionType)
      ),
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Identificador (opcional)' }), newCode),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Prioridad (1 - 20)' }), newPriority)
      ),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Variables de plantilla (opcional)' }), newData),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Respuesta o mensaje de acción' }), newTemplate),
      el('div', { style: { display: 'flex', justifyContent: 'flex-end' } }, createBtn)
    );

    wrap.appendChild(
      el('section', { className: 'nb-grid-2' },
        el('article', { className: 'nb-card' },
          el('div', { className: 'nb-card-head' },
            el('div', {},
              el('h2', { className: 'nb-card-title', text: 'Comprobar regla de negocio' }),
              el('p', { className: 'nb-card-sub', text: 'Verifica qué regla se ejecutará automáticamente antes de consultar la IA.' })
            )
          ),
          simForm
        ),
        el('article', { className: 'nb-card' },
          el('div', { className: 'nb-card-head' },
            el('div', {},
              el('h2', { className: 'nb-card-title', text: 'Nueva regla o respuesta rápida' }),
              el('p', { className: 'nb-card-sub', text: 'Define condiciones por palabras clave, horario comercial y derivación directa.' })
            )
          ),
          createForm
        )
      )
    );
  } else {
    wrap.appendChild(
      el('article', { className: 'nb-card' },
        el('div', { className: 'nb-card-head' },
          el('div', {},
            el('h2', { className: 'nb-card-title', text: 'Comprobar regla de negocio' }),
            el('p', { className: 'nb-card-sub', text: 'Prueba qué respuesta automática se activará ante la pregunta de un visitante.' })
          )
        ),
        simForm
      )
    );
  }

  const intentList = el('div', { className: 'nb-list' },
    scoped.intents.length === 0
      ? el('p', { className: 'nb-meta-line', text: 'No hay reglas ni respuestas rápidas configuradas todavía.' })
      : scoped.intents.map((intent) => {
          const bot = getChatbotById(intent.chatbotId);
          const resp = store.responses.find((r) => r.intentId === intent.id);
          const delBtn = canManage
            ? el('button', {
                type: 'button',
                className: 'nb-btn nb-btn-danger nb-btn-sm',
                text: 'Eliminar',
                onClick: async () => {
                  delBtn.disabled = true;
                  try {
                    await apiRequest('/api/admin/intents/' + encodeURIComponent(intent.id), { method: 'DELETE' });
                    await refreshBootstrap();
                    showToast('Regla eliminada.');
                  } catch (err) {
                    showToast(err.message);
                  } finally {
                    delBtn.disabled = false;
                  }
                },
              })
            : null;

          return el('div', { className: 'nb-list-item' },
            el('div', { className: 'nb-row-between' },
              el('div', {},
                el('strong', { text: intent.name }),
                el('div', { className: 'nb-meta-line', text: (bot ? bot.name : '') + ' · Prioridad ' + intent.priority + ' · ' + formatRuleConditionBadge(intent) })
              ),
              delBtn
            ),
            el('div', { className: 'nb-meta-line', text: 'Palabras clave: ' + (intent.keywords || []).join(', ') + (intent.synonyms && intent.synonyms.length ? ' · Sinónimos: ' + intent.synonyms.join(', ') : '') }),
            resp ? el('p', { className: 'nb-card-sub', style: { whiteSpace: 'pre-wrap' }, text: resp.templateText }) : null
          );
        })
  );

  wrap.appendChild(
    el('section', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h3', { className: 'nb-card-title', text: 'Reglas activas (' + scoped.intents.length + ')' }),
          el('p', { className: 'nb-card-sub', text: 'Se evalúan por prioridad antes de consultar documentos o proveedores IA.' })
        )
      ),
      intentList
    )
  );

  return wrap;
}

function renderDocumentsSection(scoped, bots, defaultBot, canManage) {
  const wrap = el('div', { className: 'nb-form-stack' });

  const searchBotSel = el('select', { className: 'nb-select' },
    bots.map((b) => el('option', { value: b.id, text: b.name }))
  );
  if (defaultBot) searchBotSel.value = defaultBot.id;

  const searchInput = el('input', {
    className: 'nb-input',
    type: 'text',
    placeholder: 'Buscar información en los documentos cargados...',
  });
  const searchResults = el('div', { className: 'nb-list' });
  const searchBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Buscar contenido' });

  const searchForm = el('form', {
    className: 'nb-form-stack',
    onSubmit: async (e) => {
      e.preventDefault();
      const targetBot = getChatbotById(searchBotSel.value);
      if (!targetBot || !searchInput.value.trim()) return;
      searchBtn.disabled = true;
      try {
        const res = await apiRequest('/api/admin/rag/search', {
          method: 'POST',
          body: {
            projectId: targetBot.projectId,
            chatbotId: targetBot.id,
            query: searchInput.value,
          },
        });
        clearNode(searchResults);
        if (!res.results || res.results.length === 0) {
          searchResults.appendChild(el('p', { className: 'nb-meta-line', text: 'No se encontraron fragmentos relevantes para esa búsqueda.' }));
        } else {
          res.results.forEach((hit, i) => {
            searchResults.appendChild(
              el('div', { className: 'nb-list-item' },
                el('div', { className: 'nb-row-between' },
                  el('strong', { text: 'Coincidencia #' + (i + 1) }),
                  el('span', { className: 'nb-meta-line nb-tabular', text: 'Relevancia ' + Math.round(Number(hit.score || 0) * 100) + '%' })
                ),
                el('p', { className: 'nb-card-sub', text: hit.content })
              )
            );
          });
        }
      } catch (err) {
        showToast(err.message);
      } finally {
        searchBtn.disabled = false;
      }
    },
  },
    el('div', { className: 'nb-form-row' },
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Asistente' }), searchBotSel),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Término o pregunta' }), searchInput)
    ),
    el('div', { style: { display: 'flex', justifyContent: 'flex-end' } }, searchBtn),
    searchResults
  );

  if (canManage) {
    const docBotSel = el('select', { className: 'nb-select' },
      bots.map((b) => el('option', { value: b.id, text: b.name }))
    );
    if (defaultBot) docBotSel.value = defaultBot.id;

    const docTitle = el('input', { className: 'nb-input', type: 'text', placeholder: 'Ej. Política de Soporte y Garantía', required: true });
    const docCat = el('select', { className: 'nb-select' },
      Object.entries(CATEGORY_LABELS).map(([k, label]) => el('option', { value: k, text: label }))
    );
    const docContent = el('textarea', {
      className: 'nb-textarea',
      rows: '4',
      placeholder: 'Pega aquí información oficial de tu empresa, horarios, catálogo o políticas...',
      required: true,
    });
    const docEmbCheck = el('input', { type: 'checkbox', checked: true });
    const docSubmitBtn = el('button', { type: 'submit', className: 'nb-btn nb-btn-primary', text: 'Guardar documento' });

    const docForm = el('form', {
      className: 'nb-form-stack',
      onSubmit: async (e) => {
        e.preventDefault();
        const targetBot = getChatbotById(docBotSel.value);
        if (!targetBot) return;
        docSubmitBtn.disabled = true;
        try {
          await apiRequest('/api/admin/knowledge', {
            method: 'POST',
            body: {
              projectId: targetBot.projectId,
              chatbotId: targetBot.id,
              title: docTitle.value,
              category: docCat.value,
              content: docContent.value,
              generateEmbeddings: docEmbCheck.checked,
            },
          });
          docTitle.value = '';
          docContent.value = '';
          await refreshBootstrap();
          showToast('Documento guardado en la base de conocimiento.');
        } catch (err) {
          showToast(err.message);
        } finally {
          docSubmitBtn.disabled = false;
        }
      },
    },
      el('div', { className: 'nb-form-row' },
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Asistente' }), docBotSel),
        el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Categoría' }), docCat)
      ),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Título del documento' }), docTitle),
      el('div', { className: 'nb-field' }, el('label', { className: 'nb-label', text: 'Contenido' }), docContent),
      el('div', { className: 'nb-row-between' },
        el('label', { className: 'nb-checkbox-row' }, docEmbCheck, 'Indexar para búsqueda inteligente'),
        docSubmitBtn
      )
    );

    wrap.appendChild(
      el('section', { className: 'nb-grid-2' },
        el('article', { className: 'nb-card' },
          el('div', { className: 'nb-card-head' },
            el('div', {},
              el('h2', { className: 'nb-card-title', text: 'Buscador de documentos' }),
              el('p', { className: 'nb-card-sub', text: 'Encuentra los fragmentos de información disponibles para responder consultas.' })
            )
          ),
          searchForm
        ),
        el('article', { className: 'nb-card' },
          el('div', { className: 'nb-card-head' },
            el('div', {},
              el('h2', { className: 'nb-card-title', text: 'Agregar documento' }),
              el('p', { className: 'nb-card-sub', text: 'Sube información de referencia para que el asistente responda con datos reales.' })
            )
          ),
          docForm
        )
      )
    );
  } else {
    wrap.appendChild(
      el('article', { className: 'nb-card' },
        el('div', { className: 'nb-card-head' },
          el('div', {},
            el('h2', { className: 'nb-card-title', text: 'Buscador de documentos' }),
            el('p', { className: 'nb-card-sub', text: 'Encuentra los fragmentos de información disponibles para responder consultas.' })
          )
        ),
        searchForm
      )
    );
  }

  const docsList = el('div', { className: 'nb-list' },
    scoped.documents.length === 0
      ? el('p', { className: 'nb-meta-line', text: 'No hay documentos cargados para este asistente.' })
      : scoped.documents.map((d) => {
          const bot = getChatbotById(d.chatbotId);
          const delBtn = canManage
            ? el('button', {
                type: 'button',
                className: 'nb-btn nb-btn-danger nb-btn-sm',
                text: 'Eliminar',
                onClick: async () => {
                  delBtn.disabled = true;
                  try {
                    await apiRequest('/api/admin/knowledge/' + encodeURIComponent(d.id), { method: 'DELETE' });
                    await refreshBootstrap();
                    showToast('Documento eliminado.');
                  } catch (err) {
                    showToast(err.message);
                  } finally {
                    delBtn.disabled = false;
                  }
                },
              })
            : null;

          return el('div', { className: 'nb-list-item' },
            el('div', { className: 'nb-row-between' },
              el('div', {},
                el('strong', { text: d.title }),
                el('div', {
                  className: 'nb-meta-line',
                  text: (bot ? bot.name : '') + ' · ' + (CATEGORY_LABELS[d.category] || d.category) + ' · ' + d.chunkCount + ' sección(es)',
                })
              ),
              delBtn
            ),
            el('p', { className: 'nb-card-sub', text: d.content })
          );
        })
  );

  wrap.appendChild(
    el('section', { className: 'nb-card' },
      el('div', { className: 'nb-card-head' },
        el('div', {},
          el('h3', { className: 'nb-card-title', text: 'Documentos guardados (' + scoped.documents.length + ')' }),
          el('p', { className: 'nb-card-sub', text: 'Material de consulta exclusivo de cada proyecto y asistente.' })
        )
      ),
      docsList
    )
  );

  return wrap;
}
