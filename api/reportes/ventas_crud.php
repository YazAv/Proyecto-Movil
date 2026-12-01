<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=utf-8');
error_reporting(E_ALL);
ini_set('display_errors', 0);

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$rutas = [
    __DIR__ . '/../config/conexion.php',
    __DIR__ . '/../../config/conexion.php',
    __DIR__ . '/../config/db.php',
    __DIR__ . '/../conexion.php'
];
foreach ($rutas as $r) {
    if (file_exists($r)) {
        require_once $r;
        break;
    }
}
if (!isset($conn) && isset($pdo)) $conn = $pdo;
if (!isset($conn) && class_exists('Database')) $conn = (new Database())->getConnection();

try {
    // Leer cuerpo JSON o POST tradicional de forma unificada
    $rawInput  = file_get_contents('php://input');
    $jsonInput = json_decode($rawInput, true);
    $datos     = is_array($jsonInput) ? array_merge($_POST, $jsonInput) : $_POST;

    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $accion = strtolower(trim($_GET['accion'] ?? $datos['accion'] ?? ''));

    // 1. Lista de empleados acotada para carga rápida del select
    $stmtEmp = $conn->query("
        SELECT id, id AS id_usuario, nombre, COALESCE(rol, 'CAJERO') AS rol
        FROM public.usuarios
        ORDER BY id ASC
        LIMIT 50
    ");
    $empleados = $stmtEmp->fetchAll(PDO::FETCH_ASSOC);

    if ($accion === 'empleados') {
        echo json_encode([
            'status' => 'success',
            'data'   => $empleados
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 2. Obtener detalle de una sola orden (si el modal de Editar consulta antes de abrirse)
    if (in_array($accion, ['obtener', 'detalle', 'get', 'ver'])) {
        $idOrden = intval($_GET['id'] ?? $_GET['id_orden'] ?? $datos['id'] ?? $datos['id_orden'] ?? 0);
        if ($idOrden > 0) {
            $stmtOne = $conn->prepare("
                SELECT o.*, o.id_orden AS id 
                FROM public.ordenes o 
                WHERE o.id_orden = :id
            ");
            $stmtOne->execute([':id' => $idOrden]);
            $orden = $stmtOne->fetch(PDO::FETCH_ASSOC);
            echo json_encode([
                'status' => 'success',
                'data'   => $orden,
                'orden'  => $orden
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    // 3. Cancelar / Anular orden (soporta POST, DELETE o GET con cualquier alias)
    if ($metodo === 'DELETE' || in_array($accion, ['cancelar', 'anular', 'eliminar', 'delete', 'cancel'])) {
        $idOrden = intval($datos['id'] ?? $datos['id_orden'] ?? $datos['orden_id'] ?? $_GET['id'] ?? $_GET['id_orden'] ?? 0);
        if ($idOrden <= 0) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ID de orden no recibido para cancelar'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $stmtCancel = $conn->prepare("UPDATE public.ordenes SET estado = 'CANCELADA' WHERE id_orden = :id");
        $stmtCancel->execute([':id' => $idOrden]);
        echo json_encode([
            'status'  => 'success',
            'message' => 'Orden cancelada correctamente'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 4. Editar / Actualizar orden (soporta POST o PUT con cualquier alias de campos)
    if ($metodo === 'PUT' || in_array($accion, ['editar', 'actualizar', 'update', 'edit', 'guardar']) || ($metodo === 'POST' && $accion === '')) {
        $idOrden   = intval($datos['id'] ?? $datos['id_orden'] ?? $datos['orden_id'] ?? $_GET['id'] ?? 0);
        $idUsuario = $datos['id_usuario'] ?? $datos['empleado_id'] ?? $datos['usuario_id'] ?? null;
        $idUsuario = ($idUsuario !== '' && $idUsuario !== null && $idUsuario !== 'undefined') ? intval($idUsuario) : null;
        $descuento = floatval($datos['descuento'] ?? 0);
        $propina   = floatval($datos['propina'] ?? 0);
        $total     = floatval($datos['total'] ?? $datos['total_neto'] ?? 0);
        $estadoEd  = strtoupper(trim($datos['estado'] ?? 'PAGADA'));

        if ($idOrden <= 0) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'No se recibió el ID de la orden. Datos recibidos: ' . json_encode($datos)
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmtEdit = $conn->prepare("
            UPDATE public.ordenes 
            SET id_usuario = :id_usuario,
                descuento  = :descuento,
                propina    = :propina,
                total      = :total,
                estado     = :estado
            WHERE id_orden = :id
        ");
        $stmtEdit->execute([
            ':id_usuario' => $idUsuario,
            ':descuento'  => $descuento,
            ':propina'    => $propina,
            ':total'      => $total,
            ':estado'     => $estadoEd,
            ':id'         => $idOrden
        ]);
        echo json_encode([
            'status'  => 'success',
            'message' => 'Orden actualizada correctamente'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 5. Filtros y búsqueda global
    $fechaInicio = $_GET['fecha_inicio'] ?? $_GET['inicio'] ?? date('Y-m-d', strtotime('-15 days'));
    $fechaFin    = $_GET['fecha_fin']    ?? $_GET['fin']    ?? date('Y-m-d');
    $empleado    = $_GET['empleado']     ?? $_GET['cajero'] ?? '';
    $estado      = $_GET['estado']       ?? '';
    $busqueda    = trim($_GET['busqueda'] ?? $_GET['q'] ?? $_GET['buscar'] ?? '');

    $where  = " WHERE 1=1 ";
    $params = [];

    if ($busqueda !== '') {
        $where .= " AND (
            COALESCE(o.folio, '#' || o.id_orden) ILIKE :busqueda
            OR CAST(o.id_orden AS TEXT) ILIKE :busqueda
            OR COALESCE('Mesa ' || m.numero_mesa, 'Mostrador') ILIKE :busqueda
            OR COALESCE(u.nombre, '') ILIKE :busqueda
        )";
        $params[':busqueda'] = '%' . $busqueda . '%';
    } else {
        $where .= " AND o.creado_en >= (:inicio::date) AND o.creado_en < (:fin::date + INTERVAL '1 day')";
        $params[':inicio'] = $fechaInicio;
        $params[':fin']    = $fechaFin;
    }

    if (!empty($empleado) && strtolower($empleado) !== 'todos' && $empleado !== 'undefined') {
        $where .= " AND o.id_usuario = :empleado";
        $params[':empleado'] = $empleado;
    }

    if (!empty($estado) && strtolower($estado) !== 'todos' && $estado !== 'undefined') {
        $where .= " AND UPPER(o.estado) = UPPER(:estado)";
        $params[':estado'] = $estado;
    }

    // 6. KPIs reales sobre el total de registros filtrados
    $sqlKpi = "SELECT 
                    COUNT(*) AS total_registros,
                    COUNT(*) FILTER (WHERE UPPER(o.estado) IN ('PAGADA', 'COBRADA', 'COMPLETADA')) AS tickets_cobrados,
                    COALESCE(SUM(o.total) FILTER (WHERE UPPER(o.estado) IN ('PAGADA', 'COBRADA', 'COMPLETADA')), 0) AS ingresos_totales
               FROM public.ordenes o
               LEFT JOIN public.usuarios u ON o.id_usuario = u.id
               LEFT JOIN public.mesas m ON o.id_mesa = m.id_mesa
               $where";
    $stmtKpi = $conn->prepare($sqlKpi);
    $stmtKpi->execute($params);
    $kpiRow = $stmtKpi->fetch(PDO::FETCH_ASSOC);

    $totalRegistros  = intval($kpiRow['total_registros'] ?? 0);
    $ticketsCobrados = intval($kpiRow['tickets_cobrados'] ?? 0);
    $ingresosTotales = floatval($kpiRow['ingresos_totales'] ?? 0);
    $ticketPromedio  = $ticketsCobrados > 0 ? ($ingresosTotales / $ticketsCobrados) : 0.0;

    // 7. Filas para la tabla (150 por defecto, 500 en búsqueda directa)
    $limite = ($busqueda !== '') ? 500 : 150;

    $sql = "SELECT 
                o.id_orden AS id,
                o.id_orden,
                COALESCE(o.folio, '#' || o.id_orden) AS folio,
                TO_CHAR(o.creado_en, 'DD/MM/YYYY HH24:MI') AS fecha,
                TO_CHAR(o.creado_en, 'DD/MM/YYYY HH24:MI') AS fecha_hora,
                o.creado_en,
                o.id_usuario,
                COALESCE(u.nombre, 'Administrador General') AS empleado,
                COALESCE(u.nombre, 'Administrador General') AS cajero,
                o.id_mesa,
                CASE 
                    WHEN m.numero_mesa IS NOT NULL THEN 'Mesa ' || m.numero_mesa
                    WHEN o.id_mesa IS NOT NULL THEN 'Mesa #' || o.id_mesa
                    ELSE 'Mostrador'
                END AS mesa,
                CASE 
                    WHEN m.numero_mesa IS NOT NULL THEN 'Mesa ' || m.numero_mesa
                    WHEN o.id_mesa IS NOT NULL THEN 'Mesa #' || o.id_mesa
                    ELSE 'Mostrador'
                END AS mesa_servicio,
                COALESCE(o.descuento, 0.00) AS descuento,
                COALESCE(o.propina, 0.00) AS propina,
                COALESCE(o.total, 0.00) AS total,
                COALESCE(o.total, 0.00) AS total_neto,
                UPPER(COALESCE(o.estado, 'ABIERTA')) AS estado
            FROM public.ordenes o
            LEFT JOIN public.usuarios u ON o.id_usuario = u.id
            LEFT JOIN public.mesas m ON o.id_mesa = m.id_mesa
            $where
            ORDER BY o.id_orden DESC
            LIMIT $limite";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $ventas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'status'           => 'success',
        'total_registros'  => $totalRegistros,
        'mostrando'        => count($ventas),
        'tickets_cobrados' => $ticketsCobrados,
        'ticket_promedio'  => round($ticketPromedio, 2),
        'ingresos_totales' => round($ingresosTotales, 2),
        'kpis' => [
            'tickets_cobrados' => $ticketsCobrados,
            'ticket_promedio'  => round($ticketPromedio, 2),
            'ingresos_totales' => round($ingresosTotales, 2)
        ],
        'empleados'        => $empleados,
        'ventas'           => $ventas,
        'data'             => $ventas
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
?>