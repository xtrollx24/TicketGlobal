<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/storage.php';
require_once __DIR__ . '/includes/brand.php';

$user = requireRole(['Comprador']);
$queuePassed = !empty($_SESSION['queue_passed']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TicketGlobal — Comprar Boletos</title>
    <link rel="stylesheet" href="assets/css/styles.css">
</head>
<body class="bg-app" data-user-id="<?= (int)$user['id_usuario'] ?>" data-queue-passed="<?= $queuePassed ? '1' : '0' ?>">
    <header class="topbar">
        <div class="container topbar-inner">
            <a href="index.php" class="brand brand-link" title="Volver al inicio">
                <?= renderBrandBadge() ?>
                <div>
                    <h1>ticketglobal</h1>
                    <p>Hola, <?= htmlspecialchars($user['nombre_completo']) ?> · <?= htmlspecialchars($user['pais_residencia']) ?></p>
                </div>
            </a>
            <div class="topbar-actions">
                <span class="pill-info"><span class="dot-online"></span> Cuenta activa</span>
            </div>
        </div>
    </header>

    <div class="container app-shell">
        <aside class="sidebar">
            <div class="menu-section">
                <div class="menu-section-title">Explorar y Comprar</div>
                <button class="menu-item tab-btn active" data-tab="tab-eventos">
                    Cartelera de Eventos
                </button>
                <button class="menu-item tab-btn" data-tab="tab-asientos">
                    Mapa de Asientos y Pago
                </button>
            </div>

            <div class="menu-section">
                <div class="menu-section-title">Tus Entradas</div>
                <button class="menu-item tab-btn" data-tab="tab-boletos">
                    Mis Boletos (QR)
                </button>
            </div>

            <div class="menu-section">
                <div class="menu-section-title">Mi Cuenta</div>
                <button class="menu-item tab-btn" data-tab="tab-perfil">
                    Datos Personales
                </button>
                <button id="btnLogout" class="menu-item danger">
                    Cerrar Sesión
                </button>
            </div>
        </aside>

        <main class="main-content">
            <!-- TAB 1: CARTELERA DE EVENTOS -->
            <section id="tab-eventos" class="tab-panel active">
                <div id="queueBox" class="card queue-box <?= $queuePassed ? 'hidden' : '' ?>">
                    <div class="queue-content">
                        <span class="badge-live">FILA VIRTUAL</span>
                        <h2>Sala de Espera</h2>
                        <p>Estás en turno para entrar a comprar tus boletos sin saturar la página.</p>
                        <div class="queue-meter">
                            <div class="queue-number" id="queuePos">--</div>
                            <div class="queue-label">personas delante de ti</div>
                        </div>
                        <div class="queue-actions">
                            <button id="btnStepQueue" class="btn btn-primary">Avanzar en la Fila</button>
                        </div>
                    </div>
                </div>

                <div id="shopContent" class="<?= $queuePassed ? '' : 'hidden' ?>">
                    <div class="hero-banner">
                        <span class="hero-pill">En Vivo · Venta Oficial</span>
                        <h2>Conciertos, Deportes y Festivales</h2>
                        <p>Elige tu evento, selecciona tus lugares en el mapa interactivo y recibe tu boleto digital al instante.</p>
                    </div>

                    <div class="filter-bar">
                        <div class="filter-pills" id="regionFilters">
                            <button class="filter-pill active" data-region="all">Todos</button>
                            <button class="filter-pill" data-region="Mexico">México</button>
                            <button class="filter-pill" data-region="EE.UU.">EE.UU.</button>
                            <button class="filter-pill" data-region="Europa">Europa</button>
                        </div>
                        <div class="search-box">
                            <input type="text" id="eventSearchInput" class="search-input" placeholder="Buscar artista, evento o ciudad...">
                            <button id="btnRefreshEvents" class="btn btn-sm btn-outline">Actualizar</button>
                        </div>
                    </div>

                    <div id="eventsGrid" class="events-grid"></div>
                </div>
            </section>

            <!-- TAB 2: MAPA DE ASIENTOS Y PAGO -->
            <section id="tab-asientos" class="tab-panel">
                <div id="noEventSelectedCard" class="card">
                    <div class="card-header">
                        <h2>Selecciona un Evento Primero</h2>
                        <p>Ve a la sección <strong>Cartelera de Eventos</strong> y haz clic en "Ver Boletos" en el evento de tu preferencia.</p>
                    </div>
                    <button id="btnGoEvents" class="btn btn-primary btn-sm">Ir a Cartelera de Eventos</button>
                </div>

                <div id="seatMapSection" class="seat-workspace hidden">
                    <div class="card">
                        <div class="card-header row-between">
                            <div>
                                <h2 id="selectedEventTitle">Mapa de Asientos</h2>
                                <p id="selectedEventMeta"></p>
                            </div>
                            <div class="btn-group">
                                <select id="seatEventSelector" class="input" style="max-width:240px; padding:6px 10px; font-size:0.85rem;"></select>
                                <span id="txNodeBadge" class="pill-node"></span>
                                <button id="btnBackToEvents" class="btn btn-sm btn-outline">Volver a Eventos</button>
                            </div>
                        </div>

                        <div class="legend">
                            <span><i class="swatch sw-free"></i> Disponible</span>
                            <span><i class="swatch sw-mine"></i> Tu selección (5 min)</span>
                            <span><i class="swatch sw-frozen"></i> Ocupado</span>
                            <span><i class="swatch sw-sold"></i> Vendido</span>
                        </div>

                        <div class="stage-bar">ESCENARIO / CANCHA</div>
                        <div id="seatMapContainer" class="seat-zones"></div>
                    </div>

                    <aside class="card checkout-card">
                        <h3>Resumen de Compra</h3>
                        <div id="freezeTimerBox" class="timer-box hidden">
                            Tiempo para pagar: <strong id="freezeCountdown">05:00</strong>
                        </div>
                        <div id="cartList" class="cart-list">
                            <p class="muted">Haz clic en uno o más asientos disponibles para apartarlos por 5 minutos.</p>
                        </div>
                        <div class="cart-total">
                            <span>Total a pagar:</span>
                            <strong id="cartTotal">$0.00</strong>
                        </div>
                        <label class="checkbox-row">
                            <input type="checkbox" id="simFailPay">
                            <span>Simular pago rechazado</span>
                        </label>
                        <button id="btnPay" class="btn btn-primary btn-block" disabled>
                            Pagar y Obtener Boletos
                        </button>
                        <div id="payFeedback" class="feedback"></div>
                    </aside>
                </div>
            </section>

            <!-- TAB 3: MIS BOLETOS -->
            <section id="tab-boletos" class="tab-panel">
                <div class="card">
                    <div class="card-header row-between">
                        <div>
                            <h2>Mis Boletos</h2>
                            <p>Tu código QR se actualiza cada 30 segundos por seguridad.</p>
                        </div>
                        <button id="btnRefreshTickets" class="btn btn-sm btn-outline">Actualizar</button>
                    </div>
                    <div id="ticketsGrid" class="tickets-grid"></div>
                </div>
            </section>

            <!-- TAB 4: PERFIL -->
            <section id="tab-perfil" class="tab-panel">
                <div class="card">
                    <div class="card-header">
                        <h2>Mi Perfil</h2>
                        <p>Información personal y método de pago guardado.</p>
                    </div>
                    <div id="privateProfileBox" class="profile-grid"></div>
                </div>
            </section>
        </main>
    </div>

    <script src="assets/js/app.js"></script>
    <script src="assets/js/comprador.js"></script>
</body>
</html>
