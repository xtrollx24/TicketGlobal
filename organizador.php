<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/storage.php';
require_once __DIR__ . '/includes/brand.php';

$user = requireRole(['Organizador_Evento']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TicketGlobal — Organizador</title>
    <link rel="stylesheet" href="assets/css/styles.css">
</head>
<body class="bg-app">
    <header class="topbar">
        <div class="container topbar-inner">
            <a href="index.php" class="brand brand-link" title="Volver al inicio">
                <?= renderBrandBadge() ?>
                <div>
                    <h1>ticketglobal · Organizador</h1>
                    <p><?= htmlspecialchars($user['nombre_completo']) ?></p>
                </div>
            </a>
            <div class="topbar-actions">
                <span class="pill-info"><span class="dot-online"></span> Panel de Organizador</span>
            </div>
        </div>
    </header>

    <div class="container app-shell">
        <aside class="sidebar">
            <div class="menu-section">
                <div class="menu-section-title">Analítica</div>
                <button class="menu-item tab-btn active" data-tab="tab-resumen">
                    Resumen y Ventas
                </button>
            </div>

            <div class="menu-section">
                <div class="menu-section-title">Gestión de Eventos</div>
                <button class="menu-item tab-btn" data-tab="tab-crear">
                    Crear Evento
                </button>
                <button class="menu-item tab-btn" data-tab="tab-editar">
                    Actualizar Precios
                </button>
            </div>

            <div class="menu-section">
                <div class="menu-section-title">Acceso y Cuenta</div>
                <button class="menu-item tab-btn" data-tab="tab-validar">
                    Validar Boleto QR
                </button>
                <button id="btnLogout" class="menu-item danger">
                    Cerrar Sesión
                </button>
            </div>
        </aside>

        <main class="main-content">
            <!-- TAB 1: RESUMEN Y VENTAS -->
            <section id="tab-resumen" class="tab-panel active">
                <div class="info-banner">
                    <span><strong>Resumen de ventas en vivo</strong> (los datos bancarios de los compradores se mantienen privados).</span>
                    <button id="btnRefreshStats" class="btn btn-sm btn-outline">Actualizar</button>
                </div>

                <section class="kpi-grid" id="kpiGrid"></section>

                <section class="card">
                    <div class="card-header">
                        <h2>Ventas por Evento</h2>
                        <p>Ocupación e ingresos actuales de tus eventos.</p>
                    </div>
                    <div id="eventsChartContainer" class="chart-list"></div>
                </section>
            </section>

            <!-- TAB 2: CREAR EVENTO -->
            <section id="tab-crear" class="tab-panel">
                <section class="card">
                    <div class="card-header">
                        <h2>Publicar Nuevo Evento</h2>
                        <p>Ingresa los datos del evento y los precios por zona.</p>
                    </div>
                    <form id="createEventForm" class="form-stack">
                        <label>Nombre del Evento
                            <input type="text" name="nombre_evento" required placeholder="Ej. Festival Electrónico 2027">
                        </label>
                        <div class="form-row">
                            <label>Artista / Liga
                                <input type="text" name="artista" required placeholder="Ej. DJ Horizon">
                            </label>
                            <label>País Sede
                                <select name="pais_sede" required>
                                    <option value="Mexico">México</option>
                                    <option value="EE.UU.">Estados Unidos</option>
                                    <option value="Europa">Europa</option>
                                </select>
                            </label>
                        </div>
                        <div class="form-row">
                            <label>Estadio / Recinto y Ciudad
                                <input type="text" name="ciudad" required placeholder="Foro Sol, CDMX">
                            </label>
                            <label>Fecha y Hora
                                <input type="datetime-local" name="fecha_evento" required>
                            </label>
                        </div>
                        <div class="form-row-3">
                            <label>Precio VIP ($)
                                <input type="number" name="precio_vip" value="2800" min="100" required>
                            </label>
                            <label>Precio Platea ($)
                                <input type="number" name="precio_platea" value="1500" min="100" required>
                            </label>
                            <label>Precio General ($)
                                <input type="number" name="precio_general" value="800" min="100" required>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-primary">Publicar Evento</button>
                        <div id="createEventFb" class="feedback"></div>
                    </form>
                </section>
            </section>

            <!-- TAB 3: ACTUALIZAR PRECIOS (UPDATE) -->
            <section id="tab-editar" class="tab-panel">
                <section class="card">
                    <div class="card-header">
                        <h2>Actualizar Precios por Zona</h2>
                        <p>Modifica las tarifas de asientos disponibles en un evento existente.</p>
                    </div>
                    <form id="updatePricesForm" class="form-stack">
                        <label>Seleccionar Evento
                            <select name="id_evento" id="editEventSelect" required></select>
                        </label>
                        <div class="form-row-3">
                            <label>Nuevo Precio VIP ($)
                                <input type="number" name="precio_vip" value="2900" min="50" required>
                            </label>
                            <label>Nuevo Precio Platea ($)
                                <input type="number" name="precio_platea" value="1600" min="50" required>
                            </label>
                            <label>Nuevo Precio General ($)
                                <input type="number" name="precio_general" value="850" min="50" required>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-primary">Guardar Nuevos Precios</button>
                        <div id="updatePricesFb" class="feedback"></div>
                    </form>
                </section>
            </section>

            <!-- TAB 4: VALIDAR BOLETO QR -->
            <section id="tab-validar" class="tab-panel">
                <section class="card">
                    <div class="card-header">
                        <h2>Validación de Entrada (QR Dinámico)</h2>
                        <p>Verifica la autenticidad del código rotativo de 30 segundos en puerta.</p>
                    </div>
                    <form id="validateQrForm" class="form-stack">
                        <label>Código QR del Boleto
                            <input type="text" name="qr_dinamico" required placeholder="Ej. TGQR-5001-10101-A1B2C3D4E5F6">
                        </label>
                        <button type="submit" class="btn btn-primary">Validar Acceso</button>
                        <div id="validateQrFb" class="feedback"></div>
                    </form>
                </section>
            </section>
        </main>
    </div>

    <script src="assets/js/app.js"></script>
    <script src="assets/js/organizador.js"></script>
</body>
</html>
