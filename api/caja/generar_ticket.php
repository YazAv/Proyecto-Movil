<?php
// api/caja/generar_ticket.php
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

$id_orden = isset($_GET['id_orden']) ? intval($_GET['id_orden']) : (isset($_GET['id']) ? intval($_GET['id']) : 0);
if ($id_orden <= 0) {
    die("Error: Número de orden no válido.");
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
    // 1. Obtener datos de la orden
    $stmtOrden = $conn->prepare("SELECT * FROM public.ordenes WHERE id_orden = ? LIMIT 1");
    $stmtOrden->execute([$id_orden]);
    $orden = $stmtOrden->fetch(PDO::FETCH_ASSOC);

    if (!$orden) {
        die("Error: No se encontró la orden #{$id_orden}.");
    }

    // 2. Obtener pago asociado (si existe)
    $pago = null;
    try {
        $stmtPago = $conn->prepare("SELECT * FROM public.pagos WHERE id_orden = ? ORDER BY id_pago DESC LIMIT 1");
        $stmtPago->execute([$id_orden]);
        $pago = $stmtPago->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}

    // 3. Cajero / Atendió
    $cajero = 'Administrador General';
    $idUser = intval($pago['id_usuario'] ?? ($orden['id_usuario'] ?? ($orden['id_empleado'] ?? 0)));
    if ($idUser > 0) {
        try {
            $stmtU = $conn->prepare("SELECT nombre FROM public.usuarios WHERE id = ? OR id_usuario = ? LIMIT 1");
            $stmtU->execute([$idUser, $idUser]);
            $nomU = $stmtU->fetchColumn();
            if ($nomU) $cajero = $nomU;
        } catch (Throwable $e) {}
    }

    // 4. Mesa o Mostrador
    $servicioTxt = 'Mostrador / Para llevar';
    $idMesa = intval($orden['id_mesa'] ?? 0);
    if ($idMesa > 0) {
        try {
            $stmtM = $conn->prepare("SELECT COALESCE(numero::text, numero_mesa::text, id_mesa::text) FROM public.mesas WHERE id_mesa = ? LIMIT 1");
            $stmtM->execute([$idMesa]);
            $numMesa = $stmtM->fetchColumn();
            $servicioTxt = 'Mesa #' . ($numMesa ?: $idMesa);
        } catch (Throwable $e) {
            $servicioTxt = 'Mesa #' . $idMesa;
        }
    }

    // 5. Detalle de platillos
    $stmtDet = $conn->prepare("
        SELECT nombre_producto, cantidad, precio_unitario, notas
        FROM public.orden_detalle
        WHERE id_orden = ? AND UPPER(COALESCE(estado, 'ACTIVO')) <> 'CANCELADO'
        ORDER BY id_detalle ASC
    ");
    $stmtDet->execute([$id_orden]);
    $items = $stmtDet->fetchAll(PDO::FETCH_ASSOC);

    $folio       = $orden['folio'] ?? ('VTA-' . str_pad($id_orden, 5, '0', STR_PAD_LEFT));
    $fechaRaw    = $pago['fecha_pago'] ?? ($orden['fecha_cierre'] ?? ($orden['fecha_creacion'] ?? ($orden['creado_en'] ?? 'now')));
    $fechaStr    = date('d/m/Y', strtotime($fechaRaw));
    $horaStr     = date('h:i A', strtotime($fechaRaw));
    $metodoPago  = ucfirst(strtolower(trim((string)($pago['metodo_pago'] ?? ($orden['metodo_pago'] ?? 'Efectivo')))));

    $totalOrden  = floatval($orden['total'] ?? 0);
    $descuento   = floatval($orden['descuento'] ?? 0);
    $propina     = floatval($orden['propina'] ?? ($pago['propina'] ?? 0));
    $montoPagado = floatval($pago['monto_pagado'] ?? ($pago['monto_recibido'] ?? $totalOrden));
    $cambio      = floatval($pago['cambio'] ?? max(0, $montoPagado - ($totalOrden + $propina)));

    // Desglose IVA incluido (16% México)
    $baseSinIva  = round($totalOrden / 1.16, 2);
    $ivaIncluido = round($totalOrden - $baseSinIva, 2);

} catch (Throwable $e) {
    die("Error al generar ticket: " . $e->getMessage());
}

// Calcular alto dinámico para que salga siempre en UNA sola hoja
$altoEstimado = 135 + (count($items) * 10);
if ($altoEstimado < 165) $altoEstimado = 165;

$pdf = new FPDF('P', 'mm', array(80, $altoEstimado));
$pdf->SetMargins(5, 6, 5);
$pdf->AddPage();
$pdf->SetAutoPageBreak(false);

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

// Cabecera centrada
$pdf->SetFont('Arial', 'B', 14);
$pdf->Cell(70, 6, textoPdf('SazónTrack'), 0, 1, 'C');

$pdf->SetFont('Arial', '', 7.5);
$pdf->SetTextColor(90, 90, 90);
$pdf->Cell(70, 3.8, textoPdf('CONTROL & PUNTO DE VENTA'), 0, 1, 'C');
$pdf->Cell(70, 3.8, textoPdf('Comprobante de Consumo'), 0, 1, 'C');
$pdf->SetTextColor(0, 0, 0);
lineaDivisoria($pdf);

// Metadatos del ticket
$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(22, 4.2, 'Num. Ticket:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(48, 4.2, textoPdf($folio), 0, 1, 'R');

$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(22, 4.2, 'Fecha / Hora:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(48, 4.2, $fechaStr . '  ' . $horaStr, 0, 1, 'R');

$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(22, 4.2, 'Servicio:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(48, 4.2, textoPdf($servicioTxt), 0, 1, 'R');

$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(22, 4.2, 'Atendio:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(48, 4.2, textoPdf($cajero), 0, 1, 'R');

$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(24, 4.2, 'Metodo Pago:', 0, 0, 'L');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(46, 4.2, textoPdf($metodoPago), 0, 1, 'R');

lineaDivisoria($pdf);

// Encabezado de tabla (suma exacta = 70mm)
$pdf->SetFont('Arial', 'B', 7.5);
$pdf->Cell(9, 4.5, 'Cant', 0, 0, 'L');
$pdf->Cell(33, 4.5, textoPdf('Descripción'), 0, 0, 'L');
$pdf->Cell(14, 4.5, 'P.U.', 0, 0, 'R');
$pdf->Cell(14, 4.5, 'Importe', 0, 1, 'R');
lineaDivisoria($pdf);

$totalArticulos = 0;
$pdf->SetFont('Arial', '', 7.5);

foreach ($items as $it) {
    $cant = intval($it['cantidad']);
    $pu   = floatval($it['precio_unitario']);
    $imp  = $cant * $pu;
    $totalArticulos += $cant;

    $nombreProd = textoPdf($it['nombre_producto']);
    $xIni = $pdf->GetX();
    $yIni = $pdf->GetY();

    $pdf->Cell(9, 4, $cant, 0, 0, 'L');
    $pdf->MultiCell(33, 4, $nombreProd, 0, 'L');
    $yFin = $pdf->GetY();

    $pdf->SetXY($xIni + 42, $yIni);
    $pdf->Cell(14, 4, MONEDA . number_format($pu, 2), 0, 0, 'R');
    $pdf->Cell(14, 4, MONEDA . number_format($imp, 2), 0, 1, 'R');

    $pdf->SetY($yFin);
    if (!empty($it['notas'])) {
        $pdf->SetX($xIni + 9);
        $pdf->SetFont('Arial', 'I', 6.8);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->MultiCell(61, 3.3, textoPdf('* ' . $it['notas']), 0, 'L');
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Arial', '', 7.5);
    }
    $pdf->Ln(0.8);
}

lineaDivisoria($pdf);

// Totales y desglose
$pdf->SetFont('Arial', '', 7.5);
$pdf->Cell(45, 4, textoPdf('Número de artículos:'), 0, 0, 'L');
$pdf->Cell(25, 4, $totalArticulos, 0, 1, 'R');

$pdf->Cell(45, 4, 'Subtotal (sin IVA):', 0, 0, 'L');
$pdf->Cell(25, 4, MONEDA . number_format($baseSinIva, 2), 0, 1, 'R');

$pdf->Cell(45, 4, 'IVA (16% incluido):', 0, 0, 'L');
$pdf->Cell(25, 4, MONEDA . number_format($ivaIncluido, 2), 0, 1, 'R');

if ($descuento > 0) {
    $pdf->Cell(45, 4, 'Descuento aplicado:', 0, 0, 'L');
    $pdf->Cell(25, 4, '-' . MONEDA . number_format($descuento, 2), 0, 1, 'R');
}

if ($propina > 0) {
    $pdf->Cell(45, 4, 'Propina:', 0, 0, 'L');
    $pdf->Cell(25, 4, MONEDA . number_format($propina, 2), 0, 1, 'R');
}

$totalFinal = $totalOrden + $propina;
$pdf->Ln(1);
$pdf->SetFont('Arial', 'B', 10.5);
$pdf->Cell(35, 5.5, 'TOTAL:', 0, 0, 'L');
$pdf->Cell(35, 5.5, MONEDA . number_format($totalFinal, 2), 0, 1, 'R');

if (stripos($metodoPago, 'efectivo') !== false && $montoPagado > 0) {
    $pdf->SetFont('Arial', '', 7.8);
    $pdf->Cell(45, 4, 'Efectivo recibido:', 0, 0, 'L');
    $pdf->Cell(25, 4, MONEDA . number_format($montoPagado, 2), 0, 1, 'R');

    $pdf->SetFont('Arial', 'B', 8);
    $pdf->Cell(45, 4.2, 'Cambio:', 0, 0, 'L');
    $pdf->Cell(25, 4.2, MONEDA . number_format($cambio, 2), 0, 1, 'R');
}

lineaDivisoria($pdf);

// Pie de ticket
$pdf->SetFont('Arial', 'B', 8);
$pdf->Cell(70, 4.5, textoPdf('¡GRACIAS POR SU PREFERENCIA!'), 0, 1, 'C');
$pdf->SetFont('Arial', '', 7.2);
$pdf->SetTextColor(90, 90, 90);
$pdf->Cell(70, 3.8, textoPdf('Conserve su ticket · Vuelva pronto'), 0, 1, 'C');
$pdf->Cell(70, 3.8, textoPdf('SazónTrack POS'), 0, 1, 'C');

$pdf->Output('I', 'ticket_' . $folio . '.pdf');
?>