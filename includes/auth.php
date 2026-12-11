<?php
/**
 * Manejo de sesión y control de privilegios (RBAC) para TicketGlobal.
 * Perfiles operativos definidos en A9:
 * - Comprador (Fan)
 * - Organizador_Evento
 * - Equipo_Tecnico (DBA)
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function getCurrentUser(): ?array {
    return $_SESSION['user'] ?? null;
}

function requireRole(array $allowedRoles, bool $isApi = false): array {
    $user = getCurrentUser();
    if (!$user) {
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Sesión no iniciada.']);
            exit;
        }
        header('Location: index.php');
        exit;
    }

    if (!in_array($user['rol'], $allowedRoles, true)) {
        if ($isApi) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok' => false,
                'error' => "Acceso denegado para el perfil {$user['rol']}."
            ]);
            exit;
        }
        header('Location: index.php?error=forbidden');
        exit;
    }

    return $user;
}

function getRolePermissions(string $rol): array {
    $matrix = [
        'Comprador' => [
            'sql' => 'SELECT, INSERT, UPDATE (restringido)',
            'descripcion' => 'Consulta mapa replicado, inserta compra, congela asiento (5 min) y lee solo su usuario_privado.'
        ],
        'Organizador_Evento' => [
            'sql' => 'SELECT, INSERT, UPDATE',
            'descripcion' => 'Crea eventos, define zonas/precios y consulta reportes en tiempo real. Sin acceso a usuario_privado.'
        ],
        'Equipo_Tecnico' => [
            'sql' => 'SELECT, INSERT, UPDATE, DELETE (Administrador)',
            'descripcion' => 'Privilegios globales sobre todos los nodos y fragmentos, balanceo, réplicas y red Mesh.'
        ]
    ];
    return $matrix[$rol] ?? ['sql' => 'NONE', 'descripcion' => 'Sin permisos'];
}
