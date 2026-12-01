<?php
// api/caja/imprimir_corte.php
header('Content-Type: text/html; charset=utf-8');
date_default_timezone_set('America/Mexico_City');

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

if (!$conn) {
    die("Error crítico: No se pudo conectar a la base de datos.");
}

$fpdf_encontrado = false;
$rutas_fpdf = [
    __DIR__ . '/../../fpdf/fpdf.php',
    __DIR__ . '/../fpdf/fpdf.php',
    __DIR__ . '/fpdf/fpdf.php'
];
foreach ($rutas_fpdf as $ruta) {
    if (file_exists($ruta)) {
        require_once $ruta;
        $fpdf_encontrado = true;
        break;
    }
}
if (!$fpdf_encontrado) {
    die("Error crítico: No se encontró la librería FPDF.");
}

define('MONEDA', '$');

$id_turno = isset($_GET['id_turno']) ? intval($_GET['id_turno']) : 0;
$tipo_corte = isset($_GET['tipo']) ? strtoupper(trim($_GET['tipo'])) : 'X';
$contado_param = isset($_GET['contado']) && $_GET['contado'] !== '' ? floatval($_GET['contado']) : null;

if ($id_turno <= 0) {
    die("Error: ID de turno no válido para la impresión del corte.");
}

function textoPdf($txt) {
    return mb_convert_encoding((string)$txt, 'ISO-8859-1', 'UTF-8');
}

function lineaDivisoria($pdf) {
    $y = $pdf->GetY() + 1.5;
    $pdf->SetDrawColor(120, 120, 120);
    $pdf->Line(5, $y, 75, $y);
    $pdf->Ln(3);
}

try {
    $stmtTurno = $conn->prepare("SELECT * FROM public.turnos_caja WHERE id_turno = ? LIMIT 1");
    $stmtTurno->execute([$id_turno]);
    $turno = $stmtTurno->fetch(PDO::FETCH_ASSOC);

    if (!$turno) {
        die("Error: No se encontró el turno #{$id_turno}.");
    }

    // Obtener nombre del cajero de forma segura
    $cajero = 'Administrador General';
    $idUser = intval($turno['id_usuario'] ?? ($turno['id_empleado'] ?? 0));
    if ($idUser > 0) {
        try {
            $stmtU = $conn->prepare("SELECT nombre FROM public.usuarios WHERE id = ? OR id_usuario = ? LIMIT 1");
            $stmtU->execute([$idUser, $idUser]);
            $nomU = $stmtU->fetchColumn();
            if ($nomU) $cajero = $nomU;
        } catch (Throwable $e) {}
    }

    // Detectar columnas de pagos
    $colsPag = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'pagos'")->fetchAll(PDO::FETCH_COLUMN);
    $colMonto = in_array('monto_pagado', $colsPag) ? 'monto_pagado' : 'monto';
    $colMetodo = in_array('metodo_pago', $colsPag) ? 'metodo_pago' : 'metodo';

    $stmtVentas = $conn->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN UPPER(COALESCE($colMetodo, '')) LIKE '%EFECTIVO%' THEN $colMonto ELSE 0 END), 0) AS efectivo,
            COALESCE(SUM(CASE WHEN UPPER(COALESCE($colMetodo, '')) LIKE '%TRANS%' THEN $colMonto ELSE 0 END), 0) AS transferencia,
            COALESCE(SUM(CASE WHEN UPPER(COALESCE($colMetodo, '')) LIKE '%TARJ%' OR UPPER(COALESCE($colMetodo, '')) LIKE '%CRED%' OR UPPER(COALESCE($colMetodo, '')) LIKE '%DEB%' THEN $colMonto ELSE 0 END), 0) AS tarjeta
        FROM public.pagos
        WHERE id_turno = ?
    ");
    $stmtVentas->execute([$id_turno]);
    $ventas = $stmtVentas->fetch(PDO::FETCH_ASSOC) ?: [];

    $ventasEfectivo      = floatval($ventas['efectivo'] ?? 0);
    $ventasTransferencia = floatval($ventas['transferencia'] ?? 0);
    $ventasTarjeta       = floatval($ventas['tarjeta'] ?? 0);
    $totalVentas         = $ventasEfectivo + $ventasTransferencia + $ventasTarjeta;

    // Entradas y salidas
    $entradas = 0.0;
    $salidas = 0.0;
    try {
        $stmtMovs = $conn->prepare("
            SELECT 
                COALESCE(SUM(CASE WHEN UPPER(tipo) = 'ENTRADA' THEN monto ELSE 0 END), 0) AS entradas,
                COALESCE(SUM(CASE WHEN UPPER(tipo) = 'SALIDA' THEN monto ELSE 0 END), 0) AS salidas
            FROM public.movimientos_caja 
            WHERE id_turno = ?
        ");
        $stmtMovs->execute([$id_turno]);
        $movs = $stmtMovs->fetch(PDO::FETCH_ASSOC) ?: [];
        $entradas = floatval($movs['entradas'] ?? 0);
        $salidas  = floatval($movs['salidas'] ?? 0);
    } catch (Throwable $e) {}

    $fondoInicial     = floatval($turno['monto_inicial'] ?? ($turno['fondo_inicial'] ?? 0));
    $efectivoEsperado = round($fondoInicial + $ventasEfectivo + $entradas - $salidas, 2);

    $estadoTurno = strtolower(trim((string)($turno['estado'] ?? 'abierto')));
    $esCerrado   = ($estadoTurno === 'cerrado' || $tipo_corte === 'Z');

    // Leer el monto contado real solo si el turno ya cerró o si se envió explícitamente
    $contadoBD = null;
    if (isset($turno['efectivo_declarado']) && $turno['efectivo_declarado'] !== null) {
        $contadoBD = floatval($turno['efectivo_declarado']);
    } elseif (isset($turno['monto_final']) && $turno['monto_final'] !== null) {
        $contadoBD = floatval($turno['monto_final']);
    }

    if ($esCerrado && $contadoBD !== null) {
        $montoContado = $contadoBD;
    } elseif ($contado_param !== null) {
        $montoContado = $contado_param;
    } else {
        $montoContado = null;
    }

    $diferencia = ($montoContado !== null) ? round($montoContado - $efectivoEsperado, 2) : null;
    $fechaAp = !empty($turno['fecha_apertura']) ? date('d/m/Y h:i A', strtotime($turno['fecha_apertura'])) : '-';
    $fechaCi = !empty($turno['fecha_cierre']) ? date('d/m/Y h:i A', strtotime($turno['fecha_cierre'])) : '';
    $observaciones = trim((string)($turno['observaciones'] ?? ''));

} catch (Throwable $e) {
    die("Error al generar el corte: " . $e->getMessage());
}

