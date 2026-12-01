<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', 0);

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;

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
    $data = json_decode(file_get_contents("php://input"), true) ?: $_POST;
    $id_orden     = intval($data['id_orden'] ?? ($data['orden_id'] ?? 0));
    $id_detalle   = intval($data['id_detalle'] ?? 0);
    $estacion     = strtolower(trim($data['estacion'] ?? 'todas'));
    $nuevo_estado = strtoupper(trim($data['estado'] ?? 'LISTO'));

    if ($id_detalle <= 0 && $id_orden <= 0) {
        throw new Exception("Se requiere id_detalle o id_orden.");
    }

    $tblReceta = 'recetas';
    $chkTbl = $conn->query("SELECT to_regclass('public.recetas')")->fetchColumn();
    if (!$chkTbl) {
        $chkProdRec = $conn->query("SELECT to_regclass('public.producto_recetas')")->fetchColumn();
        if ($chkProdRec) $tblReceta = 'producto_recetas';
    }

    $colsRec = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = " . $conn->quote($tblReceta))->fetchAll(PDO::FETCH_COLUMN);
    $colIns  = in_array('id_insumo', $colsRec) ? 'id_insumo' : 'insumo_id';
    $colCant = in_array('cantidad_necesaria', $colsRec) ? 'cantidad_necesaria' : 'cantidad';
    $colProd = in_array('id_producto', $colsRec) ? 'id_producto' : 'producto_id';

    $conn->beginTransaction();

    if (in_array($nuevo_estado, ['LISTO', 'ENTREGADO'])) {
        if ($id_detalle > 0) {
            $stmtItems = $conn->prepare("
                SELECT id_detalle, id_producto, cantidad, UPPER(COALESCE(estado, 'PENDIENTE')) AS estado_previo
                FROM public.orden_detalle
                WHERE id_detalle = ?
            ");
            $stmtItems->execute([$id_detalle]);
        } else {
            $sql = "
                SELECT id_detalle, id_producto, cantidad, UPPER(COALESCE(estado, 'PENDIENTE')) AS estado_previo
                FROM public.orden_detalle
                WHERE id_orden = ?
                  AND UPPER(COALESCE(estado, 'PENDIENTE')) NOT IN ('LISTO', 'ENTREGADO', 'CANCELADO')
            ";
            $params = [$id_orden];
            if ($estacion === 'cocina' || $estacion === 'barra') {
                $sql .= " AND LOWER(COALESCE(estacion, 'cocina')) = ?";
                $params[] = $estacion;
            }
            $stmtItems = $conn->prepare($sql);
            $stmtItems->execute($params);
        }

        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $stmtReceta = $conn->prepare("SELECT $colIns AS insumo_id, $colCant AS cant FROM public.$tblReceta WHERE $colProd = ?");
        $stmtDesc   = $conn->prepare("UPDATE public.insumos SET stock_actual = GREATEST(0, COALESCE(stock_actual, 0) - ?) WHERE id_insumo = ?");

        foreach ($items as $item) {
            if (in_array($item['estado_previo'], ['LISTO', 'ENTREGADO'])) continue;

            $stmtReceta->execute([$item['id_producto']]);
            foreach ($stmtReceta->fetchAll(PDO::FETCH_ASSOC) as $ing) {
                $descuento = floatval($ing['cant']) * floatval($item['cantidad']);
                if ($descuento > 0) {
                    $stmtDesc->execute([$descuento, $ing['insumo_id']]);
                }
            }
        }
    }

    if ($id_detalle > 0) {
        $stmtUpd = $conn->prepare("UPDATE public.orden_detalle SET estado = ? WHERE id_detalle = ?");
        $stmtUpd->execute([$nuevo_estado, $id_detalle]);
    } else {
        $sqlUpd = "
            UPDATE public.orden_detalle
            SET estado = ?
            WHERE id_orden = ?
              AND UPPER(COALESCE(estado, 'PENDIENTE')) NOT IN ('LISTO', 'ENTREGADO', 'CANCELADO')
        ";
        $paramsUpd = [$nuevo_estado, $id_orden];
        if ($estacion === 'cocina' || $estacion === 'barra') {
            $sqlUpd .= " AND LOWER(COALESCE(estacion, 'cocina')) = ?";
            $paramsUpd[] = $estacion;
        }
        $stmtUpd = $conn->prepare($sqlUpd);
        $stmtUpd->execute($paramsUpd);
    }

    $conn->commit();
    echo json_encode(['status' => 'success', 'ok' => true, 'message' => 'Estado e inventario actualizados.'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
?>