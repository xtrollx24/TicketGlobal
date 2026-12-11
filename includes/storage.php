<?php
/**
 * Motor de Almacenamiento Distribuido sobre Apache Cassandra (Docker: node1eqa)
 * Implementa el Catálogo Global, Fragmentación Horizontal Primaria/Derivada,
 * Fragmentación Vertical de Usuarios y Replicación Parcial en Caché Global (A9).
 */

require_once __DIR__ . '/cassandra.php';

define('FREEZE_SECONDS', 300); // 5 minutos de congelamiento temporal

function db(): CassandraClient {
    static $ready = false;
    $client = CassandraClient::getInstance();
    $client->connect();
    if ($ready) {
        return $client;
    }
    return $client;
}

function countryToRegion(string $pais): string {
    $p = mb_strtolower(trim($pais));
    if (in_array($p, ['mexico', 'méxico', 'mx'], true)) {
        return 'mx';
    }
    if (in_array($p, ['ee.uu.', 'eeuu', 'usa', 'estados unidos', 'us'], true)) {
        return 'us';
    }
    return 'eu';
}

function regionLabel(string $region): string {
    $labels = [
        'mx' => 'Nodo Regional México',
        'us' => 'Nodo Regional EE.UU.',
        'eu' => 'Nodo Regional Europa'
    ];
    return $labels[$region] ?? 'Nodo Desconocido';
}

function ensureCassandraSchema(): void {
    $c = CassandraClient::getInstance();
    $c->query("CREATE KEYSPACE IF NOT EXISTS " . CASSANDRA_KEYSPACE . " WITH replication = {'class': 'SimpleStrategy', 'replication_factor': 2}");
    $c->useKeyspace(CASSANDRA_KEYSPACE);

    $tables = [
        "CREATE TABLE IF NOT EXISTS catalogo_global_nodos (
            id text PRIMARY KEY,
            nombre text,
            ubicacion text,
            estado text,
            respaldo_estado text,
            latencia_ms int,
            ultima_sincronizacion text
        )",
        "CREATE TABLE IF NOT EXISTS catalogo_global_fragmentos (
            tabla text PRIMARY KEY,
            tipo text,
            criterio text,
            fragmentos text,
            ubicacion text,
            replicacion text
        )",
        "CREATE TABLE IF NOT EXISTS usuario_publico (
            id_usuario int PRIMARY KEY,
            nombre_completo text,
            correo text,
            pais_residencia text,
            rol text
        )",
        "CREATE TABLE IF NOT EXISTS cache_global_eventos (
            id_evento int PRIMARY KEY,
            nombre_evento text,
            artista text,
            pais_sede text,
            ciudad text,
            fecha_evento text,
            id_organizador int
        )",
        "CREATE TABLE IF NOT EXISTS cache_global_asientos (
            id_asiento int PRIMARY KEY,
            id_evento int,
            zona text,
            seccion_fila text,
            precio double,
            estado_bloqueo text,
            congelado_por int,
            congelado_hasta bigint
        )",
        "CREATE TABLE IF NOT EXISTS audit_log (
            id text PRIMARY KEY,
            ts text,
            nodo text,
            operacion text,
            detalle text
        )",
        "CREATE TABLE IF NOT EXISTS system_meta (
            key text PRIMARY KEY,
            value text
        )",
        "CREATE TABLE IF NOT EXISTS usuario_por_correo (
            correo text PRIMARY KEY,
            id_usuario int
        )"
    ];

    foreach (['mx', 'us', 'eu'] as $r) {
        $tables[] = "CREATE TABLE IF NOT EXISTS usuario_privado_{$r} (
            id_usuario int PRIMARY KEY,
            token_tarjeta text,
            direccion_facturacion text,
            telefono text
        )";
        $tables[] = "CREATE TABLE IF NOT EXISTS evento_{$r} (
            id_evento int PRIMARY KEY,
            nombre_evento text,
            artista text,
            pais_sede text,
            ciudad text,
            fecha_evento text,
            id_organizador int
        )";
        $tables[] = "CREATE TABLE IF NOT EXISTS asiento_{$r} (
            id_asiento int PRIMARY KEY,
            id_evento int,
            zona text,
            seccion_fila text,
            precio double,
            estado_bloqueo text,
            congelado_por int,
            congelado_hasta bigint
        )";
        $tables[] = "CREATE TABLE IF NOT EXISTS compra_{$r} (
            id_compra int PRIMARY KEY,
            id_usuario int,
            id_evento int,
            pais_sede text,
            fecha_compra text,
            monto_total double,
            estado_pago text
        )";
        $tables[] = "CREATE TABLE IF NOT EXISTS detalle_boleto_{$r} (
            id_detalle int PRIMARY KEY,
            id_compra int,
            id_asiento int,
            qr_dinamico text,
            qr_expira bigint
        )";
    }

    foreach ($tables as $ddl) {
        $c->query($ddl);
    }
}

