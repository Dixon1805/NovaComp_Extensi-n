
<?php

date_default_timezone_set('America/Costa_Rica');
require_once 'conexion.php';
require_once __DIR__ . '/vendor/autoload.php';

/*
|--------------------------------------------------------------------------
| FUNCIONES AUXILIARES
|--------------------------------------------------------------------------
*/

function escaparPDF($valor): string {
    return htmlspecialchars(
        (string)($valor ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function mostrarPDF($valor): string {
    if ($valor === null || $valor === '') {
        return 'No especificado';
    }

    return escaparPDF($valor);
}

function formatoPDF($valor): string {
    return number_format((float)$valor, 2, '.', ',');
}

/*
|--------------------------------------------------------------------------
| VALIDAR ID DEL PAQUETE
|--------------------------------------------------------------------------
*/

try {

    $idPaquete = filter_var(
        $_GET['id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$idPaquete || $idPaquete <= 0) {
        throw new Exception('El paquete seleccionado no es válido.');
    }

    /*
    |--------------------------------------------------------------------------
    | CONSULTAR INFORMACIÓN DEL PAQUETE
    |--------------------------------------------------------------------------
    */

    $sqlPaquete = "
        SELECT
            Id_Paquete,
            Codigo_Paquete,
            Fecha_Solicitud,
            Plazo_Paquete,
            Esfuerzo_Paquete,
            Plazo_Revision,
            Tasa,
            No_Linea,
            Contrato,
            Descripcion,
            Solicitado_Por,
            Recibido_Por
        FROM dbo.PaquetesTrabajo
        WHERE Id_Paquete = ?
    ";

    $stmtPaquete = $conexion->prepare($sqlPaquete);
    $stmtPaquete->execute([$idPaquete]);

    $paquete = $stmtPaquete->fetch(PDO::FETCH_ASSOC);

    if (!$paquete) {
        throw new Exception('El paquete solicitado no existe.');
    }

    /*
    |--------------------------------------------------------------------------
    | CONSULTAR ACTIVIDADES
    |--------------------------------------------------------------------------
    */

    $sqlActividades = "
        SELECT
            D.cod_item,
            I.item_name,
            D.Horas
        FROM dbo.Actividad_Paquetes D

        LEFT JOIN dbo.Item I
            ON I.cod_service = D.cod_service
           AND I.cod_category = D.cod_category
           AND I.cod_item = D.cod_item

        WHERE D.Id_Paquete = ?

        ORDER BY D.Id_Actividad ASC
    ";

    $stmtActividades = $conexion->prepare($sqlActividades);
    $stmtActividades->execute([$idPaquete]);

    $actividades = $stmtActividades->fetchAll(PDO::FETCH_ASSOC);

    /*
    |--------------------------------------------------------------------------
    | CALCULAR RESUMEN DE HORAS
    |--------------------------------------------------------------------------
    */

    $totalDistribuido = 0;

    foreach ($actividades as $actividad) {
        $totalDistribuido += (float)$actividad['Horas'];
    }

    $esfuerzo = (float)$paquete['Esfuerzo_Paquete'];

    $diferencia = $esfuerzo - $totalDistribuido;

    if (abs($diferencia) < 0.01) {

        $estado = 'Completo';
        $colorEstado = '#15803d';
        $fondoEstado = '#dcfce7';

    } elseif ($diferencia > 0) {

        $estado = 'Pendiente';
        $colorEstado = '#b45309';
        $fondoEstado = '#fef3c7';

    } else {

        $estado = 'Excedido';
        $colorEstado = '#b91c1c';
        $fondoEstado = '#fee2e2';

    }

    /*
    |--------------------------------------------------------------------------
    | FORMATEAR FECHA
    |--------------------------------------------------------------------------
    */

    $fechaSolicitud = 'No especificada';

    if (!empty($paquete['Fecha_Solicitud'])) {

        $fechaSolicitud = date(
            'd/m/Y',
            strtotime($paquete['Fecha_Solicitud'])
        );

    }

    $fechaGeneracion = date('d/m/Y H:i');

    /*
    |--------------------------------------------------------------------------
    | CONSTRUIR TABLA DE ACTIVIDADES
    |--------------------------------------------------------------------------
    */

    $filasActividades = '';

    if ($actividades) {

        foreach ($actividades as $indice => $actividad) {

            $nombreActividad = $actividad['item_name']
                ?? 'Actividad no disponible';

            $horasActividad = (float)$actividad['Horas'];

            $numero = $indice + 1;

            $filasActividades .= '
                <tr>
                    <td class="center">' . $numero . '</td>

                    <td>' . escaparPDF($nombreActividad) . '</td>

                    <td class="center">
                        ' . formatoPDF($horasActividad) . ' h
                    </td>
                </tr>
            ';
        }

    } else {

        $filasActividades = '
            <tr>
                <td colspan="3" class="empty">
                    Este paquete no tiene actividades registradas.
                </td>
            </tr>
        ';

    }

    /*
    |--------------------------------------------------------------------------
    | CONFIGURAR DOMPDF
    |--------------------------------------------------------------------------
    */

    $options = new \Dompdf\Options();

    $options->set('isRemoteEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $options->set('isHtml5ParserEnabled', true);

    $dompdf = new \Dompdf\Dompdf($options);

    $dompdf->setPaper('A4', 'portrait');

    /*
    |--------------------------------------------------------------------------
    | DISEÑO DEL DOCUMENTO
    |--------------------------------------------------------------------------
    */

    $html = '
    <!DOCTYPE html>
    <html lang="es">

    <head>

        <meta charset="UTF-8">

        <title>Paquete de Trabajo</title>

        <style>

            @page {
                margin: 35px 40px;
            }

            body {
                font-family: DejaVu Sans, sans-serif;
                font-size: 10px;
                color: #334155;
                line-height: 1.5;
            }

            .encabezado {
                border-bottom: 3px solid #1d4ed8;
                padding-bottom: 15px;
                margin-bottom: 22px;
            }

            .empresa {
                font-size: 21px;
                font-weight: bold;
                color: #1e293b;
                letter-spacing: 1px;
            }

            .subtitulo {
                font-size: 10px;
                color: #64748b;
                margin-top: 3px;
            }

            .documento {
                text-align: right;
                color: #64748b;
                font-size: 9px;
            }

            .codigo {
                font-size: 15px;
                font-weight: bold;
                color: #1d4ed8;
                margin-top: 5px;
            }

            .seccion {
                font-size: 12px;
                font-weight: bold;
                color: #1e293b;
                border-bottom: 1px solid #cbd5e1;
                padding-bottom: 7px;
                margin-top: 20px;
                margin-bottom: 12px;
            }

            .datos {
                width: 100%;
                border-collapse: separate;
                border-spacing: 7px;
                margin-left: -7px;
                margin-bottom: 8px;
            }

            .dato {
                width: 50%;
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                padding: 9px;
                vertical-align: top;
            }

            .etiqueta {
                color: #64748b;
                font-size: 8px;
                margin-bottom: 4px;
            }

            .valor {
                color: #1e293b;
                font-size: 10px;
                font-weight: bold;
                word-wrap: break-word;
            }

            .descripcion {
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                padding: 11px;
                margin-top: 8px;
                min-height: 30px;
                word-wrap: break-word;
            }

            .tabla {
                width: 100%;
                border-collapse: collapse;
                margin-top: 8px;
            }

            .tabla th {
                background: #1e3a8a;
                color: white;
                padding: 10px 8px;
                font-size: 9px;
                text-align: left;
            }

            .tabla td {
                border-bottom: 1px solid #e2e8f0;
                padding: 9px 8px;
                font-size: 9px;
            }

            .tabla tr:nth-child(even) {
                background: #f8fafc;
            }

            .center {
                text-align: center;
            }

            .empty {
                text-align: center;
                color: #94a3b8;
                padding: 20px !important;
            }

            .resumen {
                width: 100%;
                border-spacing: 7px;
                margin-left: -7px;
                margin-top: 8px;
            }

            .resumen td {
                width: 33.33%;
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                padding: 11px;
                vertical-align: top;
            }

            .resumen-titulo {
                font-size: 8px;
                color: #64748b;
            }

            .resumen-valor {
                font-size: 15px;
                font-weight: bold;
                color: #1e293b;
                margin-top: 5px;
            }

            .estado {
                padding: 10px;
                margin-top: 8px;
                border-radius: 5px;
                font-weight: bold;
                text-align: center;
                font-size: 10px;
            }

            .firmas {
                width: 100%;
                margin-top: 65px;
                border-collapse: separate;
                border-spacing: 35px 0;
            }

            .firma {
                width: 50%;
                text-align: center;
                padding-top: 8px;
                border-top: 1px solid #64748b;
                font-size: 9px;
                color: #475569;
            }

            .pie {
                position: fixed;
                bottom: -15px;
                left: 0;
                right: 0;
                border-top: 1px solid #e2e8f0;
                padding-top: 7px;
                font-size: 8px;
                color: #94a3b8;
                text-align: center;
            }

        </style>

    </head>

    <body>

        <!-- ENCABEZADO -->

        <table class="encabezado" width="100%">
            <tr>

                <td width="60%">

                    <div class="empresa">
                        NOVACOMP
                    </div>

                    <div class="subtitulo">
                        Administración de paquetes de trabajo
                    </div>

                </td>

                <td width="40%" class="documento">

                    <div>
                        DOCUMENTO DE PAQUETE
                    </div>

                    <div class="codigo">
                        ' . escaparPDF($paquete['Codigo_Paquete']) . '
                    </div>

                </td>

            </tr>
        </table>

        <!-- INFORMACIÓN GENERAL -->

        <div class="seccion">
            01. Información general
        </div>

        <table class="datos">

            <tr>

                <td class="dato">
                    <div class="etiqueta">Código del paquete</div>
                    <div class="valor">
                        ' . mostrarPDF($paquete['Codigo_Paquete']) . '
                    </div>
                </td>

                <td class="dato">
                    <div class="etiqueta">Contrato</div>
                    <div class="valor">
                        ' . mostrarPDF($paquete['Contrato']) . '
                    </div>
                </td>

            </tr>

            <tr>

                <td class="dato">
                    <div class="etiqueta">Fecha de solicitud</div>
                    <div class="valor">
                        ' . escaparPDF($fechaSolicitud) . '
                    </div>
                </td>

                <td class="dato">
                    <div class="etiqueta">Plazo del paquete</div>
                    <div class="valor">
                        ' . formatoPDF($paquete['Plazo_Paquete']) . ' días
                    </div>
                </td>

            </tr>

            <tr>

                <td class="dato">
                    <div class="etiqueta">Esfuerzo del paquete</div>
                    <div class="valor">
                        ' . formatoPDF($paquete['Esfuerzo_Paquete']) . ' horas
                    </div>
                </td>

                <td class="dato">
                    <div class="etiqueta">Plazo de revisión</div>
                    <div class="valor">
                        ' . formatoPDF($paquete['Plazo_Revision']) . ' días
                    </div>
                </td>

            </tr>

            <tr>

                <td class="dato">
                    <div class="etiqueta">Tasa</div>
                    <div class="valor">
                        ' . mostrarPDF($paquete['Tasa']) . '
                    </div>
                </td>

                <td class="dato">
                    <div class="etiqueta">Número de línea</div>
                    <div class="valor">
                        ' . mostrarPDF($paquete['No_Linea']) . '
                    </div>
                </td>

            </tr>

        </table>

        <div class="seccion">
            02. Responsables
        </div>

        <table class="datos">

            <tr>

                <td class="dato">
                    <div class="etiqueta">Solicitado por</div>
                    <div class="valor">
                        ' . mostrarPDF($paquete['Solicitado_Por']) . '
                    </div>
                </td>

                <td class="dato">
                    <div class="etiqueta">Recibido por</div>
                    <div class="valor">
                        ' . mostrarPDF($paquete['Recibido_Por']) . '
                    </div>
                </td>

            </tr>

        </table>

        <div class="seccion">
            03. Descripción
        </div>

        <div class="descripcion">
            ' . nl2br(mostrarPDF($paquete['Descripcion'])) . '
        </div>

        <!-- ACTIVIDADES -->

        <div class="seccion">
            04. Distribución de actividades
        </div>

        <table class="tabla">

            <thead>
                <tr>
                    <th width="12%" class="center">N.º</th>
                    <th width="63%">Actividad</th>
                    <th width="25%" class="center">Horas asignadas</th>
                </tr>
            </thead>

            <tbody>
                ' . $filasActividades . '
            </tbody>

        </table>

        <!-- RESUMEN -->

        <div class="seccion">
            05. Resumen de horas
        </div>

        <table class="resumen">

            <tr>

                <td>
                    <div class="resumen-titulo">
                        Esfuerzo del paquete
                    </div>

                    <div class="resumen-valor">
                        ' . formatoPDF($esfuerzo) . ' h
                    </div>
                </td>

                <td>
                    <div class="resumen-titulo">
                        Horas distribuidas
                    </div>

                    <div class="resumen-valor">
                        ' . formatoPDF($totalDistribuido) . ' h
                    </div>
                </td>

                <td>
                    <div class="resumen-titulo">
                        Diferencia
                    </div>

                    <div class="resumen-valor">
                        ' . formatoPDF($diferencia) . ' h
                    </div>
                </td>

            </tr>

        </table>

        <div class="estado"
             style="color: ' . $colorEstado . ';
                    background: ' . $fondoEstado . ';">

            Estado de distribución: ' . $estado . '

        </div>

        <!-- FIRMAS -->

        <table class="firmas">

            <tr>

                <td class="firma">
                    Solicitado por
                </td>

                <td class="firma">
                    Recibido por
                </td>

            </tr>

        </table>

        <!-- PIE DE PÁGINA -->

        <div class="pie">
            NOVACOMP | Documento generado el ' . escaparPDF($fechaGeneracion) . '
        </div>

    </body>
    </html>
    ';

    /*
    |--------------------------------------------------------------------------
    | GENERAR Y DESCARGAR PDF
    |--------------------------------------------------------------------------
    */

    $dompdf->loadHtml($html, 'UTF-8');

    $dompdf->render();

    $codigoArchivo = preg_replace(
        '/[^A-Za-z0-9_-]/',
        '_',
        (string)$paquete['Codigo_Paquete']
    );

    $nombreArchivo = 'Paquete_' . $codigoArchivo . '.pdf';

    $dompdf->stream(
        $nombreArchivo,
        ['Attachment' => true]
    );

    exit;

} catch (Throwable $e) {

    http_response_code(500);

    echo '
        <h2>Error al generar el PDF</h2>
        <p>' . escaparPDF($e->getMessage()) . '</p>
    ';

    exit;

}
