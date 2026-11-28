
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

    $idPase = filter_input(
        INPUT_GET,
        'id',
        FILTER_VALIDATE_INT
    );

    if (!$idPase || $idPase <= 0) {
        throw new Exception('El identificador del pase no es válido.');
    }


    /* ----------------------------------------------------------------------
       2. CONSULTAR INFORMACIÓN DEL PASE
    ---------------------------------------------------------------------- */

    $stmt = $conexion->prepare("
        SELECT
            Id_Pase,
            Fecha,
            Hora,
            Descripcion,
            Contacto,
            Ejecutor,
            Observaciones,
            Resultado,
            Estado
        FROM dbo.PasesProduccion
        WHERE Id_Pase = ?
    ");

    $stmt->execute([$idPase]);

    $pase = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pase) {
        throw new Exception('No se encontró el pase a producción solicitado.');
    }


    /* ----------------------------------------------------------------------
       3. CONSULTAR PERSONAS RELACIONADAS
    ---------------------------------------------------------------------- */

    $stmtPersonas = $conexion->prepare("
        SELECT
            DP.Nombre,
            DP.Identificacion,
            D.Participacion
        FROM dbo.Personas_PasesProduccion D
        INNER JOIN dbo.Datos_Personales DP
            ON DP.id_Persona = D.id_Persona
        WHERE D.Id_Pase = ?
        ORDER BY DP.Nombre ASC
    ");

    $stmtPersonas->execute([$idPase]);

    $personas = $stmtPersonas->fetchAll(PDO::FETCH_ASSOC);


    /* ----------------------------------------------------------------------
       4. PREPARAR DATOS PARA EL PDF
    ---------------------------------------------------------------------- */

    $fecha = date(
        'd/m/Y',
        strtotime($pase['Fecha'])
    );

    $hora = substr(
        (string) $pase['Hora'],
        0,
        5
    );

    $fechaGeneracion = date('d/m/Y h:i:s A');


    /* ----------------------------------------------------------------------
       5. GENERAR FILAS DE LA TABLA DE PERSONAS
    ---------------------------------------------------------------------- */

    $filasPersonas = '';

    if ($personas) {

        foreach ($personas as $i => $persona) {

            $participacion = $persona['Participacion'] === 'Si'
                ? 'Sí'
                : 'No';

            $filasPersonas .= '
                <tr>
                    <td class="center">' . ($i + 1) . '</td>

                    <td>' . escaparPDF($persona['Nombre']) . '</td>

                    <td>' . escaparPDF($persona['Identificacion']) . '</td>

                    <td class="participacion">' . $participacion . '</td>
                </tr>
            ';
        }

    } else {

        $filasPersonas = '
            <tr>
                <td colspan="4" class="empty">
                    No hay personas relacionadas con este pase.
                </td>
            </tr>
        ';
    }


    /* ----------------------------------------------------------------------
       6. DETERMINAR ESTILO DEL ESTADO
    ---------------------------------------------------------------------- */

    $estadoClase = $pase['Estado'] === 'Realizado'
        ? 'estado-realizado'
        : 'estado-rechazado';


    /* ----------------------------------------------------------------------
       7. CONSTRUIR CONTENIDO HTML DEL PDF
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
                margin: 35px 42px 55px 42px;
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
               TABLA DE INFORMACIÓN GENERAL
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
                white-space: pre-wrap;
                overflow-wrap: break-word;
            }


            /* --------------------------------------------------------------
               ESTADO DEL PASE
            -------------------------------------------------------------- */

            .estado {
                display: inline-block;
                padding: 5px 9px;
                border-radius: 10px;
                font-size: 9px;
                font-weight: bold;
            }

            .estado-realizado {
                background: #dcfce7;
                color: #166534;
            }

            .estado-rechazado {
                background: #fee2e2;
                color: #991b1b;
            }


            /* --------------------------------------------------------------
               TABLA DE PERSONAS RELACIONADAS
            -------------------------------------------------------------- */

            table.personas {
                width: 100%;
                border-collapse: collapse;
                margin-top: 8px;
            }

            table.personas th {
                background: #f1f5f9;
                color: #475569;
                font-size: 8px;
                text-transform: uppercase;
                text-align: left;
                padding: 9px 8px;
                border-bottom: 1px solid #cbd5e1;
            }

            table.personas td {
                padding: 9px 8px;
                border-bottom: 1px solid #e2e8f0;
                font-size: 9px;
            }


            /* --------------------------------------------------------------
               ALINEACIÓN DE CELDAS
            -------------------------------------------------------------- */

            .center {
                text-align: center;
            }

            table.personas th.participacion,
            table.personas td.participacion {
                text-align: center !important;
                vertical-align: middle !important;
            }


            /* --------------------------------------------------------------
               MENSAJE CUANDO NO HAY PERSONAS
            -------------------------------------------------------------- */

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

        <!-- --------------------------------------------------------------
             ENCABEZADO DEL DOCUMENTO
        --------------------------------------------------------------- -->

        <div class="header">

            <div class="numero">PASE #' . (int) $pase['Id_Pase'] . '</div>

            <h1 class="titulo">Pase a Producción</h1>

            <p class="subtitulo">Registro de información y participantes</p>

        </div>


        <!-- --------------------------------------------------------------
             01. INFORMACIÓN GENERAL
        --------------------------------------------------------------- -->

        <div class="seccion">
            01. Información general
        </div>

        <table class="info">

            <tr>
                <td>
                    <div class="etiqueta">Fecha</div>
                    <div class="valor">' . escaparPDF($fecha) . '</div>
                </td>

                <td>
                    <div class="etiqueta">Hora</div>
                    <div class="valor">' . escaparPDF($hora) . '</div>
                </td>
            </tr>

            <tr>
                <td colspan="2">
                    <div class="etiqueta">Descripción</div>
                    <div class="valor texto">' . escaparPDF($pase['Descripcion']) . '</div>
                </td>
            </tr>

            <tr>
                <td>
                    <div class="etiqueta">Contacto</div>
                    <div class="valor">' . escaparPDF($pase['Contacto']) . '</div>
                </td>

                <td>
                    <div class="etiqueta">Ejecutor</div>
                    <div class="valor">' . escaparPDF($pase['Ejecutor']) . '</div>
                </td>
            </tr>

            <tr>
                <td colspan="2">
                    <div class="etiqueta">Estado</div>
                    <span class="estado ' . $estadoClase . '">' . escaparPDF($pase['Estado']) . '</span>
                </td>
            </tr>

            <tr>
                <td colspan="2">
                    <div class="etiqueta">Observaciones</div>
                    <div class="valor texto">' . escaparPDF($pase['Observaciones'] ?: '—') . '</div>
                </td>
            </tr>

            <tr>
                <td colspan="2">
                    <div class="etiqueta">Resultado</div>
                    <div class="valor texto">' . escaparPDF($pase['Resultado'] ?: '—') . '</div>
                </td>
            </tr>

        </table>


        <!-- --------------------------------------------------------------
             02. PERSONAS RELACIONADAS
        --------------------------------------------------------------- -->

        <div class="seccion">
            02. Personas relacionadas
        </div>

        <table class="personas">

            <thead>
                <tr>
                    <th style="width: 8%;" class="center">#</th>
                    <th style="width: 42%;">Persona</th>
                    <th style="width: 30%;">Identificación</th>
                    <th style="width: 20%;" class="participacion">Participación</th>
                </tr>
            </thead>

            <tbody>
                ' . $filasPersonas . '
            </tbody>

        </table>


        <!-- --------------------------------------------------------------
             PIE DE PÁGINA
        --------------------------------------------------------------- -->

        <div class="footer">

            Documento generado el ' . escaparPDF($fechaGeneracion) . '

            <span class="right">Hora de Costa Rica</span>

        </div>

    </body>

    </html>
    ';


    /* ----------------------------------------------------------------------
       8. CONFIGURAR DOMPDF
    ---------------------------------------------------------------------- */

    $opciones = new Options();

    $opciones->set('isRemoteEnabled', false);
    $opciones->set('defaultFont', 'DejaVu Sans');


    /* ----------------------------------------------------------------------
       9. GENERAR Y DESCARGAR PDF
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

    $dompdf->stream(
        'Pase_Produccion_' . $idPase . '.pdf',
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
