/**
 * Helpers globales de TicketGlobal (fetch API, tabs, escape HTML, QR visual dinámico).
 */

async function apiCall(action, body = null, method = 'POST') {
    const rawAction = String(action);
    const ampIdx = rawAction.indexOf('&');
    const actionName = ampIdx === -1 ? rawAction : rawAction.slice(0, ampIdx);
    const extraQuery = ampIdx === -1 ? '' : rawAction.slice(ampIdx + 1);
    let url = `api.php?action=${encodeURIComponent(actionName)}`;
    if (extraQuery) {
        url += `&${extraQuery}`;
    }
    const opts = { method, headers: {} };
    if (method === 'GET' && body !== null && typeof body === 'object') {
        const qs = new URLSearchParams(body).toString();
        if (qs) url += `&${qs}`;
    } else if (method !== 'GET' && body !== null) {
        opts.headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
    }
    const resp = await fetch(url, opts);
    try {
        return await resp.json();
    } catch {
        return { ok: false, error: 'Respuesta inválida del servidor.' };
    }
}

async function logout() {
    await apiCall('logout');
    window.location.href = 'index.php';
}

function switchTab(tabId, btn) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    const target = document.getElementById(tabId);
    if (target) target.classList.add('active');
    if (btn) btn.classList.add('active');
}

function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * Genera una matriz SVG determinística a partir del código QR dinámico
 * para visualizar el boleto sin librerías externas.
 */
function renderVisualQr(code) {
    const size = 9;
    let seed = 0;
    for (let i = 0; i < code.length; i++) {
        seed = (seed * 31 + code.charCodeAt(i)) >>> 0;
    }
    let cells = '';
    const cellSize = 10;
    for (let r = 0; r < size; r++) {
        for (let c = 0; c < size; c++) {
            const isCorner = (r < 2 && c < 2) || (r < 2 && c >= size - 2) || (r >= size - 2 && c < 2);
            seed = (seed * 1664525 + 1013904223) >>> 0;
            const on = isCorner || ((seed >>> 28) & 1) === 1;
            if (on) {
                cells += `<rect x="${c * cellSize}" y="${r * cellSize}" width="${cellSize - 1}" height="${cellSize - 1}" rx="1.5" fill="#0f172a"/>`;
            }
        }
    }
    return `<svg width="90" height="90" viewBox="0 0 90 90" class="qr-svg">${cells}</svg>`;
}