// ==================== GENERACIÓN DEL PDF CORTE X / Z ====================
$pdf = new FPDF('P', 'mm', array(80, 210));
$pdf->SetMargins(5, 6, 5);
$pdf->AddPage();
$pdf->SetAutoPageBreak(true, 6);

// Logo circular si existe
$logos = [
    __DIR__ . '/../../img/logo_sazon.png',
    __DIR__ . '/../../assets/logo_sazon.png',
    __DIR__ . '/../../logo_sazon.png'
];
foreach ($logos as $logoPath) {
    if (file_exists($logoPath)) {
        $pdf->Image($logoPath, 31, 5, 18);
        $pdf->Ln(18);
        break;
    }
}

// Encabezado
$pdf->SetFont('Arial', 'B', 14);
$pdf->Cell(70, 6, textoPdf('SazónTrack'), 0, 1, 'C');

$pdf->SetFont('Arial', 'B', 10);
$pdf->Cell(70, 5, textoPdf('CORTE DE CAJA (' . $tipo_corte . ')'), 0, 1, 'C');

$pdf->SetFont('Arial', '', 7.5);
$pdf->SetTextColor(90, 90, 90);
$pdf->Cell(70, 4, textoPdf($tipo_corte === 'Z' ? 'Cierre Definitivo de Turno' : 'Corte Parcial Informativo'), 0, 1, 'C');
$pdf->SetTextColor(0, 0, 0);
lineaDivisoria($pdf);

