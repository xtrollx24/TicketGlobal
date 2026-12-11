(() => {
    let currentUserId = 0;
    let queuePassedInit = false;
    let currentEventId = null;
    let allEvents = [];
    let activeRegionFilter = 'all';
    let searchQuery = '';
    let currentSeats = [];
    let seatPollTimer = null;
    let countdownTimer = null;
    let ticketRefreshTimer = null;

    document.addEventListener('DOMContentLoaded', () => {
        currentUserId = Number(document.body.dataset.userId || 0);
        queuePassedInit = document.body.dataset.queuePassed === '1';

        const btnLogout = document.getElementById('btnLogout');
        if (btnLogout) btnLogout.addEventListener('click', logout);

        document.querySelectorAll('.tab-btn[data-tab]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const tabId = btn.dataset.tab;
                switchTab(tabId, btn);
                if (tabId === 'tab-asientos' && !currentEventId && allEvents.length > 0) {
                    selectEvent(Number(allEvents[0].id_evento));
                }
                if (tabId === 'tab-boletos') loadMyTickets();
                if (tabId === 'tab-perfil') loadPrivateProfile();
            });
        });

        const seatEventSelector = document.getElementById('seatEventSelector');
        if (seatEventSelector) {
            seatEventSelector.addEventListener('change', (e) => {
                const id = Number(e.target.value);
                if (id) selectEvent(id);
            });
        }

        const btnStepQueue = document.getElementById('btnStepQueue');
        if (btnStepQueue) btnStepQueue.addEventListener('click', stepQueue);

        const btnRefreshEvents = document.getElementById('btnRefreshEvents');
        if (btnRefreshEvents) btnRefreshEvents.addEventListener('click', loadEvents);

        const btnRefreshTickets = document.getElementById('btnRefreshTickets');
        if (btnRefreshTickets) btnRefreshTickets.addEventListener('click', loadMyTickets);

        const btnPay = document.getElementById('btnPay');
        if (btnPay) btnPay.addEventListener('click', paySelectedSeats);

        const btnGoEvents = document.getElementById('btnGoEvents');
        if (btnGoEvents) {
            btnGoEvents.addEventListener('click', () => {
                const btn = document.querySelector('.tab-btn[data-tab="tab-eventos"]');
                switchTab('tab-eventos', btn);
            });
        }

        const btnBackToEvents = document.getElementById('btnBackToEvents');
        if (btnBackToEvents) {
            btnBackToEvents.addEventListener('click', () => {
                const btn = document.querySelector('.tab-btn[data-tab="tab-eventos"]');
                switchTab('tab-eventos', btn);
            });
        }

        document.querySelectorAll('#regionFilters .filter-pill').forEach((pill) => {
            pill.addEventListener('click', () => {
                document.querySelectorAll('#regionFilters .filter-pill').forEach(p => p.classList.remove('active'));
                pill.classList.add('active');
                activeRegionFilter = pill.dataset.region;
                renderEventsGrid();
            });
        });

        const searchInput = document.getElementById('eventSearchInput');
        if (searchInput) {
            searchInput.addEventListener('input', (e) => {
                searchQuery = e.target.value.trim().toLowerCase();
                renderEventsGrid();
            });
        }

        if (!queuePassedInit) {
            initQueue();
        } else {
            loadEvents();
        }
    });

    async function initQueue() {
        const res = await apiCall('join_queue');
        if (res.ok) {
            document.getElementById('queuePos').textContent = res.position;
            if (res.passed) enterShop();
        }
    }

    async function stepQueue() {
        const res = await apiCall('advance_queue');
        if (res.ok) {
            document.getElementById('queuePos').textContent = res.position;
            if (res.passed) enterShop();
        }
    }

    function enterShop() {
        document.getElementById('queueBox').classList.add('hidden');
        document.getElementById('shopContent').classList.remove('hidden');
        loadEvents();
    }

    function getEventTheme(ev) {
        const text = `${ev.nombre_evento} ${ev.artista}`.toLowerCase();
        if (text.includes('liga') || text.includes('clásico') || text.includes('copa') || text.includes('uefa')) {
            return { cls: 'cover-sports', cat: 'Deportes' };
        }
        if (text.includes('synth') || text.includes('electr') || text.includes('dj')) {
            return { cls: 'cover-synth', cat: 'Festival / DJ' };
        }
        if (ev.pais_sede === 'Europa') {
            return { cls: 'cover-euro', cat: 'Evento Estelar' };
        }
        return { cls: 'cover-concert', cat: 'Concierto' };
    }

    function formatShortDate(fechaStr) {
        if (!fechaStr) return '--';
        const d = new Date(fechaStr.replace(' ', 'T'));
        if (isNaN(d.getTime())) return fechaStr.slice(0, 10);
        const months = ['ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];
        return `${String(d.getDate()).padStart(2, '0')} ${months[d.getMonth()]}`;
    }

    async function loadEvents() {
        const res = await apiCall('get_public_events');
        if (!res.ok) return;
        allEvents = res.eventos || [];
        renderEventsGrid();
        renderSeatEventSelector();
    }

    function renderSeatEventSelector() {
        const sel = document.getElementById('seatEventSelector');
        if (!sel) return;
        sel.innerHTML = allEvents.map(ev =>
            `<option value="${ev.id_evento}" ${Number(ev.id_evento) === Number(currentEventId) ? 'selected' : ''}>${escapeHtml(ev.nombre_evento)} (${escapeHtml(ev.pais_sede)})</option>`
        ).join('');
    }

    function renderEventsGrid() {
        const grid = document.getElementById('eventsGrid');
        const filtered = allEvents.filter(ev => {
            const matchRegion = activeRegionFilter === 'all' || ev.pais_sede === activeRegionFilter;
            const hay = `${ev.nombre_evento} ${ev.artista} ${ev.ciudad} ${ev.pais_sede}`.toLowerCase();
            const matchSearch = !searchQuery || hay.includes(searchQuery);
            return matchRegion && matchSearch;
        });

        if (filtered.length === 0) {
            grid.innerHTML = '<div class="card"><p class="muted">No se encontraron eventos con ese filtro.</p></div>';
            return;
        }

        grid.innerHTML = filtered.map(ev => {
            const theme = getEventTheme(ev);
            const shortDate = formatShortDate(ev.fecha_evento);
            return `
                <article class="event-card ${currentEventId === ev.id_evento ? 'selected' : ''}">
                    <div class="event-cover ${theme.cls}">
                        <div class="event-cover-top">
                            <span class="event-cat-pill">${theme.cat} · ${escapeHtml(ev.pais_sede)}</span>
                            <span class="event-date-badge">${escapeHtml(shortDate)}</span>
                        </div>
                    </div>
                    <div class="event-body">
                        <h3>${escapeHtml(ev.nombre_evento)}</h3>
                        <p class="event-artist">${escapeHtml(ev.artista)}</p>
                        <p class="event-venue">${escapeHtml(ev.ciudad)}</p>
                        <div class="event-footer">
                            <div class="event-price-tag">
                                Boletos
                                <strong>Disponibles</strong>
                            </div>
                            <button class="btn btn-primary btn-sm" data-select-event="${ev.id_evento}">
                                Ver Boletos →
                            </button>
                        </div>
                    </div>
                </article>
            `;
        }).join('');

        grid.querySelectorAll('[data-select-event]').forEach((btn) => {
            btn.addEventListener('click', () => selectEvent(Number(btn.dataset.selectEvent)));
        });
    }

    async function selectEvent(idEvento) {
        currentEventId = idEvento;
        renderEventsGrid();
        renderSeatEventSelector();
        await refreshSeatMap();
        const emptyCard = document.getElementById('noEventSelectedCard');
        if (emptyCard) emptyCard.classList.add('hidden');
        document.getElementById('seatMapSection').classList.remove('hidden');
        const seatTabBtn = document.querySelector('.tab-btn[data-tab="tab-asientos"]');
        switchTab('tab-asientos', seatTabBtn);
        if (seatPollTimer) clearInterval(seatPollTimer);
        seatPollTimer = setInterval(refreshSeatMap, 5000);
    }

    async function refreshSeatMap() {
        if (!currentEventId) return;
        const res = await apiCall(`get_event_seats&id_evento=${currentEventId}`, null, 'GET');
        if (!res.ok) return;

        document.getElementById('selectedEventTitle').textContent = res.evento.nombre_evento;
        document.getElementById('selectedEventMeta').textContent = `${res.evento.artista} · ${res.evento.ciudad} · ${res.evento.fecha_evento}`;
        document.getElementById('txNodeBadge').textContent = res.evento.pais_sede;

        currentSeats = res.asientos;
        renderSeatMap(res.asientos);
        renderCart(res.asientos, res.server_time);
    }

    function renderSeatMap(seats) {
        const byZone = {};
        seats.forEach(s => {
            if (!byZone[s.zona]) byZone[s.zona] = [];
            byZone[s.zona].push(s);
        });

        const container = document.getElementById('seatMapContainer');
        container.innerHTML = Object.entries(byZone).map(([zona, list]) => `
            <div class="zone-block">
                <div class="zone-title">
                    <strong>Zona ${escapeHtml(zona)}</strong>
                    <span>$${Number(list[0].precio).toLocaleString('es-MX')}</span>
                </div>
                <div class="seats-row">
                    ${list.map(s => {
                        let cls = 'seat-free';
                        if (s.estado_bloqueo === 'Vendido') cls = 'seat-sold';
                        else if (s.estado_bloqueo === 'Congelado') {
                            cls = (Number(s.congelado_por) === currentUserId) ? 'seat-mine' : 'seat-frozen';
                        }
                        const label = s.seccion_fila.split(' - ')[1] || s.seccion_fila;
                        return `<button class="seat-btn ${cls}" data-seat-id="${s.id_asiento}" data-seat-state="${escapeHtml(s.estado_bloqueo)}" data-seat-owner="${s.congelado_por || 0}" title="${escapeHtml(s.seccion_fila)} ($${s.precio})">${escapeHtml(label)}</button>`;
                    }).join('')}
                </div>
            </div>
        `).join('');

        container.querySelectorAll('.seat-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                toggleSeat(
                    Number(btn.dataset.seatId),
                    btn.dataset.seatState,
                    Number(btn.dataset.seatOwner || 0)
                );
            });
        });
    }

    async function toggleSeat(idAsiento, estado, congeladoPor) {
        const fb = document.getElementById('payFeedback');
        fb.textContent = '';
        if (estado === 'Vendido') return;
        if (estado === 'Congelado' && Number(congeladoPor) !== currentUserId) {
            fb.className = 'feedback error';
            fb.textContent = 'Este asiento está congelado por otro comprador.';
            return;
        }
        const action = (estado === 'Congelado' && Number(congeladoPor) === currentUserId) ? 'unfreeze_seat' : 'freeze_seat';
        const res = await apiCall(action, { id_evento: currentEventId, id_asiento: idAsiento });
        if (!res.ok) {
            fb.className = 'feedback error';
            fb.textContent = res.error;
        }
        await refreshSeatMap();
    }

    function renderCart(seats, serverTime) {
        const mine = seats.filter(s => s.estado_bloqueo === 'Congelado' && Number(s.congelado_por) === currentUserId);
        const listEl = document.getElementById('cartList');
        const btnPay = document.getElementById('btnPay');
        const timerBox = document.getElementById('freezeTimerBox');

        if (mine.length === 0) {
            listEl.innerHTML = '<p class="muted">Haz clic en uno o más asientos disponibles para congelarlos por 5 minutos.</p>';
            document.getElementById('cartTotal').textContent = '$0.00';
            btnPay.disabled = true;
            timerBox.classList.add('hidden');
            if (countdownTimer) clearInterval(countdownTimer);
            return;
        }

        let total = 0;
        let minExpire = Infinity;
        listEl.innerHTML = mine.map(s => {
            total += Number(s.precio);
            if (s.congelado_hasta && s.congelado_hasta < minExpire) minExpire = s.congelado_hasta;
            return `
                <div class="cart-item">
                    <span>${escapeHtml(s.seccion_fila)}</span>
                    <strong>$${Number(s.precio).toLocaleString('es-MX')}</strong>
                </div>
            `;
        }).join('');

        document.getElementById('cartTotal').textContent = '$' + total.toLocaleString('es-MX', { minimumFractionDigits: 2 });
        btnPay.disabled = false;
        timerBox.classList.remove('hidden');

        let remaining = Math.max(0, minExpire - serverTime);
        updateCountdownText(remaining);
        if (countdownTimer) clearInterval(countdownTimer);
        countdownTimer = setInterval(() => {
            remaining--;
            if (remaining <= 0) {
                clearInterval(countdownTimer);
                refreshSeatMap();
            } else {
                updateCountdownText(remaining);
            }
        }, 1000);
    }

    function updateCountdownText(sec) {
        const m = String(Math.floor(sec / 60)).padStart(2, '0');
        const s = String(sec % 60).padStart(2, '0');
        document.getElementById('freezeCountdown').textContent = `${m}:${s}`;
    }

    async function paySelectedSeats() {
        const mine = currentSeats.filter(s => s.estado_bloqueo === 'Congelado' && Number(s.congelado_por) === currentUserId);
        const ids = mine.map(s => s.id_asiento);
        const simFail = document.getElementById('simFailPay').checked;
        const fb = document.getElementById('payFeedback');
        fb.className = 'feedback';
        fb.textContent = 'Procesando tu pago...';

        const res = await apiCall('process_payment', {
            id_evento: currentEventId,
            asientos: ids,
            simular_fallo: simFail
        });

        if (res.ok) {
            fb.className = 'feedback success';
            fb.innerHTML = `
                <div>¡Compra #${escapeHtml(res.id_compra)} confirmada! Tus boletos ya están listos.</div>
                <div class="post-pay-actions">
                    <button type="button" id="btnPostPayTickets" class="btn btn-primary btn-sm">Ver Mis Boletos (QR)</button>
                    <button type="button" id="btnPostPayContinue" class="btn btn-outline btn-sm">Seguir Comprando Boletos</button>
                </div>
            `;
            document.getElementById('btnPostPayTickets').addEventListener('click', () => {
                const btn = document.querySelector('.tab-btn[data-tab="tab-boletos"]');
                switchTab('tab-boletos', btn);
                loadMyTickets();
            });
            document.getElementById('btnPostPayContinue').addEventListener('click', () => {
                const btn = document.querySelector('.tab-btn[data-tab="tab-eventos"]');
                switchTab('tab-eventos', btn);
            });
            await refreshSeatMap();
        } else {
            fb.className = 'feedback error';
            fb.textContent = res.error;
            await refreshSeatMap();
        }
    }

    async function loadMyTickets() {
        const res = await apiCall('get_my_tickets', null, 'GET');
        if (!res.ok) return;
        const grid = document.getElementById('ticketsGrid');
        if (res.boletos.length === 0) {
            grid.innerHTML = '<p class="muted">Aún no tienes boletos comprados.</p>';
            return;
        }
        grid.innerHTML = res.boletos.map(b => `
            <div class="ticket-card">
                <div class="ticket-info">
                    <span class="region-pill">Entrada Oficial · #${b.id_compra}</span>
                    <h3>${escapeHtml(b.evento)}</h3>
                    <p class="event-artist">${escapeHtml(b.artista)}</p>
                    <p class="muted">${escapeHtml(b.ciudad)} · ${escapeHtml(b.fecha_evento)}</p>
                    <span class="ticket-seat-badge">${escapeHtml(b.seccion_fila)}</span>
                </div>
                <div class="ticket-qr">
                    ${renderVisualQr(b.qr_dinamico)}
                    <code class="qr-code-text">${escapeHtml(b.qr_dinamico)}</code>
                    <small>Actualiza en ${b.segundos_restantes_qr}s</small>
                </div>
            </div>
        `).join('');

        if (ticketRefreshTimer) clearInterval(ticketRefreshTimer);
        ticketRefreshTimer = setInterval(() => {
            if (document.getElementById('tab-boletos').classList.contains('active')) {
                loadMyTickets();
            }
        }, 10000);
    }

    async function loadPrivateProfile() {
        const res = await apiCall('get_my_private_data', null, 'GET');
        if (!res.ok) return;
        const box = document.getElementById('privateProfileBox');
        const priv = res.privado || {};
        box.innerHTML = `
            <div class="subcard">
                <h4>Datos Personales</h4>
                <p><strong>Nombre:</strong> ${escapeHtml(res.publico.nombre_completo)}</p>
                <p><strong>Correo:</strong> ${escapeHtml(res.publico.correo)}</p>
                <p><strong>País:</strong> ${escapeHtml(res.publico.pais_residencia)}</p>
            </div>
            <div class="subcard">
                <h4>Datos de Pago y Contacto</h4>
                <p><strong>Tarjeta:</strong> <code>${escapeHtml(priv.token_tarjeta || 'N/A')}</code></p>
                <p><strong>Dirección:</strong> ${escapeHtml(priv.direccion_facturacion || 'N/A')}</p>
                <p><strong>Teléfono:</strong> ${escapeHtml(priv.telefono || 'N/A')}</p>
            </div>
        `;
    }
})();
