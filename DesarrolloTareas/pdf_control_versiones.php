
<?php

session_start();

require_once 'conexion.php';
require_once __DIR__ . '/vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

/* --------------------------------------------------------------------------
   CONFIGURACIÓN
-------------------------------------------------------------------------- */

date_default_timezone_set('America/Costa_Rica');

/* --------------------------------------------------------------------------
   FUNCIONES AUXILIARES
-------------------------------------------------------------------------- */

function escaparPDF($valor): string
{
    return htmlspecialchars(
        (string) $valor,
        ENT_QUOTES,
        'UTF-8'
    );
}

/* --------------------------------------------------------------------------
   GENERACIÓN DEL DOCUMENTO PDF
-------------------------------------------------------------------------- */

try {

    /* ----------------------------------------------------------------------
       1. VALIDAR IDENTIFICADOR
    ---------------------------------------------------------------------- */

    $id = trim($_GET['id'] ?? '');

    if ($id === '' || mb_strlen($id) > 20) {
        throw new Exception('El identificador de la versión no es válido.');
    }

    /* ----------------------------------------------------------------------
       2. CONSULTAR INFORMACIÓN GENERAL
    ---------------------------------------------------------------------- */

    $stmt = $conexion->prepare("
        SELECT
            Id,
            Fecha,
            Version,
            Descripcion,
            Contacto,
            Estado,
            Fecha_Implementacion,
            Observacion
        FROM dbo.ControlVersiones
        WHERE Id = ?
    ");

    $stmt->execute([$id]);

    $version = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$version) {
        throw new Exception('No se encontró la versión solicitada.');
    }

    /* ----------------------------------------------------------------------
       3. CONSULTAR DETALLES RELACIONADOS
    ---------------------------------------------------------------------- */

    $stmtDetalles = $conexion->prepare("
        SELECT
            Id_Detalle,
            Sistema,
            Rama,
            Contacto,
            Descripcion,
            Estado
        FROM dbo.DetalleControlVersiones
        WHERE Id = ?
        ORDER BY Id_Detalle ASC
    ");

    $stmtDetalles->execute([$id]);

    $detalles = $stmtDetalles->fetchAll(PDO::FETCH_ASSOC);

    /* ----------------------------------------------------------------------
       4. PREPARAR DATOS PARA EL PDF
    ---------------------------------------------------------------------- */

    $fecha = date(
        'd/m/Y',
        strtotime($version['Fecha'])
    );

    $fechaImplementacion = $version['Fecha_Implementacion']
        ? date('d/m/Y', strtotime($version['Fecha_Implementacion']))
        : '—';

    $fechaGeneracion = date('d/m/Y h:i:s A');

    /* ----------------------------------------------------------------------
       5. GENERAR FILAS DE LA TABLA DE DETALLES
    ---------------------------------------------------------------------- */

    $filasDetalles = '';

    if ($detalles) {

        foreach ($detalles as $i => $detalle) {

            $filasDetalles .= '
                <tr>
                    <td class="center">' . ($i + 1) . '</td>

                    <td>' . escaparPDF($detalle['Sistema']) . '</td>

                    <td>' . escaparPDF($detalle['Rama']) . '</td>

                    <td>' . escaparPDF($detalle['Contacto']) . '</td>

                    <td class="texto">' . escaparPDF($detalle['Descripcion']) . '</td>

                    <td>' . escaparPDF($detalle['Estado']) . '</td>
                </tr>
            ';
        }

    } else {

        $filasDetalles = '
            <tr>
                <td colspan="6" class="empty">
                    No hay detalles registrados para esta versión.
                </td>
            </tr>
        ';
    }

    /* ----------------------------------------------------------------------
       6. CONSTRUIR CONTENIDO HTML DEL PDF
    ---------------------------------------------------------------------- */

    $html = '

    <!DOCTYPE html>
    <html lang="es">

    <head>

        <meta charset="UTF-8">

        <style>

            /* --------------------------------------------------------------
               CONFIGURACIÓN GENERAL
            -------------------------------------------------------------- */

            @page {
                margin: 35px 35px 55px 35px;
            }

            body {
                font-family: DejaVu Sans, sans-serif;
                color: #263445;
                font-size: 10px;
            }

            /* --------------------------------------------------------------
               ENCABEZADO
            -------------------------------------------------------------- */

            .header {
                border-bottom: 3px solid #1d4ed8;
                padding-bottom: 13px;
                margin-bottom: 22px;
            }

            .titulo {
                font-size: 21px;
                font-weight: bold;
                color: #172554;
                margin: 0 0 5px;
            }

            .subtitulo {
                font-size: 10px;
                color: #64748b;
                margin: 0;
            }

            .numero {
                float: right;
                text-align: right;
                color: #1d4ed8;
                font-size: 12px;
                font-weight: bold;
            }

            /* --------------------------------------------------------------
               TÍTULOS DE SECCIÓN
            -------------------------------------------------------------- */

            .seccion {
                font-size: 12px;
                font-weight: bold;
                color: #334155;
                margin: 20px 0 10px;
            }

            /* --------------------------------------------------------------
               INFORMACIÓN GENERAL
            -------------------------------------------------------------- */

            .info {
                width: 100%;
                border-collapse: separate;
                border-spacing: 7px;
                margin: 0 -7px;
            }

            .info td {
                width: 50%;
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                padding: 10px;
                vertical-align: top;
            }

            .etiqueta {
                font-size: 8px;
                color: #64748b;
                text-transform: uppercase;
                margin-bottom: 5px;
            }

            .valor {
                font-size: 10px;
                font-weight: bold;
                color: #1e293b;
                line-height: 1.5;
            }

            .texto {
                overflow-wrap: break-word;
                word-wrap: break-word;
            }

            /* --------------------------------------------------------------
               ESTADO
            -------------------------------------------------------------- */

            .estado {
                display: inline-block;
                padding: 5px 9px;
                border-radius: 10px;
                font-size: 9px;
                font-weight: bold;
                background: #dbeafe;
                color: #1e40af;
            }

            /* --------------------------------------------------------------
               TABLA DE DETALLES
            -------------------------------------------------------------- */

            table.detalles {
                width: 100%;
                border-collapse: collapse;
                margin-top: 8px;
                table-layout: fixed;
            }

            table.detalles th {
                background: #f1f5f9;
                color: #475569;
                font-size: 7px;
                text-transform: uppercase;
                text-align: left;
                padding: 8px 6px;
                border-bottom: 1px solid #cbd5e1;
            }

            table.detalles td {
                padding: 8px 6px;
                border-bottom: 1px solid #e2e8f0;
                font-size: 8px;
                vertical-align: top;
                overflow-wrap: break-word;
                word-wrap: break-word;
            }

            table.detalles thead {
                display: table-header-group;
            }

            table.detalles tr {
                page-break-inside: avoid;
            }

            .center {
                text-align: center;
            }

            .empty {
                text-align: center;
                color: #94a3b8;
                padding: 16px !important;
            }

            /* --------------------------------------------------------------
               PIE DE PÁGINA
            -------------------------------------------------------------- */

            .footer {
                position: fixed;
                bottom: -30px;
                left: 0;
                right: 0;
                border-top: 1px solid #e2e8f0;
                padding-top: 8px;
                color: #64748b;
                font-size: 8px;
            }

            .footer .right {
                float: right;
            }

        </style>

    </head>

    <body>

        <!-- ENCABEZADO -->

        <div class="header">

            <div class="numero">
                VERSIÓN #' . escaparPDF($version['Id']) . '
            </div>

            <h1 class="titulo">
                Control de Versiones
            </h1>

            <p class="subtitulo">
                Registro de versiones e implementaciones
            </p>

        </div>


        <!-- 01. INFORMACIÓN GENERAL -->

        <div class="seccion">
            01. Información general
        </div>

        <table class="info">

            <tr>

                <td>
                    <div class="etiqueta">ID</div>
                    <div class="valor">' . escaparPDF($version['Id']) . '</div>
                </td>

                <td>
                    <div class="etiqueta">Versión</div>
                    <div class="valor">' . escaparPDF($version['Version']) . '</div>
                </td>

            </tr>

            <tr>

                <td>
                    <div class="etiqueta">Fecha</div>
                    <div class="valor">' . escaparPDF($fecha) . '</div>
                </td>

                <td>
                    <div class="etiqueta">Estado</div>
                    <span class="estado">' . escaparPDF($version['Estado']) . '</span>
                </td>

            </tr>

            <tr>

                <td colspan="2">
                    <div class="etiqueta">Descripción</div>
                    <div class="valor texto">' . escaparPDF($version['Descripcion']) . '</div>
                </td>

            </tr>

            <tr>

                <td>
                    <div class="etiqueta">Contacto</div>
                    <div class="valor">' . escaparPDF($version['Contacto']) . '</div>
                </td>

                <td>
                    <div class="etiqueta">Fecha de implementación</div>
                    <div class="valor">' . escaparPDF($fechaImplementacion) . '</div>
                </td>

            </tr>

            <tr>

                <td colspan="2">
                    <div class="etiqueta">Observación</div>
                    <div class="valor texto">' . escaparPDF($version['Observacion'] ?: '—') . '</div>
                </td>

            </tr>

        </table>


        <!-- 02. DETALLES DE LA VERSIÓN -->

        <div class="seccion">
            02. Detalles de la versión
        </div>

        <table class="detalles">

            <thead>

                <tr>
                    <th style="width: 5%;" class="center">#</th>
                    <th style="width: 16%;">Sistema</th>
                    <th style="width: 16%;">Rama</th>
                    <th style="width: 16%;">Contacto</th>
                    <th style="width: 31%;">Descripción</th>
                    <th style="width: 16%;">Estado</th>
                </tr>

            </thead>

            <tbody>
                ' . $filasDetalles . '
            </tbody>

        </table>


        <!-- PIE DE PÁGINA -->

        <div class="footer">

            Documento generado el ' . escaparPDF($fechaGeneracion) . '

            <span class="right">Hora de Costa Rica</span>

        </div>

    </body>

    </html>
    ';

    /* ----------------------------------------------------------------------
       7. CONFIGURAR DOMPDF
    ---------------------------------------------------------------------- */

    $opciones = new Options();

    $opciones->set('isRemoteEnabled', false);
    $opciones->set('defaultFont', 'DejaVu Sans');

    /* ----------------------------------------------------------------------
       8. GENERAR Y DESCARGAR PDF
    ---------------------------------------------------------------------- */

    $dompdf = new Dompdf($opciones);

    $dompdf->loadHtml(
        $html,
        'UTF-8'
    );

    $dompdf->setPaper(
        'A4',
        'portrait'
    );

    $dompdf->render();

    $nombreArchivo = preg_replace(
        '/[^A-Za-z0-9._-]/',
        '_',
        (string) $version['Id']
    );

    $dompdf->stream(
        'Control_Versiones_' . $nombreArchivo . '.pdf',
        [
            'Attachment' => true
        ]
    );

    exit;

} catch (Throwable $e) {

    http_response_code(400);

    echo '
        <h2>No se pudo generar el PDF</h2>
        <p>' . escaparPDF($e->getMessage()) . '</p>
    ';

    exit;
}