// Datos generales
$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(24, 4.2, 'Num. Turno:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(46, 4.2, '#' . $turno['id_turno'], 0, 1, 'R');

$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(24, 4.2, 'Estado:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(46, 4.2, textoPdf(ucfirst($estadoTurno)), 0, 1, 'R');

$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(24, 4.2, 'Apertura:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(46, 4.2, $fechaAp, 0, 1, 'R');

if ($fechaCi !== '') {
    $pdf->SetFont('Arial', 'B', 8);
    $pdf->Cell(24, 4.2, 'Cierre:', 0, 0, 'L');
    $pdf->SetFont('Arial', '', 8);
    $pdf->Cell(46, 4.2, $fechaCi, 0, 1, 'R');
}

$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(20, 4.2, 'Cajero:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(50, 4.2, textoPdf($cajero), 0, 1, 'R');

lineaDivisoria($pdf);

// Desglose de ventas por método de pago
$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(70, 4.5, 'VENTAS POR METODO DE PAGO', 0, 1, 'L');
$pdf->SetFont('Arial', '', 8);

$pdf->Cell(45, 4.2, 'Ventas en Efectivo:', 0, 0, 'L');
$pdf->Cell(25, 4.2, MONEDA . number_format($ventasEfectivo, 2), 0, 1, 'R');

$pdf->Cell(45, 4.2, 'Ventas Transferencia:', 0, 0, 'L');
$pdf->Cell(25, 4.2, MONEDA . number_format($ventasTransferencia, 2), 0, 1, 'R');

if ($ventasTarjeta > 0) {
    $pdf->Cell(45, 4.2, 'Ventas con Tarjeta:', 0, 0, 'L');
    $pdf->Cell(25, 4.2, MONEDA . number_format($ventasTarjeta, 2), 0, 1, 'R');
}

$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(45, 4.8, 'Total Vendido en Turno:', 0, 0, 'L');
$pdf->Cell(25, 4.8, MONEDA . number_format($totalVentas, 2), 0, 1, 'R');

lineaDivisoria($pdf);

// Arqueo de efectivo en cajón
$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(70, 4.5, 'ARQUEO DE EFECTIVO EN CAJA', 0, 1, 'L');
$pdf->SetFont('Arial', '', 8);

$pdf->Cell(45, 4.2, 'Fondo Inicial en Caja:', 0, 0, 'L');
$pdf->Cell(25, 4.2, MONEDA . number_format($fondoInicial, 2), 0, 1, 'R');

$pdf->Cell(45, 4.2, '(+) Ventas en Efectivo:', 0, 0, 'L');
$pdf->Cell(25, 4.2, MONEDA . number_format($ventasEfectivo, 2), 0, 1, 'R');

$pdf->Cell(45, 4.2, '(+) Entradas de Caja:', 0, 0, 'L');
$pdf->Cell(25, 4.2, MONEDA . number_format($entradas, 2), 0, 1, 'R');

$pdf->Cell(45, 4.2, '(-) Salidas de Caja:', 0, 0, 'L');
$pdf->Cell(25, 4.2, MONEDA . number_format($salidas, 2), 0, 1, 'R');

lineaDivisoria($pdf);

$pdf->SetFont('Arial', 'B', 9);
$pdf->Cell(45, 5, 'Efectivo Esperado:', 0, 0, 'L');
$pdf->Cell(25, 5, MONEDA . number_format($efectivoEsperado, 2), 0, 1, 'R');

if ($montoContado !== null) {
    $pdf->SetFont('Arial', '', 8);
    $pdf->Cell(45, 4.5, 'Efectivo Contado (Arqueo):', 0, 0, 'L');
    $pdf->Cell(25, 4.5, MONEDA . number_format($montoContado, 2), 0, 1, 'R');

    $signo = $diferencia > 0 ? '+' : ($diferencia < 0 ? '-' : '');
    $etiquetaDif = abs($diferencia) < 0.005 ? 'Diferencia (Cuadrado):' : ($diferencia > 0 ? 'Diferencia (Sobrante):' : 'Diferencia (Faltante):');

    $pdf->SetFont('Arial', 'B', 9);
    $pdf->Cell(45, 5, $etiquetaDif, 0, 0, 'L');
    $pdf->Cell(25, 5, $signo . MONEDA . number_format(abs($diferencia), 2), 0, 1, 'R');
} else {
    $pdf->SetFont('Arial', 'I', 7.5);
    $pdf->SetTextColor(90, 90, 90);
    $pdf->Cell(70, 4.5, textoPdf('Arqueo físico pendiente (Turno aún abierto)'), 0, 1, 'C');
    $pdf->SetTextColor(0, 0, 0);
}

if ($observaciones !== '') {
    lineaDivisoria($pdf);
    $pdf->SetFont('Arial', 'B', 7.5);
    $pdf->Cell(70, 4, 'Observaciones:', 0, 1, 'L');
    $pdf->SetFont('Arial', '', 7.5);
    $pdf->MultiCell(70, 3.8, textoPdf($observaciones), 0, 'L');
}

lineaDivisoria($pdf);

// Pie de página
$pdf->SetFont('Arial', '', 7.5);
$pdf->Cell(70, 4, textoPdf('Impreso: ' . date('d/m/Y h:i A')), 0, 1, 'C');
$pdf->Cell(70, 4, textoPdf('SazónTrack POS · Control de Caja'), 0, 1, 'C');

$pdf->Output('I', 'corte_' . $tipo_corte . '_turno_' . $id_turno . '.pdf');
?>