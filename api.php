<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/storage.php';

initDistributedSystem();

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$input = json_decode(file_get_contents('php://input') ?: '[]', true);
if (!is_array($input)) {
    $input = [];
}
$data = array_merge($_POST, $input);

function jsonOut(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

switch ($action) {
    case 'login_demo': {
        $idUsuario = (int)($data['id_usuario'] ?? 0);
        $usuarios = getUsuariosPublicos();
        foreach ($usuarios as $u) {
            if ((int)$u['id_usuario'] === $idUsuario) {
                $_SESSION['user'] = $u;
                $_SESSION['queue_passed'] = ($u['rol'] !== 'Comprador');
                appendAuditLog(countryToRegion($u['pais_residencia']), 'LOGIN', "Inicio de sesión: {$u['nombre_completo']} ({$u['rol']}).");
                jsonOut(['ok' => true, 'user' => $u]);
            }
        }
        jsonOut(['ok' => false, 'error' => 'Usuario de demostración no encontrado.'], 404);
    }

    case 'register_buyer': {
        $nombre = trim($data['nombre_completo'] ?? '');
        $correo = trim($data['correo'] ?? '');
        $pais = trim($data['pais_residencia'] ?? 'Mexico');
        $tarjeta = trim($data['token_tarjeta'] ?? '');
        $direccion = trim($data['direccion_facturacion'] ?? '');
        $telefono = trim($data['telefono'] ?? '');

        if ($nombre === '' || $correo === '' || $tarjeta === '' || $direccion === '' || $telefono === '') {
            jsonOut(['ok' => false, 'error' => 'Todos los campos públicos y privados son obligatorios.'], 400);
        }

        $usuarios = getUsuariosPublicos();
        $maxId = 0;
        foreach ($usuarios as $u) {
            if ((int)$u['id_usuario'] > $maxId) {
                $maxId = (int)$u['id_usuario'];
            }
        }
        $newId = $maxId + 1;
        $nuevoPublico = [
            'id_usuario' => $newId,
            'nombre_completo' => $nombre,
            'correo' => $correo,
            'pais_residencia' => $pais,
            'rol' => 'Comprador'
        ];

        // Transacción Ligera (LWT): Inserción condicional IF NOT EXISTS evaluando [applied]
        $lwt = registerUsuarioUnicoLWT($nuevoPublico);
        $region = countryToRegion($pais);
        if (!$lwt['applied']) {
            appendAuditLog($region, 'LWT_USER_DUPLICATE', "LWT [applied]=false al registrar correo '{$correo}'. Registro duplicado bloqueado.");
            jsonOut([
                'ok' => false,
                'applied' => false,
                'error' => "Registro rechazado por Cassandra LWT ([applied]=false): El correo '{$correo}' ya se encuentra registrado."
            ], 409);
        }

        // Fragmentación vertical + horizontal: usuario_privado va SOLO al nodo local del país
        $privKey = "usuario_privado_{$region}";
        insertUsuarioPrivado($region, [
            'id_usuario' => $newId,
            'token_tarjeta' => 'tok_' . substr(hash('sha256', $tarjeta), 0, 10) . '_' . substr($tarjeta, -4),
            'direccion_facturacion' => $direccion,
            'telefono' => $telefono
        ]);
        appendAuditLog($region, 'INSERT_VERTICAL_USER', "Usuario #{$newId} creado en Cassandra: público en usuario_publico, privado aislado en {$privKey}.");

        $_SESSION['user'] = $nuevoPublico;
        $_SESSION['queue_passed'] = false;
        jsonOut(['ok' => true, 'user' => $nuevoPublico, 'nodo_privado' => $privKey]);
    }

    case 'logout': {
        session_destroy();
        jsonOut(['ok' => true]);
    }

    case 'join_queue': {
        requireRole(['Comprador'], true);
        if (!isset($_SESSION['queue_position'])) {
            $_SESSION['queue_position'] = random_int(12, 35);
            $_SESSION['queue_passed'] = false;
        }
        jsonOut([
            'ok' => true,
            'position' => $_SESSION['queue_position'],
            'passed' => $_SESSION['queue_passed'] ?? false
        ]);
    }

    case 'advance_queue': {
        requireRole(['Comprador'], true);
        $pos = (int)($_SESSION['queue_position'] ?? 0);
        $pos = max(0, $pos - random_int(8, 15));
        $_SESSION['queue_position'] = $pos;
        if ($pos === 0) {
            $_SESSION['queue_passed'] = true;
        }
        jsonOut([
            'ok' => true,
            'position' => $pos,
            'passed' => $_SESSION['queue_passed'] ?? false
        ]);
    }

    case 'get_public_events': {
        $cache = syncGlobalCache();
        $user = getCurrentUser();
        $userRegion = $user ? countryToRegion($user['pais_residencia']) : 'mx';
        jsonOut([
            'ok' => true,
            'fuente' => 'Caché Global (Cassandra node1eqa)',
            'actualizado_en' => $cache['actualizado_en'],
            'user_region' => $userRegion,
            'eventos' => $cache['eventos']
        ]);
    }

    case 'get_event_seats': {
        $idEvento = (int)($_GET['id_evento'] ?? $data['id_evento'] ?? 0);
        $cache = syncGlobalCache();
        $evento = null;
        foreach ($cache['eventos'] as $ev) {
            if ((int)$ev['id_evento'] === $idEvento) {
                $evento = $ev;
                break;
            }
        }
        if (!$evento) {
            jsonOut(['ok' => false, 'error' => 'Evento no encontrado.'], 404);
        }
        $seats = array_values(array_filter($cache['asientos'], fn($a) => (int)$a['id_evento'] === $idEvento));
        usort($seats, fn($a, $b) => $a['id_asiento'] <=> $b['id_asiento']);
        $region = countryToRegion($evento['pais_sede']);
        jsonOut([
            'ok' => true,
            'evento' => $evento,
            'nodo_transaccional' => regionLabel($region),
            'fragmento' => "asiento_{$region}",
            'asientos' => $seats,
            'server_time' => time()
        ]);
    }

    case 'freeze_seat': {
        $user = requireRole(['Comprador'], true);
        $idEvento = (int)($data['id_evento'] ?? 0);
        $idAsiento = (int)($data['id_asiento'] ?? 0);

        $cache = getGlobalCache();
        $evento = null;
        foreach ($cache['eventos'] as $ev) {
            if ((int)$ev['id_evento'] === $idEvento) {
                $evento = $ev;
                break;
            }
        }
        if (!$evento) {
            jsonOut(['ok' => false, 'error' => 'Evento no encontrado.'], 404);
        }

        $region = countryToRegion($evento['pais_sede']);
        $nodeCheck = checkNodeWritable($region);
        if (!$nodeCheck['ok']) {
            jsonOut(['ok' => false, 'error' => $nodeCheck['error']], 503);
        }

        releaseExpiredFreezes($region);
        $seats = getRegionSeats($region, $idEvento);
        $target = null;
        foreach ($seats as $asiento) {
            if ((int)$asiento['id_asiento'] === $idAsiento) {
                $target = $asiento;
                break;
            }
        }

        if (!$target) {
            jsonOut(['ok' => false, 'error' => 'Asiento no encontrado en el fragmento regional.'], 404);
        }
        if ($target['estado_bloqueo'] === 'Vendido') {
            jsonOut(['ok' => false, 'error' => 'Este asiento ya fue vendido.'], 409);
        }
        if ($target['estado_bloqueo'] === 'Congelado' && (int)$target['congelado_por'] !== (int)$user['id_usuario']) {
            jsonOut(['ok' => false, 'error' => 'Asiento congelado temporalmente por otro comprador.'], 409);
        }

        $congeladoHasta = time() + FREEZE_SECONDS;
        // Transacción Ligera (LWT): UPDATE ... IF estado_bloqueo = 'Disponible'
        $lwt = freezeSeatLWT($region, $idAsiento, (int)$user['id_usuario'], $congeladoHasta);
        if (!$lwt['applied']) {
            $estadoActual = $lwt['estado_actual'] ?? 'No disponible';
            appendAuditLog($region, 'LWT_SEAT_CONFLICT', "LWT [applied]=false al congelar asiento #{$idAsiento} para usuario #{$user['id_usuario']} (estado actual: {$estadoActual}).");
            jsonOut([
                'ok' => false,
                'applied' => false,
                'error' => "Bloqueo LWT rechazado ([applied]=false): El asiento #{$idAsiento} ya no está Disponible (estado actual: {$estadoActual})."
            ], 409);
        }

        syncGlobalCache();
        appendAuditLog($region, 'FREEZE_SEAT_LWT', "LWT [applied]=true: Asiento #{$idAsiento} congelado 5 min por usuario #{$user['id_usuario']} en asiento_{$region} vía {$nodeCheck['via']}.");

        jsonOut([
            'ok' => true,
            'applied' => true,
            'via' => $nodeCheck['via'],
            'fragmento' => "asiento_{$region}",
            'congelado_hasta' => $congeladoHasta
        ]);
    }

    case 'unfreeze_seat': {
        $user = requireRole(['Comprador'], true);
        $idEvento = (int)($data['id_evento'] ?? 0);
        $idAsiento = (int)($data['id_asiento'] ?? 0);

        $cache = getGlobalCache();
        $evento = null;
        foreach ($cache['eventos'] as $ev) {
            if ((int)$ev['id_evento'] === $idEvento) {
                $evento = $ev;
                break;
            }
        }
        if (!$evento) {
            jsonOut(['ok' => false, 'error' => 'Evento no encontrado.'], 404);
        }

        $region = countryToRegion($evento['pais_sede']);
        $seats = getRegionSeats($region, $idEvento);
        foreach ($seats as $asiento) {
            if ((int)$asiento['id_asiento'] === $idAsiento && (int)$asiento['congelado_por'] === (int)$user['id_usuario'] && $asiento['estado_bloqueo'] === 'Congelado') {
                $asiento['estado_bloqueo'] = 'Disponible';
                $asiento['congelado_por'] = null;
                $asiento['congelado_hasta'] = null;
                saveSeat($region, $asiento);
                break;
            }
        }

        syncGlobalCache();
        appendAuditLog($region, 'UNFREEZE_SEAT', "Asiento #{$idAsiento} liberado por usuario #{$user['id_usuario']} en asiento_{$region}.");
        jsonOut(['ok' => true]);
    }

    case 'process_payment': {
        $user = requireRole(['Comprador'], true);
        $idEvento = (int)($data['id_evento'] ?? 0);
        $seatIds = array_map('intval', $data['asientos'] ?? []);
        $simulateFail = !empty($data['simular_fallo']);

        if (empty($seatIds)) {
            jsonOut(['ok' => false, 'error' => 'No hay asientos seleccionados para pagar.'], 400);
        }

        $cache = getGlobalCache();
        $evento = null;
        foreach ($cache['eventos'] as $ev) {
            if ((int)$ev['id_evento'] === $idEvento) {
                $evento = $ev;
                break;
            }
        }
        if (!$evento) {
            jsonOut(['ok' => false, 'error' => 'Evento no encontrado.'], 404);
        }

        $region = countryToRegion($evento['pais_sede']);
        $nodeCheck = checkNodeWritable($region);
        if (!$nodeCheck['ok']) {
            jsonOut(['ok' => false, 'error' => $nodeCheck['error']], 503);
        }

        releaseExpiredFreezes($region);
        $seats = getRegionSeats($region, $idEvento);

        // Si el pago falla, descongelamos los asientos como indica A5
        if ($simulateFail) {
            foreach ($seats as $asiento) {
                if (in_array((int)$asiento['id_asiento'], $seatIds, true) && (int)$asiento['congelado_por'] === (int)$user['id_usuario']) {
                    $asiento['estado_bloqueo'] = 'Disponible';
                    $asiento['congelado_por'] = null;
                    $asiento['congelado_hasta'] = null;
                    saveSeat($region, $asiento);
                }
            }
            syncGlobalCache();
            appendAuditLog($region, 'PAYMENT_FAILED', "Pago rechazado para usuario #{$user['id_usuario']}. Asientos descongelados en asiento_{$region}.");
            jsonOut(['ok' => false, 'error' => 'Pago rechazado por el banco emisor. Tus asientos fueron descongelados y liberados.'], 402);
        }

        $total = 0.0;
        $now = time();
        $toSell = [];
        foreach ($seats as $asiento) {
            if (in_array((int)$asiento['id_asiento'], $seatIds, true)) {
                if ($asiento['estado_bloqueo'] !== 'Congelado' || (int)$asiento['congelado_por'] !== (int)$user['id_usuario'] || ($asiento['congelado_hasta'] ?? 0) < $now) {
                    jsonOut(['ok' => false, 'error' => "El asiento {$asiento['seccion_fila']} ya no está reservado a tu nombre o expiró."], 409);
                }
                $total += (float)$asiento['precio'];
                $toSell[] = $asiento;
            }
        }

        if (count($toSell) !== count($seatIds)) {
            jsonOut(['ok' => false, 'error' => 'Uno o más asientos no pertenecen a este evento/nodo.'], 400);
        }

        // Marcar asientos como Vendido mediante LWT (UPDATE ... IF estado_bloqueo = 'Congelado' AND congelado_por = ?)
        foreach ($toSell as $asiento) {
            $lwtPay = confirmSeatSoldLWT($region, (int)$asiento['id_asiento'], (int)$user['id_usuario']);
            if (!$lwtPay['applied']) {
                $estadoActual = $lwtPay['estado_actual'] ?? 'Desconocido';
                appendAuditLog($region, 'LWT_PAYMENT_CONFLICT', "LWT [applied]=false al vender asiento #{$asiento['id_asiento']} para usuario #{$user['id_usuario']} (estado actual: {$estadoActual}).");
                jsonOut([
                    'ok' => false,
                    'applied' => false,
                    'error' => "Conflicto LWT ([applied]=false): El asiento {$asiento['seccion_fila']} cambió de estado ({$estadoActual}) antes de confirmar la compra."
                ], 409);
            }
        }

        $compraKey = "compra_{$region}";
        $newCompraId = random_int(6000, 99999);

        insertCompra($region, [
            'id_compra' => $newCompraId,
            'id_usuario' => (int)$user['id_usuario'],
            'id_evento' => $idEvento,
            'pais_sede' => $evento['pais_sede'],
            'fecha_compra' => date('Y-m-d H:i:s'),
            'monto_total' => $total,
            'estado_pago' => 'Pagado'
        ]);

        $generatedTickets = [];
        foreach ($seatIds as $idx => $sid) {
            $det = [
                'id_detalle' => ($newCompraId * 10) + $idx + 1,
                'id_compra' => $newCompraId,
                'id_asiento' => $sid,
                'qr_dinamico' => generateDynamicQr($newCompraId, $sid),
                'qr_expira' => time() + 30
            ];
            insertDetalleBoleto($region, $det);
            $generatedTickets[] = $det;
        }

        syncGlobalCache();
        appendAuditLog($region, 'PURCHASE_COMMITTED', "Compra #{$newCompraId} confirmada (\${$total}) en {$compraKey} vía {$nodeCheck['via']}.");

        jsonOut([
            'ok' => true,
            'id_compra' => $newCompraId,
            'monto_total' => $total,
            'fragmento_compra' => $compraKey,
            'boletos' => $generatedTickets
        ]);
    }

    case 'get_my_tickets': {
        $user = requireRole(['Comprador'], true);
        $tickets = [];
        foreach (['mx', 'us', 'eu'] as $r) {
            $compras = getRegionCompras($r);
            $detalles = getRegionDetalles($r);
            $eventos = getRegionEvents($r);
            $asientos = getRegionSeats($r);

            $evMap = [];
            foreach ($eventos as $ev) {
                $evMap[$ev['id_evento']] = $ev;
            }
            $seatMap = [];
            foreach ($asientos as $s) {
                $seatMap[$s['id_asiento']] = $s;
            }

            foreach ($compras as $c) {
                if ((int)$c['id_usuario'] !== (int)$user['id_usuario']) {
                    continue;
                }
                foreach ($detalles as $d) {
                    if ((int)$d['id_compra'] === (int)$c['id_compra']) {
                        $seat = $seatMap[$d['id_asiento']] ?? [];
                        $ev = $evMap[$c['id_evento']] ?? [];
                        $tickets[] = [
                            'id_detalle' => $d['id_detalle'],
                            'id_compra' => $c['id_compra'],
                            'fecha_compra' => $c['fecha_compra'],
                            'evento' => $ev['nombre_evento'] ?? 'Evento',
                            'artista' => $ev['artista'] ?? '',
                            'ciudad' => $ev['ciudad'] ?? '',
                            'fecha_evento' => $ev['fecha_evento'] ?? '',
                            'seccion_fila' => $seat['seccion_fila'] ?? '',
                            'precio' => $seat['precio'] ?? 0,
                            'nodo_origen' => regionLabel($r),
                            'qr_dinamico' => generateDynamicQr((int)$c['id_compra'], (int)$d['id_asiento']),
                            'segundos_restantes_qr' => 30 - (time() % 30)
                        ];
                    }
                }
            }
        }
        jsonOut(['ok' => true, 'boletos' => $tickets]);
    }

    case 'get_my_private_data': {
        $user = requireRole(['Comprador'], true);
        $region = countryToRegion($user['pais_residencia']);
        $priv = getUsuarioPrivado($region, (int)$user['id_usuario']);
        jsonOut([
            'ok' => true,
            'nodo_local' => regionLabel($region),
            'fragmento' => "usuario_privado_{$region}",
            'publico' => $user,
            'privado' => $priv
        ]);
    }

    case 'create_event': {
        $user = requireRole(['Organizador_Evento', 'Equipo_Tecnico'], true);
        $nombre = trim($data['nombre_evento'] ?? '');
        $artista = trim($data['artista'] ?? '');
        $pais = trim($data['pais_sede'] ?? 'Mexico');
        $ciudad = trim($data['ciudad'] ?? '');
        $fecha = trim($data['fecha_evento'] ?? '');
        $pVip = (float)($data['precio_vip'] ?? 2500);
        $pPlatea = (float)($data['precio_platea'] ?? 1400);
        $pGeneral = (float)($data['precio_general'] ?? 750);

        if ($nombre === '' || $artista === '' || $ciudad === '' || $fecha === '') {
            jsonOut(['ok' => false, 'error' => 'Completa todos los datos del evento.'], 400);
        }

        $region = countryToRegion($pais);
        $nodeCheck = checkNodeWritable($region);
        if (!$nodeCheck['ok']) {
            jsonOut(['ok' => false, 'error' => $nodeCheck['error']], 503);
        }

        $evKey = "evento_{$region}";
        $seatKey = "asiento_{$region}";

        $newId = random_int(400, 999);
        $nuevoEvento = [
            'id_evento' => $newId,
            'nombre_evento' => $nombre,
            'artista' => $artista,
            'pais_sede' => $pais,
            'ciudad' => $ciudad,
            'fecha_evento' => str_replace('T', ' ', $fecha),
            'id_organizador' => (int)$user['id_usuario']
        ];
        insertEvent($region, $nuevoEvento);
        $newSeats = generateSeatsForEvent($newId, $pVip, $pPlatea, $pGeneral);
        foreach ($newSeats as $s) {
            saveSeat($region, $s);
        }

        syncGlobalCache();
        appendAuditLog($region, 'CREATE_EVENT', "Evento '{$nombre}' (#{$newId}) + 24 asientos creados en {$evKey}/{$seatKey} (Cassandra).");

        jsonOut([
            'ok' => true,
            'evento' => $nuevoEvento,
            'nodo' => regionLabel($region),
            'fragmentos' => "{$evKey}, {$seatKey}"
        ]);
    }

    case 'get_organizer_stats': {
        requireRole(['Organizador_Evento', 'Equipo_Tecnico'], true);
        syncGlobalCache();

        $eventStats = [];
        $totalIngresos = 0.0;
        $totalVendidos = 0;
        $totalDisponibles = 0;
        $totalCongelados = 0;

        foreach (['mx', 'us', 'eu'] as $r) {
            $eventos = getRegionEvents($r);
            $asientos = getRegionSeats($r);
            $compras = getRegionCompras($r);

            foreach ($eventos as $ev) {
                $evSeats = array_filter($asientos, fn($a) => (int)$a['id_evento'] === (int)$ev['id_evento']);
                $vendidos = count(array_filter($evSeats, fn($a) => $a['estado_bloqueo'] === 'Vendido'));
                $congelados = count(array_filter($evSeats, fn($a) => $a['estado_bloqueo'] === 'Congelado'));
                $disponibles = count(array_filter($evSeats, fn($a) => $a['estado_bloqueo'] === 'Disponible'));

                $ingresos = 0.0;
                foreach ($compras as $c) {
                    if ((int)$c['id_evento'] === (int)$ev['id_evento']) {
                        $ingresos += (float)$c['monto_total'];
                    }
                }

                $totalIngresos += $ingresos;
                $totalVendidos += $vendidos;
                $totalDisponibles += $disponibles;
                $totalCongelados += $congelados;

                $eventStats[] = [
                    'id_evento' => $ev['id_evento'],
                    'nombre_evento' => $ev['nombre_evento'],
                    'pais_sede' => $ev['pais_sede'],
                    'nodo' => regionLabel($r),
                    'vendidos' => $vendidos,
                    'congelados' => $congelados,
                    'disponibles' => $disponibles,
                    'total_asientos' => count($evSeats),
                    'ingresos' => $ingresos
                ];
            }
        }

        jsonOut([
            'ok' => true,
            'privacidad_nota' => 'Acceso restringido: usuario_privado_* (datos bancarios/teléfono) oculto para Organizador_Evento.',
            'resumen' => [
                'ingresos_totales' => $totalIngresos,
                'boletos_vendidos' => $totalVendidos,
                'asientos_congelados' => $totalCongelados,
                'asientos_disponibles' => $totalDisponibles
            ],
            'eventos' => $eventStats
        ]);
    }

    case 'get_dba_overview': {
        requireRole(['Equipo_Tecnico'], true);
        syncGlobalCache();
        $catalogo = getCatalogoGlobal();
        $logs = getAuditLogs(30);
        $fragmentCounts = getTableCounts();
        $cassandra = getCassandraClusterInfo();

        jsonOut([
            'ok' => true,
            'cassandra' => $cassandra,
            'catalogo' => $catalogo,
            'conteo_fragmentos' => $fragmentCounts,
            'logs' => $logs
        ]);
    }

    case 'get_architecture_info': {
        $catalogo = getCatalogoGlobal();
        $cassandra = getCassandraClusterInfo();
        jsonOut([
            'ok' => true,
            'cassandra' => $cassandra,
            'catalogo' => $catalogo
        ]);
    }

    case 'toggle_node_state': {
        requireRole(['Equipo_Tecnico'], true);
        $nodeId = $data['node_id'] ?? '';
        $newState = $data['estado'] ?? 'online';
        $validStates = ['online', 'failover', 'offline'];

        if (!in_array($newState, $validStates, true)) {
            jsonOut(['ok' => false, 'error' => 'Estado inválido.'], 400);
        }

        $catalogo = getCatalogoGlobal();
        if (empty($catalogo['nodos'][$nodeId])) {
            jsonOut(['ok' => false, 'error' => 'Nodo no encontrado.'], 404);
        }

        $nodo = $catalogo['nodos'][$nodeId];
        $nodo['estado'] = $newState;
        if ($newState === 'failover') {
            $nodo['respaldo_estado'] = 'active';
        } elseif ($newState === 'online') {
            $nodo['respaldo_estado'] = 'standby';
        } else {
            $nodo['respaldo_estado'] = 'offline';
        }
        $nodo['ultima_sincronizacion'] = date('c');
        updateCatalogoNodo($nodo);

        appendAuditLog($nodeId, 'NODE_STATE_CHANGE', "DBA cambió estado de {$nodeId} a '{$newState}' en catalogo_global_nodos.");
        jsonOut(['ok' => true, 'nodo' => $nodo]);
    }

    case 'sync_replicas': {
        requireRole(['Equipo_Tecnico'], true);
        $cache = syncGlobalCache();
        appendAuditLog('CACHE_GLOBAL', 'SYNC_REPLICAS', 'Sincronización forzada de réplicas de lectura en Caché Global (Cassandra).');
        jsonOut(['ok' => true, 'actualizado_en' => $cache['actualizado_en']]);
    }

    case 'reset_demo': {
        requireRole(['Equipo_Tecnico'], true);
        initDistributedSystem(true);
        jsonOut(['ok' => true]);
    }

    case 'update_event_prices': {
        requireRole(['Organizador_Evento', 'Equipo_Tecnico'], true);
        $idEvento = (int)($data['id_evento'] ?? 0);
        $pVip = (float)($data['precio_vip'] ?? 0);
        $pPlatea = (float)($data['precio_platea'] ?? 0);
        $pGeneral = (float)($data['precio_general'] ?? 0);

        if ($idEvento <= 0 || $pVip < 50 || $pPlatea < 50 || $pGeneral < 50) {
            jsonOut(['ok' => false, 'error' => 'Datos de evento o precios inválidos.'], 400);
        }

        $targetRegion = null;
        $targetEvent = null;
        foreach (['mx', 'us', 'eu'] as $r) {
            foreach (getRegionEvents($r) as $ev) {
                if ((int)$ev['id_evento'] === $idEvento) {
                    $targetRegion = $r;
                    $targetEvent = $ev;
                    break 2;
                }
            }
        }
        if (!$targetRegion || !$targetEvent) {
            jsonOut(['ok' => false, 'error' => 'Evento no encontrado.'], 404);
        }

        $nodeCheck = checkNodeWritable($targetRegion);
        if (!$nodeCheck['ok']) {
            jsonOut(['ok' => false, 'error' => $nodeCheck['error']], 503);
        }

        $updated = 0;
        $priceByZone = ['VIP' => $pVip, 'Platea' => $pPlatea, 'General' => $pGeneral];
        foreach (getRegionSeats($targetRegion, $idEvento) as $seat) {
            if ($seat['estado_bloqueo'] !== 'Vendido' && isset($priceByZone[$seat['zona']])) {
                $seat['precio'] = $priceByZone[$seat['zona']];
                saveSeat($targetRegion, $seat);
                $updated++;
            }
        }

        syncGlobalCache();
        appendAuditLog($targetRegion, 'UPDATE_EVENT_PRICES', "Precios actualizados en asiento_{$targetRegion} para evento #{$idEvento} ({$updated} asientos).");
        jsonOut(['ok' => true, 'actualizados' => $updated, 'nodo' => regionLabel($targetRegion)]);
    }

    case 'validate_qr': {
        requireRole(['Organizador_Evento', 'Equipo_Tecnico'], true);
        $qr = strtoupper(trim($data['qr_dinamico'] ?? ''));
        if (!preg_match('/^TGQR-(\d+)-(\d+)-([A-F0-9]{12})$/', $qr, $m)) {
            jsonOut(['ok' => false, 'error' => 'Formato de código QR inválido. Debe iniciar con TGQR-...'], 400);
        }
        $idCompra = (int)$m[1];
        $idAsiento = (int)$m[2];
        $nowSlot = (int)floor(time() / 30);
        $validCurr = strtoupper(substr(hash('sha256', "TG-{$idCompra}-{$idAsiento}-{$nowSlot}"), 0, 12));
        $validPrev = strtoupper(substr(hash('sha256', "TG-{$idCompra}-{$idAsiento}-" . ($nowSlot - 1)), 0, 12));
        $isFresh = ($m[3] === $validCurr || $m[3] === $validPrev);

        if (!$isFresh) {
            jsonOut(['ok' => false, 'error' => 'Código QR expirado o alterado. Solicita el código actual al asistente.'], 403);
        }

        foreach (['mx', 'us', 'eu'] as $r) {
            foreach (getRegionDetalles($r) as $d) {
                if ((int)$d['id_compra'] === $idCompra && (int)$d['id_asiento'] === $idAsiento) {
                    $evName = 'Evento';
                    $seatLabel = "Asiento #{$idAsiento}";
                    foreach (getRegionCompras($r) as $c) {
                        if ((int)$c['id_compra'] === $idCompra) {
                            foreach (getRegionEvents($r) as $ev) {
                                if ((int)$ev['id_evento'] === (int)$c['id_evento']) {
                                    $evName = $ev['nombre_evento'];
                                    break;
                                }
                            }
                            break;
                        }
                    }
                    foreach (getRegionSeats($r) as $s) {
                        if ((int)$s['id_asiento'] === $idAsiento) {
                            $seatLabel = $s['seccion_fila'];
                            break;
                        }
                    }
                    appendAuditLog($r, 'VALIDATE_QR', "Acceso validado: Compra #{$idCompra}, {$seatLabel} ({$evName}).");
                    jsonOut([
                        'ok' => true,
                        'evento' => $evName,
                        'asiento' => $seatLabel,
                        'id_compra' => $idCompra,
                        'nodo' => regionLabel($r)
                    ]);
                }
            }
        }
        jsonOut(['ok' => false, 'error' => 'El boleto no existe en los registros regionales.'], 404);
    }

    case 'dba_inspect_fragment': {
        requireRole(['Equipo_Tecnico'], true);
        $fragment = trim($_GET['fragment'] ?? $data['fragment'] ?? '');
        $allowed = [
            'usuario_publico', 'catalogo_global_nodos', 'catalogo_global_fragmentos',
            'cache_global_eventos', 'cache_global_asientos', 'audit_log'
        ];
        foreach (['mx', 'us', 'eu'] as $r) {
            $allowed[] = "evento_{$r}";
            $allowed[] = "asiento_{$r}";
            $allowed[] = "usuario_privado_{$r}";
            $allowed[] = "compra_{$r}";
            $allowed[] = "detalle_boleto_{$r}";
        }
        if (!in_array($fragment, $allowed, true)) {
            jsonOut(['ok' => false, 'error' => 'Fragmento no permitido.'], 400);
        }
        $rows = db()->query("SELECT * FROM {$fragment} LIMIT 25");
        jsonOut(['ok' => true, 'fragment' => $fragment, 'rows' => $rows]);
    }

    case 'dba_delete_event': {
        requireRole(['Equipo_Tecnico'], true);
        $idEvento = (int)($data['id_evento'] ?? 0);
        if ($idEvento <= 0) {
            jsonOut(['ok' => false, 'error' => 'ID de evento inválido.'], 400);
        }
        foreach (['mx', 'us', 'eu'] as $r) {
            foreach (getRegionEvents($r) as $ev) {
                if ((int)$ev['id_evento'] === $idEvento) {
                    $c = db();
                    $c->query("DELETE FROM evento_{$r} WHERE id_evento = {$idEvento}");
                    $c->query("DELETE FROM cache_global_eventos WHERE id_evento = {$idEvento}");
                    foreach (getRegionSeats($r, $idEvento) as $s) {
                        $sid = (int)$s['id_asiento'];
                        $c->query("DELETE FROM asiento_{$r} WHERE id_asiento = {$sid}");
                        $c->query("DELETE FROM cache_global_asientos WHERE id_asiento = {$sid}");
                    }
                    appendAuditLog($r, 'DELETE_EVENT', "DBA eliminó evento #{$idEvento} y sus asientos de {$r} y Caché Global.");
                    jsonOut(['ok' => true, 'region' => $r]);
                }
            }
        }
        jsonOut(['ok' => false, 'error' => 'Evento no encontrado.'], 404);
    }

    default:
        jsonOut(['ok' => false, 'error' => 'Acción no reconocida.'], 400);
}
