<?php
// api/caja/movimientos.php
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('America/Mexico_City');
error_reporting(E_ALL);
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
    if (!$conn) {
        throw new Exception("No se pudo conectar a la base de datos.");
    }

    $conn->exec("
        CREATE TABLE IF NOT EXISTS public.movimientos_caja (
            id_movimiento SERIAL PRIMARY KEY,
            id_turno INTEGER NOT NULL,
            id_usuario INTEGER DEFAULT 1,
            tipo VARCHAR(20) NOT NULL,
            monto NUMERIC(10,2) NOT NULL,
            concepto VARCHAR(255) NOT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");

    $colsMov = $conn->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'movimientos_caja'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $colFechaMov = 'creado_en';
    foreach (['creado_en', 'fecha_creacion', 'fecha_movimiento', 'fecha'] as $cand) {
        if (in_array($cand, $colsMov, true)) {
            $colFechaMov = $cand;
            break;
        }
    }

    $method = $_SERVER['REQUEST_METHOD'];

    $stmtTurno = $conn->query("
        SELECT *
        FROM public.turnos_caja
        WHERE LOWER(COALESCE(estado, '')) = 'abierto'
        ORDER BY id_turno DESC
        LIMIT 1
    ");
    $turno = $stmtTurno->fetch(PDO::FETCH_ASSOC);

    if ($method === 'GET') {
        if (!$turno) {
            echo json_encode([
                'status'            => 'sin_turno',
                'turno_abierto'     => false,
                'fondo_inicial'     => 0,
                'efectivo_esperado' => 0,
                'movimientos'       => []
            ]);
            exit;
        }

        $id_turno = intval($turno['id_turno']);
        $fechaApertura = $turno['fecha_apertura'] ?? ($turno['fecha_inicio'] ?? null);

        $mIni = isset($turno['monto_inicial']) ? floatval($turno['monto_inicial']) : 0.0;
        $fIni = isset($turno['fondo_inicial']) ? floatval($turno['fondo_inicial']) : 0.0;
        $fondo_inicial = ($mIni > 0) ? $mIni : $fIni;

        $colsPag = $conn->query("
            SELECT column_name
            FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = 'pagos'
        ")->fetchAll(PDO::FETCH_COLUMN);

        $colMonto  = in_array('monto_pagado', $colsPag, true) ? 'monto_pagado' : 'monto';
        $colMetodo = in_array('metodo_pago', $colsPag, true) ? 'metodo_pago' : 'metodo';
        $tieneIdTurnoPag = in_array('id_turno', $colsPag, true);
        $tieneIdOrdenPag = in_array('id_orden', $colsPag, true);

        $ventas_efectivo = 0.0;
        $ventas_transferencia = 0.0;
        $ventas_tarjeta = 0.0;
        $ordenesCubiertas = [];

        // 1. Pagos ligados al turno actual o realizados desde la apertura del turno
        if ($tieneIdTurnoPag) {
            $sqlPag = "
                SELECT " . ($tieneIdOrdenPag ? "id_orden," : "NULL::int AS id_orden,") . "
                       UPPER(TRIM(COALESCE($colMetodo, 'EFECTIVO'))) AS metodo_norm,
                       COALESCE($colMonto, 0)::numeric(10,2) AS importe
                FROM public.pagos
                WHERE id_turno = ?
            ";
            $paramsPag = [$id_turno];
            if ($fechaApertura) {
                $colFechaPag = null;
                foreach (['creado_en', 'fecha_pago', 'fecha_creacion', 'fecha'] as $cand) {
                    if (in_array($cand, $colsPag, true)) {
                        $colFechaPag = $cand;
                        break;
                    }
                }
                if ($colFechaPag) {
                    $sqlPag .= " OR ($colFechaPag >= ? AND id_turno IS NULL)";
                    $paramsPag[] = $fechaApertura;
                }
            }
            $stmtPag = $conn->prepare($sqlPag);
            $stmtPag->execute($paramsPag);
            foreach ($stmtPag->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $imp = floatval($row['importe'] ?? 0);
                $met = strtoupper((string)($row['metodo_norm'] ?? 'EFECTIVO'));
                if (!empty($row['id_orden'])) {
                    $ordenesCubiertas[intval($row['id_orden'])] = true;
                }
                if (strpos($met, 'TRANS') !== false) {
                    $ventas_transferencia += $imp;
                } elseif (strpos($met, 'TARJ') !== false || strpos($met, 'CRED') !== false || strpos($met, 'DEB') !== false) {
                    $ventas_tarjeta += $imp;
                } else {
                    $ventas_efectivo += $imp;
                }
            }
        }

        // 2. Completar con órdenes PAGADAS desde la apertura del turno que no estén ya sumadas en pagos
        if ($fechaApertura) {
            $colsOrd = $conn->query("
                SELECT column_name
                FROM information_schema.columns
                WHERE table_schema = 'public' AND table_name = 'ordenes'
            ")->fetchAll(PDO::FETCH_COLUMN);
            $tieneMetodoOrd = in_array('metodo_pago', $colsOrd, true);
            $colFechaOrd = in_array('cerrado_en', $colsOrd, true) ? 'COALESCE(cerrado_en, creado_en)' : 'creado_en';
            $selMetOrd = $tieneMetodoOrd ? "UPPER(TRIM(COALESCE(metodo_pago, 'EFECTIVO')))" : "'EFECTIVO'";

            $stmtOrd = $conn->prepare("
                SELECT id_orden,
                       {$selMetOrd} AS metodo_norm,
                       COALESCE(total, 0)::numeric(10,2) AS importe
                FROM public.ordenes
                WHERE UPPER(TRIM(COALESCE(estado, ''))) IN ('PAGADA', 'PAGADO', 'COBRADA', 'CERRADA')
                  AND {$colFechaOrd} >= ?
            ");
            $stmtOrd->execute([$fechaApertura]);
            foreach ($stmtOrd->fetchAll(PDO::FETCH_ASSOC) as $ord) {
                $idOrd = intval($ord['id_orden'] ?? 0);
                if ($idOrd > 0 && isset($ordenesCubiertas[$idOrd])) {
                    continue;
                }
                $imp = floatval($ord['importe'] ?? 0);
                $met = strtoupper((string)($ord['metodo_norm'] ?? 'EFECTIVO'));
                if (strpos($met, 'TRANS') !== false) {
                    $ventas_transferencia += $imp;
                } elseif (strpos($met, 'TARJ') !== false || strpos($met, 'CRED') !== false || strpos($met, 'DEB') !== false) {
                    $ventas_tarjeta += $imp;
                } else {
                    $ventas_efectivo += $imp;
                }
            }
        }

        $stmtMovs = $conn->prepare("
            SELECT
                id_movimiento,
                tipo,
                monto,
                concepto,
                TO_CHAR($colFechaMov, 'DD/MM HH12:MI AM') AS fecha_hora
            FROM public.movimientos_caja
            WHERE id_turno = ?
            ORDER BY id_movimiento DESC
        ");
        $stmtMovs->execute([$id_turno]);
        $movimientos = $stmtMovs->fetchAll(PDO::FETCH_ASSOC);

        $entradas = 0.0;
        $salidas  = 0.0;
        foreach ($movimientos as $m) {
            if (strtoupper($m['tipo']) === 'ENTRADA') $entradas += floatval($m['monto']);
            if (strtoupper($m['tipo']) === 'SALIDA')  $salidas  += floatval($m['monto']);
        }

        $efectivo_esperado = round($fondo_inicial + $ventas_efectivo + $entradas - $salidas, 2);

        echo json_encode([
            'status'               => 'success',
            'turno_abierto'        => true,
            'turno'                => $turno,
            'fondo_inicial'        => $fondo_inicial,
            'ventas_efectivo'      => round($ventas_efectivo, 2),
            'ventas_transferencia' => round($ventas_transferencia, 2),
            'ventas_tarjeta'       => round($ventas_tarjeta, 2),
            'entradas'             => round($entradas, 2),
            'salidas'              => round($salidas, 2),
            'efectivo_esperado'    => $efectivo_esperado,
            'movimientos'          => $movimientos
        ]);
        exit;
    }

    if ($method === 'POST') {
        if (!$turno) {
            throw new Exception("Debes abrir un turno de caja antes de registrar un retiro o ingreso.");
        }

        $data     = json_decode(file_get_contents("php://input"), true) ?: $_POST;
        $tipo_raw = strtoupper(trim($data['tipo'] ?? 'SALIDA'));
        $monto    = floatval($data['monto'] ?? 0);
        $concepto = trim($data['concepto'] ?? '');
        $id_user  = intval($data['id_usuario'] ?? 1);

        if ($monto <= 0) throw new Exception("Ingresa un monto válido mayor a $0.00.");
        if ($concepto === '') throw new Exception("Escribe el motivo o concepto del retiro/entrada.");

        $tipo = (strpos($tipo_raw, 'ENTRADA') !== false) ? 'ENTRADA' : 'SALIDA';

        $stmtIns = $conn->prepare("
            INSERT INTO public.movimientos_caja (id_turno, id_usuario, tipo, monto, concepto)
            VALUES (?, ?, ?, ?, ?)
            RETURNING id_movimiento
        ");
        $stmtIns->execute([$turno['id_turno'], $id_user, $tipo, $monto, $concepto]);
        $idMov = $stmtIns->fetchColumn();

        echo json_encode([
            'status'        => 'success',
            'id_movimiento' => intval($idMov),
            'message'       => ($tipo === 'SALIDA' ? 'Retiro' : 'Entrada') . ' de $' . number_format($monto, 2) . ' registrado correctamente.'
        ]);
        exit;
    }
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
?>