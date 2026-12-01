<?php
header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', 0);

$rutas = [
    __DIR__ . '/../../config/conexion.php',
    __DIR__ . '/../config/conexion.php',
    __DIR__ . '/../../config/db.php',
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
    $fechaInicio = trim($_GET['fecha_inicio'] ?? '');
    $fechaFin    = trim($_GET['fecha_fin'] ?? '');
    $estado      = strtolower(trim($_GET['estado'] ?? 'todas'));

    $colsOrd   = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'ordenes'")->fetchAll(PDO::FETCH_COLUMN);
    $colIdOrd  = in_array('id_orden', $colsOrd) ? 'id_orden' : 'id';
    $colFecha  = in_array('creado_en', $colsOrd) ? 'creado_en' : (in_array('fecha_creacion', $colsOrd) ? 'fecha_creacion' : 'CURRENT_TIMESTAMP');
    $colFolio  = in_array('folio', $colsOrd) ? "COALESCE(o.folio, 'ORD-' || o.$colIdOrd)" : "'ORD-' || o.$colIdOrd";
    $colEstado = in_array('estado', $colsOrd) ? "COALESCE(o.estado, 'ABIERTA')" : "'ABIERTA'";
    $colTotal  = in_array('total', $colsOrd) ? 'COALESCE(o.total, 0)' : '0';

    $where = ["1=1"];
    $params = [];

    if ($fechaInicio !== '') {
        $where[] = "CAST(o.$colFecha AS DATE) >= ?";
        $params[] = $fechaInicio;
    }
    if ($fechaFin !== '') {
        $where[] = "CAST(o.$colFecha AS DATE) <= ?";
        $params[] = $fechaFin;
    }
    if ($estado === 'abiertas') {
        $where[] = "LOWER($colEstado) NOT IN ('pagada', 'cerrada', 'completada', 'cobrada', 'cancelada', 'merma', 'anulada')";
    } elseif ($estado === 'pagadas') {
        $where[] = "LOWER($colEstado) IN ('pagada', 'cerrada', 'completada', 'cobrada')";
    } elseif ($estado === 'canceladas') {
        $where[] = "LOWER($colEstado) IN ('cancelada', 'merma', 'anulada')";
    }

    $hasMesa = in_array('id_mesa', $colsOrd);
    $hasEmp  = in_array('id_empleado', $colsOrd) || in_array('id_usuario', $colsOrd);
    $colEmp  = in_array('id_empleado', $colsOrd) ? 'id_empleado' : (in_array('id_usuario', $colsOrd) ? 'id_usuario' : null);

    $joinMesa = "";
    $exprMesa = "'Mostrador / Rápida'";
    if ($hasMesa) {
        $chkMesas = $conn->query("SELECT to_regclass('public.mesas')")->fetchColumn();
        if ($chkMesas) {
            $colsMesas = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'mesas'")->fetchAll(PDO::FETCH_COLUMN);
            $pkMesa = in_array('id_mesa', $colsMesas) ? 'id_mesa' : 'id';
            $candCols = [];
            foreach (['numero_mesa', 'nombre', 'codigo', 'mesa', 'etiqueta'] as $c) {
                if (in_array($c, $colsMesas)) {
                    $candCols[] = "NULLIF(TRIM(CAST(m.$c AS TEXT)), '')";
                }
            }
            $joinMesa = "LEFT JOIN public.mesas m ON o.id_mesa = m.$pkMesa";
            if (!empty($candCols)) {
                $valMesa = "COALESCE(" . implode(", ", $candCols) . ")";
                $exprMesa = "CASE WHEN o.id_mesa IS NULL THEN 'Mostrador / Rápida' ELSE COALESCE(CASE WHEN $valMesa ~ '^[0-9]+$' THEN 'Mesa ' || $valMesa ELSE $valMesa END, 'Mesa #' || o.id_mesa) END";
            } else {
                $exprMesa = "CASE WHEN o.id_mesa IS NULL THEN 'Mostrador / Rápida' ELSE 'Mesa #' || o.id_mesa END";
            }
        } else {
            $exprMesa = "CASE WHEN o.id_mesa IS NULL THEN 'Mostrador / Rápida' ELSE 'Mesa #' || o.id_mesa END";
        }
    }

    $joinEmp = "";
    $exprEmp = "'Caja / Sala'";
    if ($hasEmp && $colEmp) {
        $chkEmp = $conn->query("SELECT to_regclass('public.empleados')")->fetchColumn();
        if ($chkEmp) {
            $colsEmp   = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'empleados'")->fetchAll(PDO::FETCH_COLUMN);
            $pkEmp     = in_array('id_empleado', $colsEmp) ? 'id_empleado' : 'id';
            $nombreEmp = in_array('nombre', $colsEmp) ? (in_array('apellido', $colsEmp) ? "TRIM(COALESCE(e.nombre,'') || ' ' || COALESCE(e.apellido,''))" : "e.nombre") : "'Empleado #' || o.$colEmp";
            $joinEmp   = "LEFT JOIN public.empleados e ON o.$colEmp = e.$pkEmp";
            $exprEmp   = "COALESCE(NULLIF($nombreEmp, ''), 'Empleado #' || o.$colEmp)";
        }
    }

    $sql = "
        SELECT
            o.$colIdOrd AS id_orden,
            $colFolio AS folio,
            o.$colFecha AS fecha_apertura,
            $exprMesa AS mesa,
            $exprEmp AS mesero,
            $colTotal AS total,
            $colEstado AS estado
        FROM public.ordenes o
        $joinMesa
        $joinEmp
        WHERE " . implode(" AND ", $where) . "
        ORDER BY o.$colIdOrd DESC
        LIMIT 1000
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $ordenes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $tblDet = null;
    if ($conn->query("SELECT to_regclass('public.orden_detalle')")->fetchColumn()) {
        $tblDet = 'orden_detalle';
    } elseif ($conn->query("SELECT to_regclass('public.orden_detalles')")->fetchColumn()) {
        $tblDet = 'orden_detalles';
    }

    if ($tblDet && !empty($ordenes)) {
        $colsDet  = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = " . $conn->quote($tblDet))->fetchAll(PDO::FETCH_COLUMN);
        $fkOrd    = in_array('id_orden', $colsDet) ? 'id_orden' : 'orden_id';
        $fkProd   = in_array('id_producto', $colsDet) ? 'id_producto' : 'producto_id';
        $colCant  = in_array('cantidad', $colsDet) ? 'cantidad' : '1';
        $colPrec  = in_array('precio_unitario', $colsDet) ? 'precio_unitario' : (in_array('precio', $colsDet) ? 'precio' : '0');
        $colNotas = in_array('notas', $colsDet) ? 'notas' : "''";
        $exprNom  = in_array('nombre_producto', $colsDet) ? "COALESCE(NULLIF(od.nombre_producto, ''), p.nombre, 'Producto #' || od.$fkProd)" : "COALESCE(p.nombre, 'Producto #' || od.$fkProd)";

        $colsProd = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'productos'")->fetchAll(PDO::FETCH_COLUMN);
        $pkProd   = in_array('id_producto', $colsProd) ? 'id_producto' : 'id';
        $exprPrecProd = in_array('precio', $colsProd) ? "COALESCE(NULLIF(od.$colPrec, 0), p.precio, 0)" : "COALESCE(od.$colPrec, 0)";

        $stmtDet = $conn->prepare("
            SELECT
                $exprNom AS nombre,
                COALESCE(od.$colCant, 1) AS cantidad,
                $exprPrecProd AS precio,
                COALESCE(od.$colNotas, '') AS notas
            FROM public.$tblDet od
            LEFT JOIN public.productos p ON od.$fkProd = p.$pkProd
            WHERE od.$fkOrd = ?
        ");

        foreach ($ordenes as &$ord) {
            $stmtDet->execute([$ord['id_orden']]);
            $ord['items'] = $stmtDet->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        foreach ($ordenes as &$ord) {
            $ord['items'] = [];
        }
    }

    echo json_encode(['status' => 'success', 'data' => $ordenes], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
?>