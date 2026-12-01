let bearerToken = null;

export function setAuthToken(token) {
  bearerToken = token || null;
}

export function getAuthToken() {
  return bearerToken;
}

export function clearAuthToken() {
  bearerToken = null;
}

export async function apiRequest(path, options = {}) {
  const headers = Object.assign(
    { 'Content-Type': 'application/json' },
    options.headers || {}
  );
  if (bearerToken) {
    headers['Authorization'] = 'Bearer ' + bearerToken;
  }

  const fetchOpts = {
    method: options.method || 'GET',
    headers,
  };
  if (options.body !== undefined) {
    fetchOpts.body = typeof options.body === 'string' ? options.body : JSON.stringify(options.body);
  }

  const res = await fetch(path, fetchOpts);
  const text = await res.text();
  let data = {};
  try {
    data = text ? JSON.parse(text) : {};
  } catch (_) {
    data = { error: text || 'Respuesta inválida del servidor.' };
  }

  if (!res.ok) {
    const err = new Error(data.error || 'Error en la solicitud (' + res.status + ').');
    err.status = res.status;
    err.payload = data;
    throw err;
  }

  return data;
}

export function clearNode(node) {
  while (node.firstChild) {
    node.removeChild(node.firstChild);
  }
}

export function el(tag, attrs = {}, ...children) {
  const node = document.createElement(tag);
  if (attrs && typeof attrs === 'object') {
    for (const [key, val] of Object.entries(attrs)) {
      if (val === null || val === undefined || val === false) continue;
      if (key === 'className') {
        node.className = String(val);
      } else if (key === 'text') {
        node.textContent = String(val);
      } else if (key.startsWith('on') && typeof val === 'function') {
        node.addEventListener(key.slice(2).toLowerCase(), val);
      } else if (key === 'dataset' && typeof val === 'object') {
        for (const [dk, dv] of Object.entries(val)) {
          node.dataset[dk] = String(dv);
        }
      } else if (key === 'style' && typeof val === 'object') {
        Object.assign(node.style, val);
      } else if (val === true) {
        node.setAttribute(key, '');
      } else {
        node.setAttribute(key, String(val));
      }
    }
  }

  const append = (child) => {
    if (child === null || child === undefined || child === false) return;
    if (Array.isArray(child)) {
      child.forEach(append);
      return;
    }
    if (child instanceof Node) {
      node.appendChild(child);
    } else {
      node.appendChild(document.createTextNode(String(child)));
    }
  };

  children.forEach(append);
  return node;
}

export function formatTimeAgo(iso) {
  if (!iso) return '—';
  const ts = Date.parse(iso);
  if (Number.isNaN(ts)) return iso;
  const diffSec = Math.max(0, Math.floor((Date.now() - ts) / 1000));
  if (diffSec < 60) return 'hace ' + diffSec + ' s';
  const mins = Math.floor(diffSec / 60);
  if (mins < 60) return 'hace ' + mins + ' min';
  const hrs = Math.floor(mins / 60);
  if (hrs < 24) return 'hace ' + hrs + ' h';
  const days = Math.floor(hrs / 24);
  return 'hace ' + days + ' d';
}

export function formatDateTime(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString('es-ES', {
    day: '2-digit',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function formatUsd(val) {
  const num = Number(val || 0);
  return '$' + num.toFixed(4);
}

let toastTimer = null;
export function showToast(message) {
  const prev = document.getElementById('nb-global-toast');
  if (prev && prev.parentNode) prev.parentNode.removeChild(prev);
  if (toastTimer) clearTimeout(toastTimer);

  const node = el('div', { id: 'nb-global-toast', className: 'nb-toast', role: 'status', text: message });
  document.body.appendChild(node);
  toastTimer = setTimeout(() => {
    if (node.parentNode) node.parentNode.removeChild(node);
  }, 3200);
}