/**
 * Inicializa el keyspace y los fragmentos en Cassandra (node1eqa) si están vacíos o si se solicita reinicio.
 */
function initDistributedSystem(bool $forceReset = false): void {
    $c = CassandraClient::getInstance();
    ensureCassandraSchema();

    if (!$forceReset) {
        $existing = $c->query("SELECT id FROM catalogo_global_nodos LIMIT 1");
        if (!empty($existing)) {
            return;
        }
    } else {
        $toTruncate = [
            'catalogo_global_nodos', 'catalogo_global_fragmentos',
            'usuario_publico', 'usuario_por_correo', 'cache_global_eventos', 'cache_global_asientos',
            'audit_log', 'system_meta'
        ];
        foreach (['mx', 'us', 'eu'] as $r) {
            $toTruncate[] = "usuario_privado_{$r}";
            $toTruncate[] = "evento_{$r}";
            $toTruncate[] = "asiento_{$r}";
            $toTruncate[] = "compra_{$r}";
            $toTruncate[] = "detalle_boleto_{$r}";
        }
        foreach ($toTruncate as $tbl) {
            $c->query("DROP TABLE IF EXISTS {$tbl}");
        }
        ensureCassandraSchema();
    }

    $nowIso = date('c');
    $nodos = [
        ['mx', 'Nodo Regional México', 'Ciudad de México / Jala Edge', 'online', 'standby', 18, $nowIso],
        ['us', 'Nodo Regional EE.UU.', 'Dallas, TX', 'online', 'standby', 34, $nowIso],
        ['eu', 'Nodo Regional Europa', 'Madrid / Frankfurt', 'online', 'standby', 62, $nowIso],
        ['cache_global', 'Nodos Perimetrales (Caché Global)', 'Edge Mundial (Solo Lectura)', 'online', 'standby', 9, $nowIso],
        ['cdn', 'Servidores CDN Independientes', 'Multimedia / Estático', 'online', 'standby', 7, $nowIso],
    ];
    foreach ($nodos as $n) {
        $c->query(sprintf(
            "INSERT INTO catalogo_global_nodos (id, nombre, ubicacion, estado, respaldo_estado, latencia_ms, ultima_sincronizacion) VALUES (%s, %s, %s, %s, %s, %d, %s)",
            CassandraClient::quote($n[0]),
            CassandraClient::quote($n[1]),
            CassandraClient::quote($n[2]),
            CassandraClient::quote($n[3]),
            CassandraClient::quote($n[4]),
            $n[5],
            CassandraClient::quote($n[6])
        ));
    }

    $fragmentos = [
        [
            'EVENTO / ASIENTO',
            'Horizontal Primaria',
            "pais_sede = 'Mexico' | 'EE.UU.' | 'Europa'",
            'evento_mx, asiento_mx, evento_us, asiento_us, evento_eu, asiento_eu',
            'Nodos Regionales (MX, EE.UU., Europa) + Réplicas de lectura en Caché Global',
            'Síncrona en respaldo regional; Caché Global solo lectura'
        ],
        [
            'USUARIO (Público / Privado)',
            'Vertical + Horizontal',
            'Separación datos acceso vs datos financieros por pais_residencia',
            'usuario_publico, usuario_privado_mx, usuario_privado_us, usuario_privado_eu',
            'usuario_publico en Nodos Regionales; usuario_privado exclusivamente en Nodo Local del país',
            'usuario_privado NO replicado fuera del país'
        ],
        [
            'COMPRA / DETALLE_BOLETO',
            'Horizontal Derivada',
            'Derivada según id_evento / pais_sede de la transacción',
            'compra_mx, compra_us, compra_eu',
            'Nodo Regional correspondiente a la sede del evento',
            'Síncrona entre nodos de respaldo de la misma región'
        ]
    ];
    foreach ($fragmentos as $f) {
        $c->query(sprintf(
            "INSERT INTO catalogo_global_fragmentos (tabla, tipo, criterio, fragmentos, ubicacion, replicacion) VALUES (%s, %s, %s, %s, %s, %s)",
            CassandraClient::quote($f[0]),
            CassandraClient::quote($f[1]),
            CassandraClient::quote($f[2]),
            CassandraClient::quote($f[3]),
            CassandraClient::quote($f[4]),
            CassandraClient::quote($f[5])
        ));
    }

    $usuariosPublicos = [
        [1, 'Carlos Méndez (Fan MX)', 'carlos.fan@ticketglobal.com', 'Mexico', 'Comprador'],
        [2, 'Laura Gómez (Organizadora)', 'laura.org@ticketglobal.com', 'Mexico', 'Organizador_Evento'],
        [3, 'Admin DBA Mesh', 'dba@ticketglobal.com', 'Mexico', 'Equipo_Tecnico'],
        [4, 'Emily Carter (Fan US)', 'emily.fan@ticketglobal.com', 'EE.UU.', 'Comprador'],
    ];
    foreach ($usuariosPublicos as $u) {
        insertUsuarioPublico([
            'id_usuario' => $u[0],
            'nombre_completo' => $u[1],
            'correo' => $u[2],
            'pais_residencia' => $u[3],
            'rol' => $u[4]
        ]);
    }

    insertUsuarioPrivado('mx', [
        'id_usuario' => 1,
        'token_tarjeta' => 'tok_visa_mx_4821',
        'direccion_facturacion' => 'Av. Insurgentes Sur 1420, CDMX, México',
        'telefono' => '+52 55 1234 5678'
    ]);
    insertUsuarioPrivado('us', [
        'id_usuario' => 4,
        'token_tarjeta' => 'tok_mc_us_9012',
        'direccion_facturacion' => '742 Evergreen Terrace, Dallas, TX',
        'telefono' => '+1 214 555 0199'
    ]);

    $eventosMx = [
        [
            'id_evento' => 101,
            'nombre_evento' => 'Tour Mundial Noches de Neón',
            'artista' => 'Estrella Latina',
            'pais_sede' => 'Mexico',
            'ciudad' => 'Estadio Azteca, CDMX',
            'fecha_evento' => '2026-12-18 20:30:00',
            'id_organizador' => 2
        ],
        [
            'id_evento' => 102,
            'nombre_evento' => 'Clásico Nacional Final',
            'artista' => 'Liga MX',
            'pais_sede' => 'Mexico',
            'ciudad' => 'Estadio Akron, Guadalajara',
            'fecha_evento' => '2026-12-22 19:00:00',
            'id_organizador' => 2
        ]
    ];
    foreach ($eventosMx as $ev) {
        insertEvent('mx', $ev);
    }

    insertEvent('us', [
        'id_evento' => 201,
        'nombre_evento' => 'Cyber Synth Arena Live',
        'artista' => 'The Midnight Pulse',
        'pais_sede' => 'EE.UU.',
        'ciudad' => 'AT&T Stadium, Dallas',
        'fecha_evento' => '2027-01-15 21:00:00',
        'id_organizador' => 2
    ]);

    insertEvent('eu', [
        'id_evento' => 301,
        'nombre_evento' => 'Copa Europea Gran Final',
        'artista' => 'UEFA Champions',
        'pais_sede' => 'Europa',
        'ciudad' => 'Santiago Bernabéu, Madrid',
        'fecha_evento' => '2027-02-10 20:45:00',
        'id_organizador' => 2
    ]);

    $asientosMx = array_merge(
        generateSeatsForEvent(101, 2500, 1400, 750),
        generateSeatsForEvent(102, 2200, 1200, 650)
    );
    $asientosMx[0]['estado_bloqueo'] = 'Vendido';
    $asientosMx[1]['estado_bloqueo'] = 'Vendido';
    $asientosMx[8]['estado_bloqueo'] = 'Vendido';

    foreach ($asientosMx as $s) {
        saveSeat('mx', $s);
    }
    foreach (generateSeatsForEvent(201, 3200, 1800, 950) as $s) {
        saveSeat('us', $s);
    }
    foreach (generateSeatsForEvent(301, 3800, 2100, 1100) as $s) {
        saveSeat('eu', $s);
    }

    insertCompra('mx', [
        'id_compra' => 5001,
        'id_usuario' => 1,
        'id_evento' => 101,
        'pais_sede' => 'Mexico',
        'fecha_compra' => date('Y-m-d H:i:s', strtotime('-2 hours')),
        'monto_total' => 5000.00,
        'estado_pago' => 'Pagado'
    ]);
    insertCompra('mx', [
        'id_compra' => 5002,
        'id_usuario' => 4,
        'id_evento' => 101,
        'pais_sede' => 'Mexico',
        'fecha_compra' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        'monto_total' => 1400.00,
        'estado_pago' => 'Pagado'
    ]);

    insertDetalleBoleto('mx', [
        'id_detalle' => 7001,
        'id_compra' => 5001,
        'id_asiento' => $asientosMx[0]['id_asiento'],
        'qr_dinamico' => generateDynamicQr(5001, $asientosMx[0]['id_asiento']),
        'qr_expira' => time() + 30
    ]);
    insertDetalleBoleto('mx', [
        'id_detalle' => 7002,
        'id_compra' => 5001,
        'id_asiento' => $asientosMx[1]['id_asiento'],
        'qr_dinamico' => generateDynamicQr(5001, $asientosMx[1]['id_asiento']),
        'qr_expira' => time() + 30
    ]);
    insertDetalleBoleto('mx', [
        'id_detalle' => 7003,
        'id_compra' => 5002,
        'id_asiento' => $asientosMx[8]['id_asiento'],
        'qr_dinamico' => generateDynamicQr(5002, $asientosMx[8]['id_asiento']),
        'qr_expira' => time() + 30
    ]);

    appendAuditLog('ALL', 'INIT_CASSANDRA', 'Keyspace ticketglobal y fragmentos A9 inicializados en Docker node1eqa (Cassandra).');
    syncGlobalCache();
}

