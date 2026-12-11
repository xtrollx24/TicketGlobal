document.addEventListener('DOMContentLoaded', () => {
    const btnLogout = document.getElementById('btnLogout');
    if (btnLogout) btnLogout.addEventListener('click', logout);

    document.querySelectorAll('.tab-btn[data-tab]').forEach((btn) => {
        btn.addEventListener('click', () => switchTab(btn.dataset.tab, btn));
    });

    const btnRefreshStats = document.getElementById('btnRefreshStats');
    if (btnRefreshStats) btnRefreshStats.addEventListener('click', loadStats);

    const form = document.getElementById('createEventForm');
    if (form) {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(e.target);
            const payload = Object.fromEntries(fd.entries());
            const fb = document.getElementById('createEventFb');
            fb.className = 'feedback';
            fb.textContent = 'Publicando evento...';

            const res = await apiCall('create_event', payload);
            if (res.ok) {
                fb.className = 'feedback success';
                fb.textContent = 'Evento publicado correctamente.';
                e.target.reset();
                loadStats();
            } else {
                fb.className = 'feedback error';
                fb.textContent = res.error;
            }
        });
    }

    const updateForm = document.getElementById('updatePricesForm');
    if (updateForm) {
        updateForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(e.target);
            const payload = Object.fromEntries(fd.entries());
            const fb = document.getElementById('updatePricesFb');
            fb.className = 'feedback';
            fb.textContent = 'Actualizando precios en el nodo regional...';

            const res = await apiCall('update_event_prices', payload);
            if (res.ok) {
                fb.className = 'feedback success';
                fb.textContent = `Precios actualizados en ${res.actualizados} asientos (${res.nodo}).`;
                loadStats();
            } else {
                fb.className = 'feedback error';
                fb.textContent = res.error;
            }
        });
    }

    const validateForm = document.getElementById('validateQrForm');
    if (validateForm) {
        validateForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(e.target);
            const payload = Object.fromEntries(fd.entries());
            const fb = document.getElementById('validateQrFb');
            fb.className = 'feedback';
            fb.textContent = 'Validando boleto...';

            const res = await apiCall('validate_qr', payload);
            if (res.ok) {
                fb.className = 'feedback success';
                fb.textContent = `ACCESO AUTORIZADO · ${res.evento} · ${res.asiento} (Compra #${res.id_compra}, ${res.nodo}).`;
            } else {
                fb.className = 'feedback error';
                fb.textContent = res.error;
            }
        });
    }

    loadStats();
    setInterval(loadStats, 8000);
});

async function loadStats() {
    const res = await apiCall('get_organizer_stats', null, 'GET');
    if (!res.ok) return;
    const r = res.resumen;
    document.getElementById('kpiGrid').innerHTML = `
        <div class="kpi-card">
            <span>Ingresos Totales</span>
            <strong>$${Number(r.ingresos_totales).toLocaleString('es-MX', { minimumFractionDigits: 2 })}</strong>
        </div>
        <div class="kpi-card">
            <span>Boletos Vendidos</span>
            <strong>${r.boletos_vendidos}</strong>
        </div>
        <div class="kpi-card">
            <span>Asientos Congelados (5m)</span>
            <strong>${r.asientos_congelados}</strong>
        </div>
        <div class="kpi-card">
            <span>Asientos Disponibles</span>
            <strong>${r.asientos_disponibles}</strong>
        </div>
    `;

    const editSelect = document.getElementById('editEventSelect');
    if (editSelect && res.eventos) {
        const currentVal = editSelect.value;
        editSelect.innerHTML = res.eventos.map(ev =>
            `<option value="${ev.id_evento}">${escapeHtml(ev.nombre_evento)} (${escapeHtml(ev.pais_sede)})</option>`
        ).join('');
        if (currentVal) editSelect.value = currentVal;
    }

    const container = document.getElementById('eventsChartContainer');
    container.innerHTML = res.eventos.map(ev => {
        const pctSold = ev.total_asientos ? Math.round((ev.vendidos / ev.total_asientos) * 100) : 0;
        const pctFrozen = ev.total_asientos ? Math.round((ev.congelados / ev.total_asientos) * 100) : 0;
        return `
            <div class="chart-item">
                <div class="chart-head">
                    <div>
                        <strong>${escapeHtml(ev.nombre_evento)}</strong>
                        <small class="muted"> · ${escapeHtml(ev.nodo)}</small>
                    </div>
                    <strong>$${Number(ev.ingresos).toLocaleString('es-MX')}</strong>
                </div>
                <div class="progress-track">
                    <div class="progress-sold" style="width:${pctSold}%"></div>
                    <div class="progress-frozen" style="width:${pctFrozen}%"></div>
                </div>
                <div class="chart-meta">
                    <span>Vendidos: ${ev.vendidos}/${ev.total_asientos} (${pctSold}%)</span>
                    <span>Congelados: ${ev.congelados}</span>
                    <span>Libres: ${ev.disponibles}</span>
                </div>
            </div>
        `;
    }).join('');
}
