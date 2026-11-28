<?php
date_default_timezone_set('America/Costa_Rica');

require_once __DIR__ . '/conexion.php';

$idPersona = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$idPersona || $idPersona < 1) {
    http_response_code(400);
    exit('Identificador de persona inválido.');
}

$rutaAutoload = __DIR__ . '/vendor/autoload.php';
if (!is_file($rutaAutoload)) {
    http_response_code(500);
    exit('No se encontró vendor/autoload.php. Verifique que Dompdf esté instalado mediante Composer.');
}
require_once $rutaAutoload;

if (!class_exists(\Dompdf\Dompdf::class)) {
    http_response_code(500);
    exit('Dompdf no está instalado. Ejecute composer require dompdf/dompdf en el proyecto.');
}

function escaparPdf($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fechaPdf(?string $fecha): string {
    if (!$fecha || trim($fecha) === '') return 'No registrada';
    try {
        return (new DateTimeImmutable($fecha, new DateTimeZone('America/Costa_Rica')))->format('d/m/Y');
    } catch (Throwable $e) {
        return 'No registrada';
    }
}

function antiguedadPdf(?string $fechaIngreso, DateTimeImmutable $fechaCorte): string {
    if (!$fechaIngreso || trim($fechaIngreso) === '') return 'No registrada';
    try {
        $ingreso = new DateTimeImmutable($fechaIngreso, new DateTimeZone('America/Costa_Rica'));
        if ($ingreso > $fechaCorte) return 'Fecha de ingreso futura';
        $diferencia = $ingreso->diff($fechaCorte);
        return $diferencia->y . ' años, ' . $diferencia->m . ' meses y ' . $diferencia->d . ' días';
    } catch (Throwable $e) {
        return 'No registrada';
    }
}

try {
    $sqlPersona = "
        SELECT
            p.id_Persona,
            p.Identificacion,
            p.Nombre,
            p.Nac_a,
            p.Nac_b,
            p.Nac_c,
            p.Correo_NovaComp,
            p.Fecha_Ingreso,
            i.item_name AS Nacionalidad
        FROM dbo.Datos_Personales p
        LEFT JOIN dbo.Item i
            ON i.cod_service = p.Nac_a
            AND i.cod_category = p.Nac_b
            AND i.cod_item = p.Nac_c
        WHERE p.id_Persona = :id
    ";
    $stmtPersona = $conexion->prepare($sqlPersona);
    $stmtPersona->execute([':id' => $idPersona]);
    $persona = $stmtPersona->fetch(PDO::FETCH_ASSOC);

    if (!$persona) {
        http_response_code(404);
        exit('No se encontró la persona solicitada.');
    }

    $stmtCursos = $conexion->prepare("
        SELECT i.item_name
        FROM dbo.Cursos_Persona cp
        INNER JOIN dbo.Item i
            ON i.cod_service = cp.cod_service
            AND i.cod_category = cp.cod_category
            AND i.cod_item = cp.cod_item
        WHERE cp.Id_Persona = :id
        ORDER BY i.item_name ASC
    ");
    $stmtCursos->execute([':id' => $idPersona]);
    $cursos = $stmtCursos->fetchAll(PDO::FETCH_COLUMN);

    $stmtCertificaciones = $conexion->prepare("
        SELECT i.item_name
        FROM dbo.Certificaciones_Persona cp
        INNER JOIN dbo.Item i
            ON i.cod_service = cp.cod_service
            AND i.cod_category = cp.cod_category
            AND i.cod_item = cp.cod_item
        WHERE cp.Id_Persona = :id
        ORDER BY i.item_name ASC
    ");
    $stmtCertificaciones->execute([':id' => $idPersona]);
    $certificaciones = $stmtCertificaciones->fetchAll(PDO::FETCH_COLUMN);

} catch (Throwable $e) {
    http_response_code(500);
    exit('No fue posible generar el reporte. Verifique la conexión y las tablas relacionadas.');
}

$ahora = new DateTimeImmutable('now', new DateTimeZone('America/Costa_Rica'));
$nombre = trim((string)($persona['Nombre'] ?? 'Persona'));
$nombreArchivo = 'Reporte_Persona_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $nombre) . '.pdf';

$listaHtml = static function(array $elementos): string {
    if (!$elementos) return '<p class="vacio">No hay registros asociados.</p>';
    $html = '<ul>';
    foreach ($elementos as $elemento) {
        $html .= '<li>' . escaparPdf($elemento) . '</li>';
    }
    return $html . '</ul>';
};

$html = '
<!doctype html>
<html lang="es">
<head>
<meta charset="UTF-8">
<style>
    @page { margin: 38px 42px 48px; }
    body { font-family: DejaVu Sans, sans-serif; color: #1f2937; font-size: 10px; }
    .encabezado { border-bottom: 3px solid #005eff; padding-bottom: 13px; margin-bottom: 22px; }
    .marca { color: #005eff; font-size: 10px; font-weight: bold; letter-spacing: 2px; }
    h1 { margin: 6px 0 3px; color: #172033; font-size: 21px; }
    .subtitulo { color: #64748b; font-size: 9px; }
    h2 { font-size: 12px; color: #172033; background: #f3f4f6; padding: 8px 10px; margin: 18px 0 8px; border-left: 3px solid #005eff; }
    table { width: 100%; border-collapse: collapse; }
    td { border: 1px solid #e5e7eb; padding: 9px 10px; vertical-align: top; }
    td.etiqueta { width: 27%; background: #f9fafb; color: #64748b; font-weight: bold; }
    td.valor { color: #111827; }
    ul { margin: 5px 0 10px; padding-left: 20px; }
    li { margin: 0 0 7px; }
    .vacio { color: #64748b; font-style: italic; margin: 8px 0; }
    .pie { position: fixed; bottom: -25px; left: 0; right: 0; border-top: 1px solid #e5e7eb; padding-top: 7px; color: #64748b; font-size: 8px; }
    .pie .derecha { float: right; }
</style>
</head>
<body>
    <div class="encabezado">
        <div class="marca">NOVACOMP</div>
        <h1>Reporte de información personal</h1>
        <div class="subtitulo">Ficha individual de colaborador</div>
    </div>

    <h2>1. Información de la persona</h2>
    <table>
        <tr><td class="etiqueta">Nombre completo</td><td class="valor">' . escaparPdf($persona['Nombre'] ?? '') . '</td></tr>
        <tr><td class="etiqueta">Identificación</td><td class="valor">' . escaparPdf($persona['Identificacion'] ?? '') . '</td></tr>
        <tr><td class="etiqueta">Nacionalidad</td><td class="valor">' . escaparPdf($persona['Nacionalidad'] ?? 'No registrada') . '</td></tr>
        <tr><td class="etiqueta">Correo NovaComp</td><td class="valor">' . escaparPdf($persona['Correo_NovaComp'] ?: 'No registrado') . '</td></tr>
        <tr><td class="etiqueta">Fecha de ingreso</td><td class="valor">' . escaparPdf(fechaPdf($persona['Fecha_Ingreso'] ?? null)) . '</td></tr>
        <tr><td class="etiqueta">Antigüedad</td><td class="valor">' . escaparPdf(antiguedadPdf($persona['Fecha_Ingreso'] ?? null, $ahora)) . '</td></tr>
    </table>

    <h2>2. Cursos completados</h2>
    ' . $listaHtml($cursos) . '

    <h2>3. Certificaciones</h2>
    ' . $listaHtml($certificaciones) . '

    <div class="pie">
        Documento generado el ' . escaparPdf($ahora->format('d/m/Y H:i')) . ' (hora de Costa Rica)
        <span class="derecha">NovaComp | Gestión de Contratos</span>
    </div>
</body>
</html>';

$options = new \Dompdf\Options();
$options->set('defaultFont', 'DejaVu Sans');
$options->set('isRemoteEnabled', false);
$options->set('isHtml5ParserEnabled', true);

$dompdf = new \Dompdf\Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();
$dompdf->stream($nombreArchivo, ['Attachment' => true]);
exit;
?>
