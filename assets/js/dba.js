document.addEventListener('DOMContentLoaded', () => {
    const btnLogout = document.getElementById('btnLogout');
    if (btnLogout) btnLogout.addEventListener('click', logout);

    document.querySelectorAll('.tab-btn[data-tab]').forEach((btn) => {
        btn.addEventListener('click', () => switchTab(btn.dataset.tab, btn));
    });

    const btnForceSync = document.getElementById('btnForceSync');
    if (btnForceSync) btnForceSync.addEventListener('click', forceSync);

    const btnResetDemo = document.getElementById('btnResetDemo');
    if (btnResetDemo) btnResetDemo.addEventListener('click', resetDemo);

    const btnRefreshAudit = document.getElementById('btnRefreshAudit');
    if (btnRefreshAudit) btnRefreshAudit.addEventListener('click', loadDba);

    const btnInspectFragment = document.getElementById('btnInspectFragment');
    if (btnInspectFragment) btnInspectFragment.addEventListener('click', inspectFragment);

    const btnDeleteEventDba = document.getElementById('btnDeleteEventDba');
    if (btnDeleteEventDba) btnDeleteEventDba.addEventListener('click', deleteEventDba);

    loadDba();
    setInterval(loadDba, 6000);
});

async function loadDba() {
    const res = await apiCall('get_dba_overview', null, 'GET');
    if (!res.ok) return;

    const nodos = res.catalogo.nodos;
    ['mx', 'us', 'eu', 'cache_global', 'cdn'].forEach(id => {
        const n = nodos[id];
        if (!n) return;
        const g = document.getElementById(`svg-node-${id}`);
        const sub = document.getElementById(`svg-sub-${id}`);
        if (g) {
            g.setAttribute('class', `svg-node state-${n.estado}`);
        }
        if (sub && id !== 'cdn') {
            sub.textContent = n.estado === 'failover' ? 'respaldo activo' : n.estado;
        }
    });

    const ctrl = document.getElementById('nodesControlList');
    ctrl.innerHTML = ['mx', 'us', 'eu'].map(id => {
        const n = nodos[id];
        return `
            <div class="node-control-item">
                <div>
                    <strong>${escapeHtml(n.nombre)}</strong>
                    <small class="muted"> · ${escapeHtml(n.ubicacion)} (${n.latencia_ms} ms)</small>
                    <div>Estado: <span class="badge-state st-${n.estado}">${escapeHtml(n.estado.toUpperCase())}</span></div>
                </div>
                <div class="btn-group">
                    <button class="btn btn-xs ${n.estado === 'online' ? 'btn-primary' : 'btn-outline'}" data-node="${id}" data-state="online">Online</button>
                    <button class="btn btn-xs ${n.estado === 'failover' ? 'btn-warn' : 'btn-outline'}" data-node="${id}" data-state="failover">Failover</button>
                    <button class="btn btn-xs ${n.estado === 'offline' ? 'btn-danger' : 'btn-outline'}" data-node="${id}" data-state="offline">Offline</button>
                </div>
            </div>
        `;
    }).join('');

    ctrl.querySelectorAll('[data-node][data-state]').forEach((btn) => {
        btn.addEventListener('click', () => setNode(btn.dataset.node, btn.dataset.state));
    });

    document.getElementById('catalogTableBody').innerHTML = res.catalogo.fragmentos.map(f => `
        <tr>
            <td><strong>${escapeHtml(f.tabla)}</strong></td>
            <td>${escapeHtml(f.tipo)}</td>
            <td><code>${escapeHtml(f.fragmentos)}</code></td>
            <td>${escapeHtml(f.ubicacion)}</td>
            <td>${escapeHtml(f.replicacion)}</td>
        </tr>
    `).join('');

    const counts = res.conteo_fragmentos;
    document.getElementById('fragmentCountsGrid').innerHTML = Object.entries(counts).map(([reg, map]) => `
        <div class="subcard">
            <h4>Nodo ${reg.toUpperCase()}</h4>
            ${Object.entries(map).map(([k, v]) => `<div class="kv-row"><code>${k}</code><strong>${v} reg.</strong></div>`).join('')}
        </div>
    `).join('');

    document.getElementById('auditTableBody').innerHTML = res.logs.slice(0, 25).map(l => `
        <tr>
            <td>${escapeHtml(l.timestamp)}</td>
            <td><span class="region-pill">${escapeHtml(l.nodo)}</span></td>
            <td><code>${escapeHtml(l.operacion)}</code></td>
            <td>${escapeHtml(l.detalle)}</td>
        </tr>
    `).join('');
}

async function setNode(nodeId, estado) {
    await apiCall('toggle_node_state', { node_id: nodeId, estado });
    loadDba();
}

async function forceSync() {
    await apiCall('sync_replicas');
    loadDba();
}

async function resetDemo() {
    if (!confirm('¿Reiniciar todos los nodos y datos a su estado inicial?')) return;
    await apiCall('reset_demo');
    loadDba();
}

async function inspectFragment() {
    const frag = document.getElementById('inspectFragmentSelect').value;
    const container = document.getElementById('fragmentInspectResult');
    container.innerHTML = '<p class="muted">Consultando Cassandra...</p>';
    const res = await apiCall(`dba_inspect_fragment&fragment=${encodeURIComponent(frag)}`, null, 'GET');
    if (!res.ok) {
        container.innerHTML = `<p class="feedback error">${escapeHtml(res.error)}</p>`;
        return;
    }
    if (!res.rows || res.rows.length === 0) {
        container.innerHTML = '<p class="muted">Fragmento vacío (0 registros).</p>';
        return;
    }
    const cols = Object.keys(res.rows[0]);
    container.innerHTML = `
        <table class="data-table">
            <thead><tr>${cols.map(c => `<th>${escapeHtml(c)}</th>`).join('')}</tr></thead>
            <tbody>
                ${res.rows.map(r => `<tr>${cols.map(c => `<td>${escapeHtml(r[c] ?? 'null')}</td>`).join('')}</tr>`).join('')}
            </tbody>
        </table>
    `;
}

async function deleteEventDba() {
    const id = Number(document.getElementById('deleteEventIdInput').value);
    const fb = document.getElementById('dbaDeleteFb');
    fb.className = 'feedback';
    if (!id) {
        fb.className = 'feedback error';
        fb.textContent = 'Ingresa un ID de evento válido.';
        return;
    }
    const res = await apiCall('dba_delete_event', { id_evento: id });
    if (res.ok) {
        fb.className = 'feedback success';
        fb.textContent = `Evento #${id} eliminado del nodo ${res.region.toUpperCase()} y Caché Global.`;
        loadDba();
    } else {
        fb.className = 'feedback error';
        fb.textContent = res.error;
    }
}
