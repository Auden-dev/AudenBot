(function () {
  'use strict';

  var currentScript = document.currentScript;
  var MOUNT_ID = 'nexobot-widget-host';

  var FONT_URLS = {
    'DM Sans': 'https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap',
    'Plus Jakarta Sans': 'https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap',
    'Inter': 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap',
    'Roboto': 'https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;700&display=swap',
    'Merriweather': 'https://fonts.googleapis.com/css2?family=Merriweather:wght@400;700&display=swap',
    'JetBrains Mono': 'https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&display=swap'
  };

  function ensureFontLoaded(fontFamily) {
    if (!fontFamily || !FONT_URLS[fontFamily]) return;
    var id = 'nb-font-' + fontFamily.toLowerCase().replace(/[^a-z0-9]+/g, '-');
    if (document.getElementById(id)) return;
    var link = document.createElement('link');
    link.id = id;
    link.rel = 'stylesheet';
    link.href = FONT_URLS[fontFamily];
    document.head.appendChild(link);
  }

  function isSafeLogoUrl(url) {
    if (typeof url !== 'string' || !url) return false;
    if (url.indexOf('https://') === 0 || url.indexOf('/') === 0) return true;
    return /^data:image\/(png|jpeg|webp);base64,[A-Za-z0-9+/=]+$/.test(url);
  }

  function resolveApiBase(scriptEl) {
    if (scriptEl && scriptEl.getAttribute('data-api-base')) {
      return scriptEl.getAttribute('data-api-base').replace(/\/+$/, '');
    }
    if (scriptEl && scriptEl.src) {
      try {
        var u = new URL(scriptEl.src, window.location.href);
        return u.origin;
      } catch (_) {}
    }
    return window.location.origin;
  }

  function getOrCreateVisitorId() {
    var key = 'nexobot_visitor_id';
    try {
      var existing = localStorage.getItem(key);
      if (existing) return existing;
      var fresh = 'vis_' + Math.random().toString(36).slice(2, 10);
      localStorage.setItem(key, fresh);
      return fresh;
    } catch (_) {
      return 'vis_' + Math.random().toString(36).slice(2, 10);
    }
  }

  function storageKeyForConv(chatbotId) {
    return 'nexobot_conv_' + chatbotId;
  }

  function radiusTokens(preset) {
    if (preset === 'square') {
      return { panel: '4px', msg: '4px', input: '3px', launcher: '6px', avatar: '4px' };
    }
    if (preset === 'soft') {
      return { panel: '10px', msg: '8px', input: '6px', launcher: '12px', avatar: '7px' };
    }
    return { panel: '18px', msg: '14px', input: '10px', launcher: '16px', avatar: '10px' };
  }

  function mergeQuickButtons(cfg) {
    var list = [];
    var seen = {};
    if (cfg && Array.isArray(cfg.quickButtons)) {
      cfg.quickButtons.forEach(function (item) {
        var t = String(item || '').trim();
        if (t && !seen[t]) {
          seen[t] = true;
          list.push(t);
        }
      });
    }
    if (cfg && Array.isArray(cfg.quickSuggestions)) {
      cfg.quickSuggestions.forEach(function (item) {
        var t = String(item || '').trim();
        if (t && !seen[t]) {
          seen[t] = true;
          list.push(t);
        }
      });
    }
    return list.slice(0, 5);
  }

  function createWidget(options) {
    var chatbotId = options.chatbotId;
    var apiBase = options.apiBase;
    var container = options.container || document.body;
    var embeddedMode = Boolean(options.embedded);

    if (!chatbotId) return null;

    var prev = document.getElementById(MOUNT_ID);
    if (prev && prev.parentNode) prev.parentNode.removeChild(prev);

    var host = document.createElement('div');
    host.id = MOUNT_ID;
    if (embeddedMode) {
      host.style.width = '100%';
      host.style.height = '100%';
      host.style.display = 'block';
    }
    container.appendChild(host);

    var shadow = host.attachShadow({ mode: 'open' });

    var state = {
      open: embeddedMode || Boolean(options.defaultOpen),
      loadingConfig: true,
      sending: false,
      config: null,
      error: null,
      conversationId: null,
      messages: [],
    };

    try {
      state.conversationId = localStorage.getItem(storageKeyForConv(chatbotId));
    } catch (_) {}

    var visitorId = getOrCreateVisitorId();

    var styleEl = document.createElement('style');
    shadow.appendChild(styleEl);

    function writeStyles(cfg) {
      var font = (cfg && cfg.fontFamily) || 'DM Sans';
      var fontStack = font === 'system-ui'
        ? 'system-ui, -apple-system, sans-serif'
        : '"' + font + '", system-ui, -apple-system, sans-serif';
      ensureFontLoaded(font);

      var r = radiusTokens(cfg && cfg.borderRadius);
      var posLeft = cfg && cfg.launcherPosition === 'left';
      var primary = (cfg && cfg.primaryColor) || '#2563EB';
      var accent = (cfg && cfg.accentColor) || '#0F172A';
      var boxBg = (cfg && cfg.boxBgColor) || '#F8FAFC';
      var panelBg = (cfg && cfg.panelBgColor) || '#FFFFFF';
      var botBubble = (cfg && cfg.botBubbleColor) || '#FFFFFF';
      var botText = (cfg && cfg.botTextColor) || '#0F172A';
      var userText = (cfg && cfg.userTextColor) || '#FFFFFF';

      var wrapPos = embeddedMode
        ? 'width:100%;height:100%;position:relative;'
        : 'position:fixed;bottom:16px;' + (posLeft ? 'left:16px;' : 'right:16px;') + 'z-index:2147483000;';

      var panelPos = embeddedMode
        ? 'width:100%;height:100%;'
        : 'width:min(392px, calc(100vw - 24px));height:min(560px, calc(100dvh - 94px));position:absolute;bottom:68px;' + (posLeft ? 'left:0;' : 'right:0;');

      var mobileCss = embeddedMode
        ? ''
        : '@media (max-width: 520px){' +
            '.nb-wrap{bottom:12px;' + (posLeft ? 'left:12px;' : 'right:12px;') + '}' +
            '.nb-panel{position:fixed;left:8px;right:8px;bottom:74px;width:auto;height:min(560px, calc(100dvh - 88px));max-height:calc(100dvh - 88px);}' +
            '.nb-launcher{height:50px;padding:0 14px;font-size:13.5px;}' +
          '}';

      styleEl.textContent =
        ':host { font-family: ' + fontStack + '; color: ' + botText + '; }' +
        '.nb-wrap { ' + wrapPos + ' }' +
        '.nb-launcher { min-width: 56px; height: 56px; padding: 0 16px; border-radius: ' + r.launcher + '; border: none; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 8px; background: ' + primary + '; color: ' + userText + '; font-family: inherit; font-weight: 600; font-size: 14px; box-shadow: 0 12px 28px rgba(15,23,42,0.22); transition: transform 160ms cubic-bezier(0.16,1,0.3,1), opacity 160ms; }' +
        '.nb-launcher:hover { transform: translateY(-2px); }' +
        '.nb-panel { ' + panelPos + ' background: ' + panelBg + '; border: 1px solid #e2e8f0; border-radius: ' + r.panel + '; box-shadow: 0 20px 50px rgba(15,23,42,0.16); display: flex; flex-direction: column; overflow: hidden; font-family: inherit; }' +
        '.nb-hidden { display: none !important; }' +
        '.nb-head { padding: 13px 15px; background: ' + primary + '; color: ' + userText + '; display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-shrink: 0; }' +
        '.nb-head-info { display: flex; align-items: center; gap: 10px; min-width: 0; }' +
        '.nb-avatar { width: 36px; height: 36px; border-radius: ' + r.avatar + '; object-fit: cover; background: rgba(255,255,255,0.18); flex-shrink: 0; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 14px; overflow: hidden; }' +
        '.nb-title { font-size: 15px; font-weight: 600; margin: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }' +
        '.nb-sub { font-size: 11.5px; opacity: 0.9; margin: 2px 0 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }' +
        '.nb-head-actions { display: flex; align-items: center; gap: 6px; flex-shrink: 0; }' +
        '.nb-icon-btn { background: rgba(255,255,255,0.16); border: none; color: inherit; border-radius: 8px; padding: 7px 10px; min-height: 34px; cursor: pointer; font-family: inherit; font-size: 12px; font-weight: 500; }' +
        '.nb-icon-btn:hover { background: rgba(255,255,255,0.28); }' +
        '.nb-notice { padding: 8px 13px; background: #fffbeb; color: #92400e; border-bottom: 1px solid #fde68a; font-size: 12px; line-height: 1.4; flex-shrink: 0; }' +
        '.nb-messages { flex: 1; overflow-y: auto; padding: 14px; display: flex; flex-direction: column; gap: 10px; background: ' + boxBg + '; }' +
        '.nb-msg { max-width: 86%; padding: 10px 13px; border-radius: ' + r.msg + '; font-size: 13.5px; line-height: 1.48; white-space: pre-wrap; word-break: break-word; }' +
        '.nb-msg-user { align-self: flex-end; background: ' + primary + '; color: ' + userText + '; border-bottom-right-radius: 4px; }' +
        '.nb-msg-bot { align-self: flex-start; background: ' + botBubble + '; color: ' + botText + '; border: 1px solid #e2e8f0; border-bottom-left-radius: 4px; }' +
        '.nb-meta { font-size: 11px; color: #64748b; margin-top: 4px; }' +
        '.nb-suggestions { padding: 8px 14px 6px; display: flex; flex-wrap: wrap; gap: 6px; background: ' + boxBg + '; border-top: 1px solid #eef2f6; }' +
        '.nb-sugg-btn { background: ' + botBubble + '; border: 1px solid #cbd5e1; color: ' + accent + '; border-radius: ' + r.input + '; padding: 7px 11px; font-family: inherit; font-size: 12px; cursor: pointer; text-align: left; }' +
        '.nb-sugg-btn:hover { border-color: ' + primary + '; }' +
        '.nb-typing { font-size: 12px; color: #64748b; padding: 4px 2px; }' +
        '.nb-error { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; border-radius: 8px; padding: 8px 10px; font-size: 12px; }' +
        '.nb-form { display: flex; gap: 8px; padding: 10px 12px; background: ' + panelBg + '; border-top: 1px solid #e2e8f0; flex-shrink: 0; }' +
        '.nb-input { flex: 1; min-width: 0; min-height: 40px; border: 1px solid #cbd5e1; border-radius: ' + r.input + '; padding: 9px 12px; font-size: 14px; font-family: inherit; outline: none; color: ' + botText + '; background: #fff; }' +
        '.nb-input:focus { border-color: ' + primary + '; }' +
        '.nb-send { min-height: 40px; border: none; border-radius: ' + r.input + '; padding: 9px 15px; font-size: 13px; font-weight: 600; font-family: inherit; background: ' + primary + '; color: ' + userText + '; cursor: pointer; white-space: nowrap; }' +
        '.nb-send:disabled { opacity: 0.55; cursor: not-allowed; }' +
        mobileCss;
    }

    writeStyles(null);

    var wrap = document.createElement('div');
    wrap.className = 'nb-wrap';
    shadow.appendChild(wrap);

    var panel = document.createElement('section');
    panel.className = 'nb-panel' + (state.open ? '' : ' nb-hidden');
    panel.setAttribute('aria-label', 'Ventana de chat');

    var launcher = null;
    if (!embeddedMode) {
      launcher = document.createElement('button');
      launcher.type = 'button';
      launcher.className = 'nb-launcher';
      launcher.setAttribute('aria-label', 'Abrir asistente de chat');
      launcher.textContent = 'Chat';
      launcher.addEventListener('click', function () {
        state.open = !state.open;
        renderPanelVisibility();
      });
      wrap.appendChild(launcher);
    }

    var head = document.createElement('div');
    head.className = 'nb-head';

    var headInfo = document.createElement('div');
    headInfo.className = 'nb-head-info';
    var avatarBox = document.createElement('div');
    avatarBox.className = 'nb-avatar';
    var titleWrap = document.createElement('div');
    titleWrap.style.minWidth = '0';
    var titleEl = document.createElement('h3');
    titleEl.className = 'nb-title';
    titleEl.textContent = 'Asistente';
    var subEl = document.createElement('p');
    subEl.className = 'nb-sub';
    subEl.textContent = 'En línea';
    titleWrap.appendChild(titleEl);
    titleWrap.appendChild(subEl);
    headInfo.appendChild(avatarBox);
    headInfo.appendChild(titleWrap);

    var headActions = document.createElement('div');
    headActions.className = 'nb-head-actions';
    var resetBtn = document.createElement('button');
    resetBtn.type = 'button';
    resetBtn.className = 'nb-icon-btn';
    resetBtn.textContent = 'Nuevo';
    resetBtn.setAttribute('aria-label', 'Reiniciar conversación');
    resetBtn.addEventListener('click', function () {
      state.conversationId = null;
      try { localStorage.removeItem(storageKeyForConv(chatbotId)); } catch (_) {}
      state.messages = [];
      if (state.config && state.config.welcomeMessage) {
        state.messages.push({
          id: 'welcome',
          sender: 'bot_logic',
          content: state.config.welcomeMessage,
          meta: '',
        });
      }
      state.error = null;
      renderSuggestions(mergeQuickButtons(state.config));
      renderMessages();
    });
    headActions.appendChild(resetBtn);

    if (!embeddedMode) {
      var closeBtn = document.createElement('button');
      closeBtn.type = 'button';
      closeBtn.className = 'nb-icon-btn';
      closeBtn.textContent = 'Cerrar';
      closeBtn.setAttribute('aria-label', 'Cerrar chat');
      closeBtn.addEventListener('click', function () {
        state.open = false;
        renderPanelVisibility();
      });
      headActions.appendChild(closeBtn);
    }

    head.appendChild(headInfo);
    head.appendChild(headActions);
    panel.appendChild(head);

    var noticeBox = document.createElement('div');
    noticeBox.className = 'nb-notice nb-hidden';
    panel.appendChild(noticeBox);

    var messagesBox = document.createElement('div');
    messagesBox.className = 'nb-messages';
    panel.appendChild(messagesBox);

    var suggestionsBox = document.createElement('div');
    suggestionsBox.className = 'nb-suggestions nb-hidden';
    panel.appendChild(suggestionsBox);

    var form = document.createElement('form');
    form.className = 'nb-form';
    var input = document.createElement('input');
    input.type = 'text';
    input.className = 'nb-input';
    input.placeholder = 'Escribe tu consulta...';
    input.setAttribute('aria-label', 'Mensaje para el asistente');
    var sendBtn = document.createElement('button');
    sendBtn.type = 'submit';
    sendBtn.className = 'nb-send';
    sendBtn.textContent = 'Enviar';
    form.appendChild(input);
    form.appendChild(sendBtn);
    panel.appendChild(form);

    wrap.appendChild(panel);

    function renderPanelVisibility() {
      if (state.open) {
        panel.classList.remove('nb-hidden');
        setTimeout(function () { input.focus(); }, 30);
      } else {
        panel.classList.add('nb-hidden');
      }
    }

    function applyTheme() {
      writeStyles(state.config);
      titleEl.textContent = (state.config && state.config.name) || 'Asistente';
      var baseSub = (state.config && state.config.subtitle) || 'En línea';
      if (state.config && state.config.status === 'maintenance') {
        subEl.textContent = 'En mantenimiento';
        noticeBox.textContent = state.config.maintenanceMessage || 'El asistente está en mantenimiento temporal.';
        noticeBox.classList.remove('nb-hidden');
      } else if (state.config && state.config.withinBusinessHours === false) {
        subEl.textContent = 'Fuera de horario';
        if (state.config.offHoursMessage) {
          noticeBox.textContent = state.config.offHoursMessage;
          noticeBox.classList.remove('nb-hidden');
        } else {
          noticeBox.classList.add('nb-hidden');
        }
      } else {
        subEl.textContent = baseSub;
        noticeBox.classList.add('nb-hidden');
      }
      input.placeholder = (state.config && state.config.placeholderText) || 'Escribe tu consulta...';

      avatarBox.textContent = '';
      var fallbackChar = ((state.config && state.config.name) || 'A').slice(0, 1).toUpperCase();
      if (state.config && isSafeLogoUrl(state.config.logoUrl)) {
        var img = document.createElement('img');
        img.src = state.config.logoUrl;
        img.alt = state.config.name || 'Logo';
        img.style.width = '100%';
        img.style.height = '100%';
        img.style.objectFit = 'cover';
        img.onerror = function () {
          avatarBox.textContent = fallbackChar;
        };
        avatarBox.appendChild(img);
      } else {
        avatarBox.textContent = fallbackChar;
      }

      if (launcher) {
        launcher.textContent = '';
        if (state.config && isSafeLogoUrl(state.config.logoUrl)) {
          var lImg = document.createElement('img');
          lImg.src = state.config.logoUrl;
          lImg.alt = state.config.name || 'Abrir chat';
          lImg.style.width = '24px';
          lImg.style.height = '24px';
          lImg.style.borderRadius = '6px';
          lImg.style.objectFit = 'cover';
          launcher.appendChild(lImg);
        }
        var lSpan = document.createElement('span');
        lSpan.textContent = (state.config && state.config.name) ? state.config.name : 'Chat';
        launcher.appendChild(lSpan);
      }
    }

    function renderSuggestions(list) {
      suggestionsBox.textContent = '';
      if (!list || list.length === 0) {
        suggestionsBox.classList.add('nb-hidden');
        return;
      }
      suggestionsBox.classList.remove('nb-hidden');
      list.forEach(function (label) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'nb-sugg-btn';
        btn.textContent = label;
        btn.addEventListener('click', function () {
          submitUserText(label);
        });
        suggestionsBox.appendChild(btn);
      });
    }

    function renderMessages() {
      messagesBox.textContent = '';

      state.messages.forEach(function (m) {
        var row = document.createElement('div');
        row.style.display = 'flex';
        row.style.flexDirection = 'column';
        row.style.alignItems = m.sender === 'user' ? 'flex-end' : 'flex-start';

        var bubble = document.createElement('div');
        bubble.className = 'nb-msg ' + (m.sender === 'user' ? 'nb-msg-user' : 'nb-msg-bot');
        bubble.textContent = m.content;
        row.appendChild(bubble);

        if (m.meta) {
          var meta = document.createElement('div');
          meta.className = 'nb-meta';
          meta.textContent = m.meta;
          row.appendChild(meta);
        }
        messagesBox.appendChild(row);
      });

      if (state.sending) {
        var typing = document.createElement('div');
        typing.className = 'nb-typing';
        typing.textContent = 'Escribiendo respuesta...';
        messagesBox.appendChild(typing);
      }

      if (state.error) {
        var err = document.createElement('div');
        err.className = 'nb-error';
        err.textContent = state.error;
        messagesBox.appendChild(err);
      }

      messagesBox.scrollTop = messagesBox.scrollHeight;
    }

    function metaLabelForSender(sender) {
      if (sender === 'human_operator') return 'Asesor';
      return (state.config && state.config.name) || 'Asistente';
    }

    async function submitUserText(rawText) {
      var text = (rawText || '').trim();
      if (!text || state.sending) return;

      state.error = null;
      state.sending = true;
      sendBtn.disabled = true;
      renderSuggestions([]);
      state.messages.push({ id: 'u_' + Date.now(), sender: 'user', content: text });
      renderMessages();

      var useSse = !state.config || state.config.sseEnabled !== false;
      var payload = {
        chatbotId: chatbotId,
        conversationId: state.conversationId,
        visitorId: visitorId,
        message: text,
      };

      try {
        if (useSse) {
          var resp = await fetch(apiBase + '/api/widget/chat/stream', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
          });

          if (!resp.ok || !resp.body) {
            var errJson = await resp.json().catch(function () { return {}; });
            throw new Error(errJson.error || 'Error de conexión con el servidor.');
          }

          var botEntry = {
            id: 'b_' + Date.now(),
            sender: 'bot_logic',
            content: '',
            meta: '',
          };
          state.messages.push(botEntry);

          var reader = resp.body.getReader();
          var decoder = new TextDecoder();
          var buffer = '';

          while (true) {
            var step = await reader.read();
            if (step.done) break;
            buffer += decoder.decode(step.value, { stream: true });
            var lines = buffer.split('\n\n');
            buffer = lines.pop() || '';
            for (var i = 0; i < lines.length; i++) {
              var line = lines[i].trim();
              if (!line.startsWith('data:')) continue;
              var evt = JSON.parse(line.slice(5).trim());
              if (evt.type === 'chunk') {
                botEntry.content += evt.text;
                renderMessages();
              } else if (evt.type === 'done') {
                state.conversationId = evt.conversationId;
                try { localStorage.setItem(storageKeyForConv(chatbotId), evt.conversationId); } catch (_) {}
                botEntry.sender = evt.sender || 'bot_logic';
                botEntry.meta = metaLabelForSender(botEntry.sender);
                if (evt.suggestions && evt.suggestions.length > 0) {
                  renderSuggestions(evt.suggestions);
                }
              } else if (evt.type === 'error') {
                state.messages.pop();
                throw new Error(evt.error || 'No se pudo procesar tu consulta.');
              }
            }
          }
        } else {
          var res = await fetch(apiBase + '/api/widget/chat', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
          });
          var data = await res.json();
          if (!res.ok) throw new Error(data.error || 'No se pudo procesar el mensaje.');
          state.conversationId = data.conversationId;
          try { localStorage.setItem(storageKeyForConv(chatbotId), data.conversationId); } catch (_) {}
          state.messages.push({
            id: data.reply.id,
            sender: data.reply.sender,
            content: data.reply.content,
            meta: metaLabelForSender(data.reply.sender),
          });
          renderSuggestions(data.suggestions || []);
        }
      } catch (err) {
        state.error = err && err.message ? err.message : 'Ocurrió un error al responder.';
      } finally {
        state.sending = false;
        sendBtn.disabled = false;
        renderMessages();
      }
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var val = input.value;
      input.value = '';
      submitUserText(val);
    });

    async function init() {
      applyTheme();
      try {
        var res = await fetch(apiBase + '/api/widget/config/' + encodeURIComponent(chatbotId));
        var cfg = await res.json();
        if (!res.ok) throw new Error(cfg.error || 'Configuración no disponible.');
        state.config = cfg;
        applyTheme();
        renderSuggestions(mergeQuickButtons(cfg));

        if (state.conversationId) {
          var hRes = await fetch(
            apiBase + '/api/widget/conversations/' + encodeURIComponent(state.conversationId) + '?chatbotId=' + encodeURIComponent(chatbotId)
          );
          if (hRes.ok) {
            var hData = await hRes.json();
            if (hData.messages && hData.messages.length > 0) {
              state.messages = hData.messages.map(function (m) {
                return {
                  id: m.id,
                  sender: m.sender,
                  content: m.content,
                  meta: m.sender === 'user' ? '' : metaLabelForSender(m.sender),
                };
              });
            }
          }
        }

        if (state.messages.length === 0 && cfg.welcomeMessage) {
          state.messages.push({
            id: 'welcome',
            sender: 'bot_logic',
            content: cfg.welcomeMessage,
            meta: '',
          });
        }
      } catch (err) {
        state.error = err && err.message ? err.message : 'No se pudo cargar el asistente.';
      } finally {
        state.loadingConfig = false;
        renderMessages();
      }
    }

    init();

    return {
      destroy: function () {
        if (host.parentNode) host.parentNode.removeChild(host);
      },
      sendMessage: function (text) {
        return submitUserText(text);
      },
    };
  }

  window.NexoBotWidget = {
    mount: createWidget,
  };

  if (currentScript) {
    var autoBotId = currentScript.getAttribute('data-chatbot-id');
    if (autoBotId) {
      var boot = function () {
        createWidget({
          chatbotId: autoBotId,
          apiBase: resolveApiBase(currentScript),
        });
      };
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
      } else {
        boot();
      }
    }
  }
})();
