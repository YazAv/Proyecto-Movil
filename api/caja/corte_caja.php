<?php
// api/caja/corte_caja.php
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

    $colsTurno = $conn->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'turnos_caja'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $tieneMontoInicial = in_array('monto_inicial', $colsTurno, true);
    $tieneFondoInicial = in_array('fondo_inicial', $colsTurno, true);
    $colFechaAp        = in_array('fecha_apertura', $colsTurno, true) ? 'fecha_apertura' : 'fecha_inicio';
    $colFechaCierre    = in_array('fecha_cierre', $colsTurno, true) ? 'fecha_cierre' : (in_array('cerrado_en', $colsTurno, true) ? 'cerrado_en' : null);
    $tieneIdUsuario    = in_array('id_usuario', $colsTurno, true);
    $tieneMontoFinal   = in_array('monto_final', $colsTurno, true);
    $tieneEfecDecl     = in_array('efectivo_declarado', $colsTurno, true);
    $tieneEfecCalc     = in_array('efectivo_calculado', $colsTurno, true);
    $tieneDiferencia   = in_array('diferencia', $colsTurno, true);
    $tieneObs          = in_array('observaciones', $colsTurno, true);

    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $stmt = $conn->query("
            SELECT *
            FROM public.turnos_caja
            ORDER BY CASE WHEN LOWER(COALESCE(estado, '')) = 'abierto' THEN 0 ELSE 1 END, id_turno DESC
            LIMIT 1
        ");
        $turno = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$turno) {
            echo json_encode(['status' => 'sin_turno', 'turno_abierto' => false]);
            exit;
        }

        $fondo = floatval($turno['monto_inicial'] ?? ($turno['fondo_inicial'] ?? 0));
        echo json_encode([
            'status'        => 'success',
            'turno_abierto' => strtolower(trim((string)($turno['estado'] ?? ''))) === 'abierto',
            'fondo_inicial' => $fondo,
            'turno'         => $turno
        ]);
        exit;
    }

    $data   = json_decode(file_get_contents("php://input"), true) ?: $_POST;
    $accion = strtolower(trim((string)($data['accion'] ?? '')));

    if ($accion === 'abrir') {
        $stmtCheck = $conn->query("SELECT id_turno FROM public.turnos_caja WHERE LOWER(COALESCE(estado, '')) = 'abierto' LIMIT 1");
        if ($stmtCheck->fetchColumn()) {
            throw new Exception("Ya existe un turno abierto. Ciérralo antes de abrir uno nuevo.");
        }

        $fondo = floatval($data['monto_inicial'] ?? ($data['fondo_inicial'] ?? ($data['fondo'] ?? 0)));
        if ($fondo < 0) {
            throw new Exception("El fondo inicial no puede ser negativo.");
        }

        $idUsuario = intval($data['id_usuario'] ?? 1);

        $campos = [];
        $valores = [];

        if ($tieneIdUsuario) {
            $campos[] = 'id_usuario';
            $valores[] = $idUsuario;
        }
        if ($tieneMontoInicial) {
            $campos[] = 'monto_inicial';
            $valores[] = $fondo;
        }
        if ($tieneFondoInicial) {
            $campos[] = 'fondo_inicial';
            $valores[] = $fondo;
        }

        $campos[] = 'estado';
        $valores[] = 'abierto';

        $placeholders = implode(', ', array_fill(0, count($campos), '?'));
        $sqlIns = "
            INSERT INTO public.turnos_caja (" . implode(', ', $campos) . ", {$colFechaAp})
            VALUES ({$placeholders}, CURRENT_TIMESTAMP)
            RETURNING id_turno
        ";
        $stmtIns = $conn->prepare($sqlIns);
        $stmtIns->execute($valores);
        $idTurno = $stmtIns->fetchColumn();

        echo json_encode([
            'status'        => 'success',
            'message'       => 'Turno abierto con fondo inicial de $' . number_format($fondo, 2),
            'id_turno'      => intval($idTurno),
            'fondo_inicial' => $fondo
        ]);
        exit;
    }

    if ($accion === 'cerrar') {
        $idTurno = intval($data['id_turno'] ?? 0);
        if ($idTurno <= 0) {
            throw new Exception("ID de turno no válido.");
        }

        $contado       = floatval($data['efectivo_declarado'] ?? ($data['monto_final'] ?? 0));
        $diferencia    = floatval($data['diferencia'] ?? 0);
        $observaciones = trim((string)($data['observaciones'] ?? ''));
        $esperado      = round($contado - $diferencia, 2);

        $sets = ["estado = 'cerrado'"];
        $params = [];

        if ($colFechaCierre) {
            $sets[] = "{$colFechaCierre} = CURRENT_TIMESTAMP";
        }
        if ($tieneMontoFinal) {
            $sets[] = "monto_final = ?";
            $params[] = $contado;
        }
        if ($tieneEfecDecl) {
            $sets[] = "efectivo_declarado = ?";
            $params[] = $contado;
        }
        if ($tieneEfecCalc) {
            $sets[] = "efectivo_calculado = ?";
            $params[] = $esperado;
        }
        if ($tieneDiferencia) {
            $sets[] = "diferencia = ?";
            $params[] = $diferencia;
        }
        if ($tieneObs) {
            $sets[] = "observaciones = ?";
            $params[] = $observaciones;
        }

        $params[] = $idTurno;
        $sqlUpd = "UPDATE public.turnos_caja SET " . implode(', ', $sets) . " WHERE id_turno = ?";
        $stmtUpd = $conn->prepare($sqlUpd);
        $stmtUpd->execute($params);

        echo json_encode([
            'status'   => 'success',
            'message'  => 'Turno cerrado correctamente.',
            'id_turno' => $idTurno
        ]);
        exit;
    }

    throw new Exception("Acción no válida.");
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
?>