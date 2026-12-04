<?php
// api/caja/procesar_pago.php
header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('America/Mexico_City');
error_reporting(E_ALL);
ini_set('display_errors', 0);

$rutas = [
    __DIR__ . '/../../config/conexion.php',
    __DIR__ . '/../config/conexion.php',
    __DIR__ . '/../../config/db.php',
    __DIR__ . '/../config.php',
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

function notificarSocketPago($evento, $payload) {
    try {
        $ch = curl_init('http://127.0.0.1:3000/emitir');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['evento' => $evento, 'data' => $payload]));
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, 400);
        curl_exec($ch);
        curl_close($ch);
    } catch (Throwable $e) {}
}

try {
    if (!$conn) {
        throw new Exception("No se pudo conectar a la base de datos.");
    }

    // Asegurar columnas en public.pagos
    $conn->exec("ALTER TABLE public.pagos ADD COLUMN IF NOT EXISTS id_turno integer");
    $conn->exec("ALTER TABLE public.pagos ADD COLUMN IF NOT EXISTS metodo_pago character varying(50)");
    $conn->exec("ALTER TABLE public.pagos ADD COLUMN IF NOT EXISTS monto_pagado numeric(10,2)");
    $conn->exec("ALTER TABLE public.pagos ADD COLUMN IF NOT EXISTS monto numeric(10,2)");
    $conn->exec("ALTER TABLE public.pagos ADD COLUMN IF NOT EXISTS monto_recibido numeric(10,2)");
    $conn->exec("ALTER TABLE public.pagos ADD COLUMN IF NOT EXISTS cambio numeric(10,2) DEFAULT 0");
    $conn->exec("ALTER TABLE public.pagos ADD COLUMN IF NOT EXISTS fecha_pago timestamp without time zone DEFAULT CURRENT_TIMESTAMP");

    // Asegurar columnas de cierre en public.ordenes que actualiza sp_registrar_pago
    $conn->exec("ALTER TABLE public.ordenes ADD COLUMN IF NOT EXISTS cerrado_en timestamp without time zone");
    $conn->exec("ALTER TABLE public.ordenes ADD COLUMN IF NOT EXISTS fecha_cierre timestamp without time zone");
    $conn->exec("ALTER TABLE public.ordenes ADD COLUMN IF NOT EXISTS metodo_pago character varying(50)");

    // Sincronizar secuencia SERIAL de pagos
    $conn->exec("SELECT setval(pg_get_serial_sequence('public.pagos', 'id_pago'), COALESCE((SELECT MAX(id_pago) FROM public.pagos), 0) + 1, false)");

    $data = json_decode(file_get_contents("php://input"), true) ?: $_POST;
    if (!$data) {
        throw new Exception("Datos de pago inválidos.");
    }

    $id_orden       = (isset($data['id_orden']) && intval($data['id_orden']) > 0) ? intval($data['id_orden']) : null;
    $total          = floatval($data['total'] ?? 0);
    $monto_recibido = floatval($data['monto_recibido'] ?? $total);
    $cambio         = max(0, round($monto_recibido - $total, 2));
    $productos      = $data['productos'] ?? [];

    // Normalizar método de pago sin perder Transferencia ni Tarjeta
    $metodo_raw = trim((string)($data['metodo_pago'] ?? ($data['metodo'] ?? 'Efectivo')));
    if (stripos($metodo_raw, 'trans') !== false) {
        $metodo_pago = 'Transferencia';
    } elseif (stripos($metodo_raw, 'tarj') !== false || stripos($metodo_raw, 'cred') !== false || stripos($metodo_raw, 'deb') !== false) {
        $metodo_pago = 'Tarjeta';
    } else {
        $metodo_pago = 'Efectivo';
    }

    // Si es Transferencia o Tarjeta, el monto recibido es exacto y no hay cambio en efectivo
    if ($metodo_pago !== 'Efectivo') {
        $monto_recibido = $total;
        $cambio = 0.00;
    }

    $conn->beginTransaction();

    // 1. Obtener el turno abierto actual
    $stmtTurno = $conn->query("SELECT id_turno FROM public.turnos_caja WHERE LOWER(COALESCE(estado, '')) = 'abierto' ORDER BY id_turno DESC LIMIT 1");
    $id_turno = intval($stmtTurno->fetchColumn() ?: 0);

    if ($id_turno <= 0) {
        throw new Exception("No hay ningún turno de caja abierto. Abre un turno antes de cobrar.");
    }

    // 2. Si es venta rápida directa en caja, crear la orden primero
    if (!$id_orden) {
        if (empty($productos)) {
            throw new Exception("El carrito está vacío.");
        }
        $folio = 'VTA-' . date('YmdHis');
        $stmtNueva = $conn->prepare("
            INSERT INTO public.ordenes (folio, id_usuario, id_turno, subtotal, total, metodo_pago, estado, creado_en)
            VALUES (?, 1, ?, ?, ?, ?, 'ABIERTA', CURRENT_TIMESTAMP)
            RETURNING id_orden
        ");
        $stmtNueva->execute([$folio, $id_turno, round($total / 1.16, 2), $total, $metodo_pago]);
        $id_orden = intval($stmtNueva->fetchColumn());

        $stmtDet = $conn->prepare("
            INSERT INTO public.orden_detalle (id_orden, id_producto, nombre_producto, cantidad, precio_unitario, subtotal, estacion, estado)
            VALUES (?, ?, ?, ?, ?, ?, 'cocina', 'ENTREGADO')
        ");
        foreach ($productos as $prod) {
            $id_p   = intval($prod['id'] ?? ($prod['id_producto'] ?? 0));
            $cant   = intval($prod['cantidad'] ?? 1);
            $precio = floatval($prod['precio'] ?? 0);
            $nombre = $prod['nombre'] ?? 'Producto';
            $stmtDet->execute([$id_orden, $id_p, $nombre, $cant, $precio, round($cant * $precio, 2)]);
        }
    }

    // 3. Ejecutar procedimiento almacenado oficial de pago
    $stmtSpPago = $conn->prepare("CALL public.sp_registrar_pago(?, ?, ?, ?, ?, ?)");
    $stmtSpPago->execute([$id_orden, $id_turno, $metodo_pago, $total, $monto_recibido, $cambio]);

    // 4. Asegurar que tanto ordenes como pagos conserven el metodo_pago y el id_turno exactos
    $stmtFixOrd = $conn->prepare("
        UPDATE public.ordenes
        SET metodo_pago = ?, id_turno = ?, estado = 'PAGADA', cerrado_en = COALESCE(cerrado_en, CURRENT_TIMESTAMP)
        WHERE id_orden = ?
    ");
    $stmtFixOrd->execute([$metodo_pago, $id_turno, $id_orden]);

    $stmtFixPag = $conn->prepare("
        UPDATE public.pagos
        SET metodo_pago = ?, id_turno = ?
        WHERE id_orden = ?
    ");
    $stmtFixPag->execute([$metodo_pago, $id_turno, $id_orden]);

    // 5. Total acumulado del turno
    $stmtFnTotal = $conn->prepare("SELECT public.fn_total_pagos_turno(?)");
    $stmtFnTotal->execute([$id_turno]);
    $totalTurno = floatval($stmtFnTotal->fetchColumn());

    $conn->commit();

    notificarSocketPago('orden_pagada', [
        'id_orden'    => $id_orden,
        'metodo_pago' => $metodo_pago,
        'total_turno' => $totalTurno
    ]);

    echo json_encode([
        'status'      => 'success',
        'id_orden'    => $id_orden,
        'metodo_pago' => $metodo_pago,
        'message'     => "Cobro registrado en {$metodo_pago} con éxito."
    ]);

} catch (Throwable $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    http_response_code(400);
    echo json_encode([
        'status'  => 'error',
        'message' => $e->getMessage()
    ]);
}
?>