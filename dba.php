<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/storage.php';
require_once __DIR__ . '/includes/brand.php';

$user = requireRole(['Equipo_Tecnico']);
$perms = getRolePermissions($user['rol']);
$clusterInfo = getCassandraClusterInfo();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TicketGlobal — Monitor DBA Mesh</title>
    <link rel="stylesheet" href="assets/css/styles.css">
</head>
<body class="bg-app">
    <header class="topbar">
        <div class="container topbar-inner">
            <a href="index.php" class="brand brand-link" title="Volver al inicio">
                <?= renderBrandBadge() ?>
                <div>
                    <h1>ticketglobal · Equipo Técnico (DBA)</h1>
                    <p><?= htmlspecialchars($user['nombre_completo']) ?> · Perfil: <code>Equipo_Tecnico</code></p>
                </div>
            </a>
            <div class="topbar-actions">
                <span class="pill-info" title="<?= htmlspecialchars($perms['descripcion']) ?>">
                    Permisos: <?= htmlspecialchars($perms['sql']) ?>
                </span>
            </div>
        </div>
    </header>

    <div class="container app-shell">
        <aside class="sidebar">
            <div class="menu-section">
                <div class="menu-section-title">Red Mesh</div>
                <button class="menu-item tab-btn active" data-tab="tab-mesh">
                    Topología de Malla
                </button>
                <button class="menu-item tab-btn" data-tab="tab-nodos">
                    Control y Failover
                </button>
            </div>

            <div class="menu-section">
                <div class="menu-section-title">Base de Datos (A9)</div>
                <button class="menu-item tab-btn" data-tab="tab-catalogo">
                    Catálogo Global
                </button>
                <button class="menu-item tab-btn" data-tab="tab-cassandra">
                    Cassandra node1eqa
                </button>
                <button class="menu-item tab-btn" data-tab="tab-inspector">
                    Inspector y DELETE
                </button>
            </div>

            <div class="menu-section">
                <div class="menu-section-title">Auditoría y Sesión</div>
                <button class="menu-item tab-btn" data-tab="tab-auditoria">
                    Bitácora Mesh
                </button>
                <button id="btnLogout" class="menu-item danger">
                    Cerrar Sesión
                </button>
            </div>

            <div class="sidebar-db-badge">
                <strong><span class="dot-online"></span> Cassandra <?= htmlspecialchars($clusterInfo['container']) ?></strong>
                <span>Host: <code><?= htmlspecialchars($clusterInfo['host']) ?></code></span>
                <span>Keyspace: <code><?= htmlspecialchars($clusterInfo['keyspace']) ?></code></span>
                <span>Tablas activas: <?= (int)$clusterInfo['tables_count'] ?></span>
            </div>
        </aside>

        <main class="main-content">
            <div class="info-banner">
                <span>Monitor global de la <strong>Topología Mesh</strong>, replicación síncrona regional, Caché Global y Cassandra (<code>node1eqa</code>).</span>
                <div class="btn-group">
                    <button id="btnForceSync" class="btn btn-sm btn-primary">Sincronizar Réplicas</button>
                    <button id="btnResetDemo" class="btn btn-sm btn-outline">Reiniciar Demo</button>
                </div>
            </div>

            <!-- TAB 1: TOPOLOGÍA MESH -->
            <section id="tab-mesh" class="tab-panel active">
                <section class="card">
                    <div class="card-header">
                        <h2>Topología de Malla (Mesh Topology)</h2>
                        <p>Canales privados encriptados entre nodos regionales, respaldos síncronos y caché perimetral.</p>
                    </div>
                    <div class="mesh-wrapper">
                        <svg viewBox="0 0 520 300" class="mesh-svg" id="meshSvg">
                            <line x1="110" y1="75" x2="410" y2="75" class="mesh-link"/>
                            <line x1="110" y1="75" x2="260" y2="225" class="mesh-link"/>
                            <line x1="410" y1="75" x2="260" y2="225" class="mesh-link"/>
                            <line x1="110" y1="75" x2="260" y2="135" class="mesh-link-dashed"/>
                            <line x1="410" y1="75" x2="260" y2="135" class="mesh-link-dashed"/>
                            <line x1="260" y1="225" x2="260" y2="135" class="mesh-link-dashed"/>
                            <line x1="260" y1="135" x2="445" y2="225" class="mesh-link-dashed"/>

                            <g id="svg-node-mx" class="svg-node">
                                <rect x="35" y="40" width="150" height="60" rx="10"></rect>
                                <text x="110" y="65" text-anchor="middle" class="svg-title">Nodo México</text>
                                <text x="110" y="85" text-anchor="middle" class="svg-sub" id="svg-sub-mx">online</text>
                            </g>
                            <g id="svg-node-us" class="svg-node">
                                <rect x="335" y="40" width="150" height="60" rx="10"></rect>
                                <text x="410" y="65" text-anchor="middle" class="svg-title">Nodo EE.UU.</text>
                                <text x="410" y="85" text-anchor="middle" class="svg-sub" id="svg-sub-us">online</text>
                            </g>
                            <g id="svg-node-eu" class="svg-node">
                                <rect x="185" y="205" width="150" height="60" rx="10"></rect>
                                <text x="260" y="230" text-anchor="middle" class="svg-title">Nodo Europa</text>
                                <text x="260" y="250" text-anchor="middle" class="svg-sub" id="svg-sub-eu">online</text>
                            </g>
                            <g id="svg-node-cache_global" class="svg-node">
                                <rect x="195" y="110" width="130" height="48" rx="8"></rect>
                                <text x="260" y="132" text-anchor="middle" class="svg-title">Caché Global</text>
                                <text x="260" y="148" text-anchor="middle" class="svg-sub" id="svg-sub-cache_global">solo lectura</text>
                            </g>
                            <g id="svg-node-cdn" class="svg-node">
                                <rect x="385" y="200" width="115" height="48" rx="8"></rect>
                                <text x="442" y="222" text-anchor="middle" class="svg-title">CDN Estático</text>
                                <text x="442" y="238" text-anchor="middle" class="svg-sub">multimedia</text>
                            </g>
                        </svg>
                    </div>
                </section>
            </section>

            <!-- TAB 2: CONTROL Y FAILOVER -->
            <section id="tab-nodos" class="tab-panel">
                <section class="card">
                    <div class="card-header">
                        <h2>Control de Disponibilidad y Failover</h2>
                        <p>Simula la caída de un servidor primario: el respaldo síncrono regional toma el control sin perder datos.</p>
                    </div>
                    <div id="nodesControlList" class="nodes-list"></div>
                </section>
            </section>

            <!-- TAB 2: CATÁLOGO GLOBAL -->
            <section id="tab-catalogo" class="tab-panel">
                <section class="card">
                    <div class="card-header">
                        <h2>Catálogo Global y Conteo de Fragmentos (A9)</h2>
                        <p>Diccionario distribuido almacenado en <code>catalogo_global_fragmentos</code> dentro de Cassandra.</p>
                    </div>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Tabla Original</th>
                                    <th>Fragmentación</th>
                                    <th>Nombre de Fragmentos</th>
                                    <th>Ubicación en Nodos</th>
                                    <th>Estrategia de Replicación</th>
                                </tr>
                            </thead>
                            <tbody id="catalogTableBody"></tbody>
                        </table>
                    </div>
                    <div id="fragmentCountsGrid" class="counts-grid"></div>
                </section>
            </section>

            <!-- TAB 4: CASSANDRA EN VIVO -->
            <section id="tab-cassandra" class="tab-panel">
                <section class="card">
                    <div class="card-header">
                        <h2>Estado de Apache Cassandra en Docker (<code>node1eqa</code>)</h2>
                        <p>Conexión directa por protocolo CQL binario v4 a <code><?= htmlspecialchars($clusterInfo['host']) ?></code> · Cluster: <strong><?= htmlspecialchars($clusterInfo['cluster']) ?></strong> (v<?= htmlspecialchars($clusterInfo['version']) ?>).</p>
                    </div>
                    <div class="table-pill-grid">
                        <?php foreach ($clusterInfo['tables'] as $tbl): ?>
                            <span class="table-pill"><?= htmlspecialchars($tbl) ?></span>
                        <?php endforeach; ?>
                    </div>
                </section>
            </section>

            <!-- TAB 5: INSPECTOR Y DELETE -->
            <section id="tab-inspector" class="tab-panel">
                <section class="card">
                    <div class="card-header">
                        <h2>Inspector de Fragmentos (SELECT) y Eliminación (DELETE)</h2>
                        <p>Consulta en vivo los registros almacenados en cada fragmento de <code>ticketglobal</code> o elimina un evento de prueba.</p>
                    </div>
                    <div class="form-row">
                        <label>Fragmento a consultar
                            <select id="inspectFragmentSelect">
                                <option value="usuario_publico">usuario_publico</option>
                                <option value="usuario_privado_mx">usuario_privado_mx</option>
                                <option value="usuario_privado_us">usuario_privado_us</option>
                                <option value="usuario_privado_eu">usuario_privado_eu</option>
                                <option value="evento_mx">evento_mx</option>
                                <option value="evento_us">evento_us</option>
                                <option value="evento_eu">evento_eu</option>
                                <option value="asiento_mx">asiento_mx</option>
                                <option value="compra_mx">compra_mx</option>
                                <option value="detalle_boleto_mx">detalle_boleto_mx</option>
                                <option value="cache_global_eventos">cache_global_eventos</option>
                            </select>
                        </label>
                        <div style="display:flex;align-items:flex-end;gap:8px;">
                            <button id="btnInspectFragment" class="btn btn-primary btn-sm">Consultar Fragmento</button>
                        </div>
                    </div>
                    <div id="fragmentInspectResult" class="table-wrap" style="margin-top:14px;"></div>

                    <hr style="border:none;border-top:1px solid var(--border);margin:18px 0;">

                    <div class="form-row">
                        <label>Eliminar Evento por ID (Privilegio DELETE DBA)
                            <input type="number" id="deleteEventIdInput" placeholder="Ej. 450">
                        </label>
                        <div style="display:flex;align-items:flex-end;gap:8px;">
                            <button id="btnDeleteEventDba" class="btn btn-danger btn-sm">Eliminar Evento</button>
                        </div>
                    </div>
                    <div id="dbaDeleteFb" class="feedback"></div>
                </section>
            </section>

            <!-- TAB 4: BITÁCORA DE AUDITORÍA -->
            <section id="tab-auditoria" class="tab-panel">
                <section class="card">
                    <div class="card-header row-between">
                        <div>
                            <h2>Bitácora de Transacciones y Auditoría Mesh</h2>
                            <p>Registro en tiempo real de bloqueos, compras, altas verticales y cambios de topología en <code>audit_log</code>.</p>
                        </div>
                        <button id="btnRefreshAudit" class="btn btn-sm btn-outline">Refrescar</button>
                    </div>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Hora</th>
                                    <th>Nodo</th>
                                    <th>Operación</th>
                                    <th>Detalle</th>
                                </tr>
                            </thead>
                            <tbody id="auditTableBody"></tbody>
                        </table>
                    </div>
                </section>
            </section>
        </main>
    </div>

    <script src="assets/js/app.js"></script>
    <script src="assets/js/dba.js"></script>
</body>
</html>