function generateSeatsForEvent(int $idEvento, float $precioVip, float $precioPlatea, float $precioGeneral): array {
    $zones = [
        ['zona' => 'VIP', 'filas' => ['A1', 'A2', 'A3', 'A4', 'A5', 'A6'], 'precio' => $precioVip],
        ['zona' => 'Platea', 'filas' => ['B1', 'B2', 'B3', 'B4', 'B5', 'B6', 'B7', 'B8'], 'precio' => $precioPlatea],
        ['zona' => 'General', 'filas' => ['C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'C10'], 'precio' => $precioGeneral],
    ];
    $seats = [];
    $seq = 1;
    foreach ($zones as $z) {
        foreach ($z['filas'] as $fila) {
            $seats[] = [
                'id_asiento' => ($idEvento * 100) + $seq,
                'id_evento' => $idEvento,
                'zona' => $z['zona'],
                'seccion_fila' => $z['zona'] . ' - ' . $fila,
                'precio' => $z['precio'],
                'estado_bloqueo' => 'Disponible',
                'congelado_por' => null,
                'congelado_hasta' => null
            ];
            $seq++;
        }
    }
    return $seats;
}

function generateDynamicQr(int $idCompra, int $idAsiento): string {
    $slot = (int) floor(time() / 30);
    $hash = substr(hash('sha256', "TG-{$idCompra}-{$idAsiento}-{$slot}"), 0, 12);
    return "TGQR-{$idCompra}-{$idAsiento}-" . strtoupper($hash);
}

/* ==================== CRUD SOBRE CASSANDRA (node1eqa) ==================== */

function getCatalogoGlobal(): array {
    $c = db();
    $nodosRows = $c->query("SELECT id, nombre, ubicacion, estado, respaldo_estado, latencia_ms, ultima_sincronizacion FROM catalogo_global_nodos");
    $nodos = [];
    foreach ($nodosRows as $r) {
        $nodos[$r['id']] = $r;
    }
    $fragRows = $c->query("SELECT tabla, tipo, criterio, fragmentos, ubicacion, replicacion FROM catalogo_global_fragmentos");
    return [
        'nodos' => $nodos,
        'fragmentos' => $fragRows
    ];
}

function updateCatalogoNodo(array $nodo): void {
    db()->query(sprintf(
        "INSERT INTO catalogo_global_nodos (id, nombre, ubicacion, estado, respaldo_estado, latencia_ms, ultima_sincronizacion) VALUES (%s, %s, %s, %s, %s, %d, %s)",
        CassandraClient::quote($nodo['id']),
        CassandraClient::quote($nodo['nombre']),
        CassandraClient::quote($nodo['ubicacion']),
        CassandraClient::quote($nodo['estado']),
        CassandraClient::quote($nodo['respaldo_estado'] ?? 'standby'),
        (int)$nodo['latencia_ms'],
        CassandraClient::quote($nodo['ultima_sincronizacion'])
    ));
}

function getUsuariosPublicos(): array {
    $rows = db()->query("SELECT id_usuario, nombre_completo, correo, pais_residencia, rol FROM usuario_publico");
    usort($rows, fn($a, $b) => $a['id_usuario'] <=> $b['id_usuario']);
    return $rows;
}

function insertUsuarioPublico(array $u): array {
    $rows = db()->query(sprintf(
        "INSERT INTO usuario_publico (id_usuario, nombre_completo, correo, pais_residencia, rol) VALUES (%d, %s, %s, %s, %s) IF NOT EXISTS",
        (int)$u['id_usuario'],
        CassandraClient::quote($u['nombre_completo']),
        CassandraClient::quote($u['correo']),
        CassandraClient::quote($u['pais_residencia']),
        CassandraClient::quote($u['rol'])
    ));
    db()->query(sprintf(
        "INSERT INTO usuario_por_correo (correo, id_usuario) VALUES (%s, %d) IF NOT EXISTS",
        CassandraClient::quote(mb_strtolower(trim($u['correo']))),
        (int)$u['id_usuario']
    ));
    return [
        'applied' => (bool)($rows[0]['[applied]'] ?? false),
        'row' => $rows[0] ?? null
    ];
}

/**
 * Inserción condicional LWT (IF NOT EXISTS) para garantizar correo único sin duplicados.
 */
function registerUsuarioUnicoLWT(array $u): array {
    $correoNorm = mb_strtolower(trim($u['correo']));
    $resCorreo = db()->query(sprintf(
        "INSERT INTO usuario_por_correo (correo, id_usuario) VALUES (%s, %d) IF NOT EXISTS",
        CassandraClient::quote($correoNorm),
        (int)$u['id_usuario']
    ));
    $appliedCorreo = (bool)($resCorreo[0]['[applied]'] ?? false);
    if (!$appliedCorreo) {
        return [
            'applied' => false,
            'motivo' => 'correo_duplicado',
            'existente' => $resCorreo[0] ?? null
        ];
    }

    $resUser = db()->query(sprintf(
        "INSERT INTO usuario_publico (id_usuario, nombre_completo, correo, pais_residencia, rol) VALUES (%d, %s, %s, %s, %s) IF NOT EXISTS",
        (int)$u['id_usuario'],
        CassandraClient::quote($u['nombre_completo']),
        CassandraClient::quote($correoNorm),
        CassandraClient::quote($u['pais_residencia']),
        CassandraClient::quote($u['rol'])
    ));
    $appliedUser = (bool)($resUser[0]['[applied]'] ?? false);
    return [
        'applied' => $appliedUser,
        'motivo' => $appliedUser ? null : 'id_duplicado',
        'existente' => $resUser[0] ?? null
    ];
}

function insertUsuarioPrivado(string $region, array $p): void {
    db()->query(sprintf(
        "INSERT INTO usuario_privado_{$region} (id_usuario, token_tarjeta, direccion_facturacion, telefono) VALUES (%d, %s, %s, %s)",
        (int)$p['id_usuario'],
        CassandraClient::quote($p['token_tarjeta']),
        CassandraClient::quote($p['direccion_facturacion']),
        CassandraClient::quote($p['telefono'])
    ));
}

function getUsuarioPrivado(string $region, int $idUsuario): ?array {
    $rows = db()->query("SELECT id_usuario, token_tarjeta, direccion_facturacion, telefono FROM usuario_privado_{$region} WHERE id_usuario = {$idUsuario}");
    return $rows[0] ?? null;
}

function getRegionEvents(string $region): array {
    return db()->query("SELECT id_evento, nombre_evento, artista, pais_sede, ciudad, fecha_evento, id_organizador FROM evento_{$region}");
}

function insertEvent(string $region, array $ev): void {
    db()->query(sprintf(
        "INSERT INTO evento_{$region} (id_evento, nombre_evento, artista, pais_sede, ciudad, fecha_evento, id_organizador) VALUES (%d, %s, %s, %s, %s, %s, %d)",
        (int)$ev['id_evento'],
        CassandraClient::quote($ev['nombre_evento']),
        CassandraClient::quote($ev['artista']),
        CassandraClient::quote($ev['pais_sede']),
        CassandraClient::quote($ev['ciudad']),
        CassandraClient::quote($ev['fecha_evento']),
        (int)$ev['id_organizador']
    ));
}

function getRegionSeats(string $region, ?int $idEvento = null): array {
    $rows = db()->query("SELECT id_asiento, id_evento, zona, seccion_fila, precio, estado_bloqueo, congelado_por, congelado_hasta FROM asiento_{$region}");
    if ($idEvento !== null) {
        $rows = array_values(array_filter($rows, fn($r) => (int)$r['id_evento'] === $idEvento));
    }
    usort($rows, fn($a, $b) => $a['id_asiento'] <=> $b['id_asiento']);
    return $rows;
}

function saveSeat(string $region, array $s): void {
    $congPor = $s['congelado_por'] !== null ? (string)(int)$s['congelado_por'] : 'null';
    $congHasta = $s['congelado_hasta'] !== null ? (string)(int)$s['congelado_hasta'] : 'null';
    db()->query(sprintf(
        "INSERT INTO asiento_{$region} (id_asiento, id_evento, zona, seccion_fila, precio, estado_bloqueo, congelado_por, congelado_hasta) VALUES (%d, %d, %s, %s, %F, %s, %s, %s)",
        (int)$s['id_asiento'],
        (int)$s['id_evento'],
        CassandraClient::quote($s['zona']),
        CassandraClient::quote($s['seccion_fila']),
        (float)$s['precio'],
        CassandraClient::quote($s['estado_bloqueo']),
        $congPor,
        $congHasta
    ));
}

/**
 * Actualización condicional LWT (UPDATE ... IF) para congelar un asiento solo si está Disponible.
 */
function freezeSeatLWT(string $region, int $idAsiento, int $idUsuario, int $congeladoHasta): array {
    $rows = db()->query(sprintf(
        "UPDATE asiento_{$region} SET estado_bloqueo = 'Congelado', congelado_por = %d, congelado_hasta = %d WHERE id_asiento = %d IF estado_bloqueo = 'Disponible'",
        $idUsuario,
        $congeladoHasta,
        $idAsiento
    ));
    return [
        'applied' => (bool)($rows[0]['[applied]'] ?? false),
        'estado_actual' => $rows[0]['estado_bloqueo'] ?? null
    ];
}

/**
 * Actualización condicional LWT (UPDATE ... IF) para confirmar venta solo si sigue Congelado por el usuario.
 */
function confirmSeatSoldLWT(string $region, int $idAsiento, int $idUsuario): array {
    $rows = db()->query(sprintf(
        "UPDATE asiento_{$region} SET estado_bloqueo = 'Vendido', congelado_por = null, congelado_hasta = null WHERE id_asiento = %d IF estado_bloqueo = 'Congelado' AND congelado_por = %d",
        $idAsiento,
        $idUsuario
    ));
    return [
        'applied' => (bool)($rows[0]['[applied]'] ?? false),
        'estado_actual' => $rows[0]['estado_bloqueo'] ?? null
    ];
}

function insertCompra(string $region, array $cp): void {
    db()->query(sprintf(
        "INSERT INTO compra_{$region} (id_compra, id_usuario, id_evento, pais_sede, fecha_compra, monto_total, estado_pago) VALUES (%d, %d, %d, %s, %s, %F, %s)",
        (int)$cp['id_compra'],
        (int)$cp['id_usuario'],
        (int)$cp['id_evento'],
        CassandraClient::quote($cp['pais_sede']),
        CassandraClient::quote($cp['fecha_compra']),
        (float)$cp['monto_total'],
        CassandraClient::quote($cp['estado_pago'])
    ));
}

function getRegionCompras(string $region): array {
    return db()->query("SELECT id_compra, id_usuario, id_evento, pais_sede, fecha_compra, monto_total, estado_pago FROM compra_{$region}");
}

function insertDetalleBoleto(string $region, array $d): void {
    db()->query(sprintf(
        "INSERT INTO detalle_boleto_{$region} (id_detalle, id_compra, id_asiento, qr_dinamico, qr_expira) VALUES (%d, %d, %d, %s, %d)",
        (int)$d['id_detalle'],
        (int)$d['id_compra'],
        (int)$d['id_asiento'],
        CassandraClient::quote($d['qr_dinamico']),
        (int)$d['qr_expira']
    ));
}

function getRegionDetalles(string $region): array {
    return db()->query("SELECT id_detalle, id_compra, id_asiento, qr_dinamico, qr_expira FROM detalle_boleto_{$region}");
}

function appendAuditLog(string $nodo, string $operacion, string $detalle): void {
    $id = sprintf('%.6f_%s', microtime(true), bin2hex(random_bytes(3)));
    db()->query(sprintf(
        "INSERT INTO audit_log (id, ts, nodo, operacion, detalle) VALUES (%s, %s, %s, %s, %s)",
        CassandraClient::quote($id),
        CassandraClient::quote(date('Y-m-d H:i:s')),
        CassandraClient::quote(strtoupper($nodo)),
        CassandraClient::quote($operacion),
        CassandraClient::quote($detalle)
    ));
}

function getAuditLogs(int $limit = 40): array {
    $rows = db()->query("SELECT id, ts, nodo, operacion, detalle FROM audit_log");
    usort($rows, fn($a, $b) => strcmp($b['id'], $a['id']));
    $rows = array_slice($rows, 0, $limit);
    return array_map(fn($r) => [
        'timestamp' => $r['ts'],
        'nodo' => $r['nodo'],
        'operacion' => $r['operacion'],
        'detalle' => $r['detalle']
    ], $rows);
}

/**
 * Libera asientos cuyo congelamiento temporal de 5 minutos haya expirado.
 */
function releaseExpiredFreezes(string $region): bool {
    $seats = getRegionSeats($region);
    $now = time();
    $changed = false;
    foreach ($seats as $asiento) {
        if ($asiento['estado_bloqueo'] === 'Congelado' && !empty($asiento['congelado_hasta']) && $asiento['congelado_hasta'] <= $now) {
            $asiento['estado_bloqueo'] = 'Disponible';
            $asiento['congelado_por'] = null;
            $asiento['congelado_hasta'] = null;
            saveSeat($region, $asiento);
            $changed = true;
        }
    }
    if ($changed) {
        appendAuditLog($region, 'AUTO_UNFREEZE', "Liberación automática de asientos por expiración de 5 min en asiento_{$region}.");
    }
    return $changed;
}

/**
 * Replica los mapas de asientos y eventos en la Caché Global (solo lectura) dentro de Cassandra.
 */
function syncGlobalCache(): array {
    $c = db();
    $eventos = [];
    $asientos = [];

    foreach (['mx', 'us', 'eu'] as $r) {
        releaseExpiredFreezes($r);
        $evList = getRegionEvents($r);
        $seatList = getRegionSeats($r);
        foreach ($evList as $ev) {
            $eventos[] = $ev;
            $c->query(sprintf(
                "INSERT INTO cache_global_eventos (id_evento, nombre_evento, artista, pais_sede, ciudad, fecha_evento, id_organizador) VALUES (%d, %s, %s, %s, %s, %s, %d)",
                (int)$ev['id_evento'],
                CassandraClient::quote($ev['nombre_evento']),
                CassandraClient::quote($ev['artista']),
                CassandraClient::quote($ev['pais_sede']),
                CassandraClient::quote($ev['ciudad']),
                CassandraClient::quote($ev['fecha_evento']),
                (int)$ev['id_organizador']
            ));
        }
        foreach ($seatList as $s) {
            $asientos[] = $s;
            $congPor = $s['congelado_por'] !== null ? (string)(int)$s['congelado_por'] : 'null';
            $congHasta = $s['congelado_hasta'] !== null ? (string)(int)$s['congelado_hasta'] : 'null';
            $c->query(sprintf(
                "INSERT INTO cache_global_asientos (id_asiento, id_evento, zona, seccion_fila, precio, estado_bloqueo, congelado_por, congelado_hasta) VALUES (%d, %d, %s, %s, %F, %s, %s, %s)",
                (int)$s['id_asiento'],
                (int)$s['id_evento'],
                CassandraClient::quote($s['zona']),
                CassandraClient::quote($s['seccion_fila']),
                (float)$s['precio'],
                CassandraClient::quote($s['estado_bloqueo']),
                $congPor,
                $congHasta
            ));
        }
    }

    $nowIso = date('c');
    $c->query(sprintf(
        "INSERT INTO system_meta (key, value) VALUES ('cache_actualizado_en', %s)",
        CassandraClient::quote($nowIso)
    ));

    $catalogo = getCatalogoGlobal();
    if (!empty($catalogo['nodos']['cache_global'])) {
        $cg = $catalogo['nodos']['cache_global'];
        $cg['ultima_sincronizacion'] = $nowIso;
        updateCatalogoNodo($cg);
    }

    return [
        'actualizado_en' => $nowIso,
        'eventos' => $eventos,
        'asientos' => $asientos
    ];
}

function getGlobalCache(): array {
    $c = db();
    $eventos = $c->query("SELECT id_evento, nombre_evento, artista, pais_sede, ciudad, fecha_evento, id_organizador FROM cache_global_eventos");
    $asientos = $c->query("SELECT id_asiento, id_evento, zona, seccion_fila, precio, estado_bloqueo, congelado_por, congelado_hasta FROM cache_global_asientos");
    $meta = $c->query("SELECT value FROM system_meta WHERE key = 'cache_actualizado_en'");
    return [
        'actualizado_en' => $meta[0]['value'] ?? date('c'),
        'eventos' => $eventos,
        'asientos' => $asientos
    ];
}

/**
 * Verifica si el nodo regional (o su respaldo síncrono) puede atender transacciones.
 */
function checkNodeWritable(string $region): array {
    $catalogo = getCatalogoGlobal();
    $nodo = $catalogo['nodos'][$region] ?? null;
    if (!$nodo) {
        return ['ok' => false, 'via' => 'none', 'error' => 'Nodo regional no encontrado en Catálogo Global.'];
    }
    if ($nodo['estado'] === 'online') {
        return ['ok' => true, 'via' => 'primary'];
    }
    if ($nodo['estado'] === 'failover' || ($nodo['respaldo_estado'] ?? '') === 'active') {
        return ['ok' => true, 'via' => 'regional_backup'];
    }
    return [
        'ok' => false,
        'via' => 'offline',
        'error' => "El {$nodo['nombre']} está fuera de línea y sin respaldo activo."
    ];
}

function getTableCounts(): array {
    $c = db();
    $counts = [];
    foreach (['mx', 'us', 'eu'] as $r) {
        $counts[$r] = [
            "evento_{$r}" => count($c->query("SELECT id_evento FROM evento_{$r}")),
            "asiento_{$r}" => count($c->query("SELECT id_asiento FROM asiento_{$r}")),
            "usuario_privado_{$r}" => count($c->query("SELECT id_usuario FROM usuario_privado_{$r}")),
            "compra_{$r}" => count($c->query("SELECT id_compra FROM compra_{$r}")),
            "detalle_boleto_{$r}" => count($c->query("SELECT id_detalle FROM detalle_boleto_{$r}"))
        ];
    }
    return $counts;
}

function getCassandraClusterInfo(): array {
    $c = db();
    $local = $c->query("SELECT cluster_name, release_version, data_center, rack FROM system.local");
    $tables = $c->query("SELECT table_name FROM system_schema.tables WHERE keyspace_name = '" . CASSANDRA_KEYSPACE . "'");
    return [
        'host' => CASSANDRA_HOST . ':' . CASSANDRA_PORT,
        'container' => 'node1eqa',
        'keyspace' => CASSANDRA_KEYSPACE,
        'cluster' => $local[0]['cluster_name'] ?? 'Test Cluster',
        'version' => $local[0]['release_version'] ?? '5.0.9',
        'tables_count' => count($tables),
        'tables' => array_map(fn($t) => $t['table_name'], $tables)
    ];
}
