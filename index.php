<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/storage.php';
require_once __DIR__ . '/includes/brand.php';

initDistributedSystem();
$user = getCurrentUser();
if ($user) {
    if ($user['rol'] === 'Comprador') {
        header('Location: comprador.php');
        exit;
    }
    if ($user['rol'] === 'Organizador_Evento') {
        header('Location: organizador.php');
        exit;
    }
    if ($user['rol'] === 'Equipo_Tecnico') {
        header('Location: dba.php');
        exit;
    }
}
$previewCache = getGlobalCache();
$previewEvents = $previewCache['eventos'] ?? [];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TicketGlobal — Venta de Boletos</title>
    <link rel="stylesheet" href="assets/css/styles.css">
</head>
<body class="bg-app">
    <header class="topbar">
        <div class="container topbar-inner">
            <a href="index.php" class="brand brand-link" title="Ir al inicio">
                <?= renderBrandBadge() ?>
                <div>
                    <h1>ticketglobal</h1>
                    <p>Boletos oficiales para conciertos, deportes y festivales</p>
                </div>
            </a>
            <div class="pill-info">
                <span class="dot-online"></span> En línea
            </div>
        </div>
    </header>

    <div class="container app-shell">
        <aside class="sidebar">
            <div class="menu-section">
                <div class="menu-section-title">Acceso a tu Cuenta</div>
                <button class="menu-item tab-btn active" data-tab="sec-perfiles">
                    Iniciar Sesión
                </button>
                <button class="menu-item tab-btn" data-tab="sec-registro">
                    Crear Cuenta Nueva
                </button>
            </div>

            <div class="menu-section">
                <div class="menu-section-title">Explorar</div>
                <button class="menu-item tab-btn" data-tab="sec-cartelera">
                    Cartelera de Eventos
                </button>
            </div>
        </aside>

        <main class="main-content">
            <div class="hero-banner">
                <span class="hero-pill">Venta Oficial · Conciertos y Deportes</span>
                <h2>Vive la emoción de tus eventos favoritos en vivo</h2>
                <p>Consigue entradas para los mejores estadios y arenas del mundo con mapa interactivo de asientos y boletos digitales seguros.</p>
                <div class="hero-tags">
                    <span class="hero-tag">Conciertos</span>
                    <span class="hero-tag">Deportes</span>
                    <span class="hero-tag">Festivales</span>
                    <span class="hero-tag">Boletos QR</span>
                </div>
            </div>

            <!-- SECCIÓN 1: INICIAR SESIÓN -->
            <section id="sec-perfiles" class="tab-panel active">
                <div class="card">
                    <div class="card-header">
                        <h2>Elige una cuenta para entrar</h2>
                        <p>Selecciona un perfil de prueba para explorar la plataforma.</p>
                    </div>
                    <div class="role-cards">
                        <button class="role-btn" data-demo-user="1">
                            <span class="role-tag tag-fan">Comprador</span>
                            <strong>Carlos Méndez · México</strong>
                            <small>Explorar eventos, apartar asientos y ver mis boletos.</small>
                        </button>
                        <button class="role-btn" data-demo-user="4">
                            <span class="role-tag tag-fan">Comprador</span>
                            <strong>Emily Carter · EE.UU.</strong>
                            <small>Comprar boletos desde Estados Unidos para cualquier evento.</small>
                        </button>
                        <button class="role-btn" data-demo-user="2">
                            <span class="role-tag tag-org">Organizador</span>
                            <strong>Laura Gómez · Organizadora</strong>
                            <small>Publicar nuevos eventos, definir precios y ver ventas.</small>
                        </button>
                        <button class="role-btn" data-demo-user="3">
                            <span class="role-tag tag-dba">Soporte Técnico</span>
                            <strong>Administrador del Sistema</strong>
                            <small>Monitorear servidores, base de datos y actividad del sistema.</small>
                        </button>
                    </div>
                </div>
            </section>

            <!-- SECCIÓN 2: CREAR CUENTA -->
            <section id="sec-registro" class="tab-panel">
                <div class="card">
                    <div class="card-header">
                        <h2>Crear Cuenta de Comprador</h2>
                        <p>Completa tus datos para buscar eventos y comprar tus boletos.</p>
                    </div>
                    <form id="registerForm" class="form-stack">
                        <div class="form-row">
                            <label>Nombre completo
                                <input type="text" name="nombre_completo" required placeholder="Ej. Sofía Ramírez">
                            </label>
                            <label>Correo electrónico
                                <input type="email" name="correo" required placeholder="sofia@correo.com">
                            </label>
                        </div>
                        <div class="form-row">
                            <label>País
                                <select name="pais_residencia" required>
                                    <option value="Mexico">México</option>
                                    <option value="EE.UU.">Estados Unidos</option>
                                    <option value="Europa">Europa</option>
                                </select>
                            </label>
                            <label>Teléfono
                                <input type="text" name="telefono" required placeholder="+52 33 1234 5678">
                            </label>
                        </div>
                        <div class="form-row">
                            <label>Número de tarjeta
                                <input type="text" name="token_tarjeta" required placeholder="4532 8812 9901 4421">
                            </label>
                            <label>Dirección de facturación
                                <input type="text" name="direccion_facturacion" required placeholder="Calle Hidalgo 45, Jala, Nayarit">
                            </label>
                        </div>
                        <button type="submit" class="btn btn-primary">Registrarme y Entrar</button>
                        <div id="registerFeedback" class="feedback"></div>
                    </form>
                </div>
            </section>

            <!-- SECCIÓN 3: CARTELERA PÚBLICA -->
            <section id="sec-cartelera" class="tab-panel">
                <div class="card">
                    <div class="card-header">
                        <h2>Cartelera de Próximos Eventos</h2>
                        <p>Inicia sesión en la sección "Iniciar Sesión" para seleccionar tus asientos y comprar.</p>
                    </div>
                    <div class="events-grid">
                        <?php foreach ($previewEvents as $ev): ?>
                        <?php
                            $txt = mb_strtolower($ev['nombre_evento'] . ' ' . $ev['artista']);
                            $isSport = str_contains($txt, 'liga') || str_contains($txt, 'clásico') || str_contains($txt, 'copa');
                            $isSynth = str_contains($txt, 'synth') || str_contains($txt, 'dj');
                            $coverCls = $isSport ? 'cover-sports' : ($isSynth ? 'cover-synth' : 'cover-concert');
                            $cat = $isSport ? 'Deportes' : ($isSynth ? 'Festival / DJ' : 'Concierto');
                        ?>
                        <article class="event-card">
                            <div class="event-cover <?= $coverCls ?>">
                                <div class="event-cover-top">
                                    <span class="event-cat-pill"><?= $cat ?> · <?= htmlspecialchars($ev['pais_sede']) ?></span>
                                    <span class="event-date-badge"><?= htmlspecialchars(substr($ev['fecha_evento'], 0, 10)) ?></span>
                                </div>
                            </div>
                            <div class="event-body">
                                <h3><?= htmlspecialchars($ev['nombre_evento']) ?></h3>
                                <p class="event-artist"><?= htmlspecialchars($ev['artista']) ?></p>
                                <p class="event-venue"><?= htmlspecialchars($ev['ciudad']) ?></p>
                            </div>
                        </article>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <script src="assets/js/app.js"></script>
    <script src="assets/js/login.js"></script>
    <script>
        document.querySelectorAll('.sidebar .tab-btn[data-tab]').forEach((btn) => {
            btn.addEventListener('click', () => switchTab(btn.dataset.tab, btn));
        });
    </script>
</body>
</html>
