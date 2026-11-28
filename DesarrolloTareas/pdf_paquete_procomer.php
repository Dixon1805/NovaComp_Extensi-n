
<?php

date_default_timezone_set('America/Costa_Rica');

require_once 'conexion.php';
require_once __DIR__ . '/vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

function escaparPDF($valor): string
{
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

$meses = [
    1 => 'Enero',
    2 => 'Febrero',
    3 => 'Marzo',
    4 => 'Abril',
    5 => 'Mayo',
    6 => 'Junio',
    7 => 'Julio',
    8 => 'Agosto',
    9 => 'Septiembre',
    10 => 'Octubre',
    11 => 'Noviembre',
    12 => 'Diciembre'
];

try {

    $id = trim((string)($_GET['id'] ?? ''));

    if ($id === '' || !preg_match('/^[0-9]+(?:\.[0-9]+)*$/', $id)) {
        throw new RuntimeException('El identificador del paquete no es válido.');
    }

    // ==================================================
    // OBTENER INFORMACIÓN DEL PAQUETE
    // ==================================================

    $sql = "
        SELECT
            Id,
            Mes,
            Año,
            Requerimiento,
            Consultor,
            Total
        FROM dbo.PaquetesProcomer
        WHERE Id = ?
    ";

    $stmt = $conexion->prepare($sql);
    $stmt->execute([$id]);

    $paquete = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$paquete) {
        throw new RuntimeException('No se encontró el paquete solicitado.');
    }

    // ==================================================
    // OBTENER ACTIVIDADES
    // ==================================================

    $sqlActividades = "
        SELECT
            D.cod_item,
            I.item_name,
            D.Estimacion,
            D.Observaciones
        FROM dbo.Actividad_PaquetesProcomer D
        LEFT JOIN dbo.Item I
            ON I.cod_service = D.cod_service
            AND I.cod_category = D.cod_category
            AND I.cod_item = D.cod_item
        WHERE D.Id_Paquete = ?
        ORDER BY D.Id
    ";

    $stmt = $conexion->prepare($sqlActividades);
    $stmt->execute([$id]);

    $actividades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ==================================================
    // CONSTRUIR FILAS DE ACTIVIDADES
    // ==================================================

    $filas = '';

    foreach ($actividades as $indice => $actividad) {

        $filas .= '
            <tr>

                <td class="center">
                    ' . ($indice + 1) . '
                </td>

                <td>
                    ' . escaparPDF(
                        $actividad['item_name'] ?? ('Actividad ' . $actividad['cod_item'])
                    ) . '
                </td>

                <td>
                    ' . number_format((float)$actividad['Estimacion'], 2) . ' h
                </td>

                <td>
                    ' . nl2br(escaparPDF($actividad['Observaciones'] ?? '')) . '
                </td>

            </tr>
        ';
    }

    if ($filas === '') {

        $filas = '
            <tr>
                <td colspan="4" class="empty">
                    No hay actividades registradas para este paquete.
                </td>
            </tr>
        ';
    }

    // ==================================================
    // DATOS PARA EL PDF
    // ==================================================

    $periodo = ($meses[(int)$paquete['Mes']] ?? 'Mes no válido')
        . ' '
        . (int)$paquete['Año'];

    $fechaGeneracion = date('d/m/Y h:i A');

    $total = number_format((float)$paquete['Total'], 2);

    // ==================================================
    // DISEÑO DEL DOCUMENTO
    // ==================================================

    $html = '<!DOCTYPE html>

    <html lang="es">

    <head>

        <meta charset="UTF-8">

        <style>

            @page {
                margin: 38px 42px 55px 42px;
            }

            body {
                font-family: DejaVu Sans, sans-serif;
                color: #263445;
                font-size: 10px;
            }

            .encabezado {
                border-bottom: 3px solid #1d4ed8;
                padding-bottom: 14px;
                margin-bottom: 22px;
            }

            .titulo {
                font-size: 21px;
                font-weight: bold;
                color: #172554;
                margin: 0 0 5px;
            }

            .subtitulo {
                color: #64748b;
                font-size: 10px;
            }

            .seccion {
                font-size: 12px;
                font-weight: bold;
                color: #1e3a8a;
                margin: 20px 0 10px;
            }

            .datos {
                width: 100%;
                border-collapse: separate;
                border-spacing: 7px;
                margin: 0 -7px;
            }

            .dato {
                background: #f1f5f9;
                padding: 10px;
                border-radius: 5px;
                vertical-align: top;
            }

            .etiqueta {
                color: #64748b;
                font-size: 8px;
                text-transform: uppercase;
                margin-bottom: 5px;
            }

            .valor {
                color: #1e293b;
                font-size: 11px;
                font-weight: bold;
            }

            .requerimiento {
                line-height: 1.5;
                font-weight: normal;
            }

            table.actividades {
                width: 100%;
                border-collapse: collapse;
                margin-top: 8px;
            }

            .actividades th {
                background: #1e40af;
                color: #fff;
                padding: 9px 7px;
                text-align: left;
                font-size: 9px;
            }

            .actividades td {
                border-bottom: 1px solid #e2e8f0;
                padding: 9px 7px;
                vertical-align: top;
                line-height: 1.4;
            }

            .actividades tr:nth-child(even) td {
                background: #f8fafc;
            }

            .center {
                text-align: center;
                white-space: nowrap;
            }

            .empty {
                text-align: center;
                color: #64748b;
                padding: 20px !important;
            }

            .total {
                margin-top: 15px;
                margin-left: auto;
                width: 210px;
                background: #eff6ff;
                border: 1px solid #bfdbfe;
                padding: 12px;
                text-align: right;
                border-radius: 5px;
            }

            /* TOTAL ESTIMADO ALINEADO A LA IZQUIERDA */

            .total-label {
                color: #1d4ed8;
                font-size: 9px;
                text-align: left;
            }

            .total-valor {
                color: #1e40af;
                font-size: 18px;
                font-weight: bold;
                margin-top: 4px;
                text-align: left;
            }

            .pie {
                position: fixed;
                bottom: -32px;
                left: 0;
                right: 0;
                border-top: 1px solid #e2e8f0;
                padding-top: 7px;
                color: #94a3b8;
                font-size: 8px;
            }

        </style>

    </head>

    <body>

        <div class="encabezado">

            <div class="titulo">
                Paquete PROCOMER
            </div>

            <div class="subtitulo">
                Detalle del requerimiento y estimación de actividades
            </div>

        </div>

        <div class="seccion">
            01. Información general
        </div>

        <table class="datos">

            <tr>

                <td class="dato" width="33%">

                    <div class="etiqueta">
                        ID del paquete
                    </div>

                    <div class="valor">
                        ' . escaparPDF($paquete['Id']) . '
                    </div>

                </td>

                <td class="dato" width="33%">

                    <div class="etiqueta">
                        Periodo
                    </div>

                    <div class="valor">
                        ' . escaparPDF($periodo) . '
                    </div>

                </td>

                <td class="dato" width="34%">

                    <div class="etiqueta">
                        Consultor
                    </div>

                    <div class="valor">
                        ' . escaparPDF($paquete['Consultor']) . '
                    </div>

                </td>

            </tr>

            <tr>

                <td class="dato" colspan="3">

                    <div class="etiqueta">
                        Requerimiento
                    </div>

                    <div class="valor requerimiento">
                        ' . nl2br(escaparPDF($paquete['Requerimiento'])) . '
                    </div>

                </td>

            </tr>

        </table>

        <div class="seccion">
            02. Actividades y estimaciones
        </div>

        <table class="actividades">

            <thead>

                <tr>

                    <th width="7%" class="center">
                        #
                    </th>

                    <th width="38%">
                        Actividad
                    </th>

                    <th width="17%">
                        Estimación
                    </th>

                    <th width="38%">
                        Observaciones
                    </th>

                </tr>

            </thead>

            <tbody>

                ' . $filas . '

            </tbody>

        </table>

        <div class="total">

            <div class="total-label">
                TOTAL ESTIMADO
            </div>

            <div class="total-valor">
                ' . $total . ' horas
            </div>

        </div>

        <div class="pie">
            Documento generado el ' . escaparPDF($fechaGeneracion) . ' · Hora de Costa Rica
        </div>

    </body>

    </html>';

    // ==================================================
    // GENERAR PDF
    // ==================================================

    $opciones = new Options();

    $opciones->set('isRemoteEnabled', false);

    $opciones->set('defaultFont', 'DejaVu Sans');

    $dompdf = new Dompdf($opciones);

    $dompdf->loadHtml($html, 'UTF-8');

    $dompdf->setPaper('A4', 'portrait');

    $dompdf->render();

    // DESCARGAR DIRECTAMENTE EL PDF

    $nombreArchivo = 'Paquete_PROCOMER_'
        . preg_replace('/[^A-Za-z0-9._-]/', '_', $id)
        . '.pdf';

    $dompdf->stream(
        $nombreArchivo,
        ['Attachment' => true]
    );

    exit;

} catch (Throwable $e) {

    http_response_code(400);

    echo '
        <!DOCTYPE html>
        <html lang="es">

        <meta charset="UTF-8">

        <title>Error</title>

        <body style="font-family:Arial,sans-serif;padding:30px;color:#991b1b">

            <h2>No se pudo generar el PDF</h2>

            <p>' . escaparPDF($e->getMessage()) . '</p>

        </body>

        </html>
    ';
}
