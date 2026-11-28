<?php



if (session_status() === PHP_SESSION_NONE) {

    session_start();

}



require_once 'conexion.php';



// Cargar nombres activos para Firma 1 y Firma 2 desde Item.

$stmtFirmas = $conexion->prepare("

    SELECT item_name

    FROM dbo.Item

    WHERE cod_service = 12

      AND cod_category = 1

      AND item_is_active = 1

    ORDER BY item_name ASC

");

$stmtFirmas->execute();

$nombresFirmas = $stmtFirmas->fetchAll(PDO::FETCH_COLUMN);



// Cargar nombres activos para PO desde Item.

$stmtPO = $conexion->prepare("

    SELECT item_name

    FROM dbo.Item

    WHERE cod_service = 12

      AND cod_category = 2

      AND item_is_active = 1

    ORDER BY item_name ASC

");

$stmtPO->execute();

$nombresPO = $stmtPO->fetchAll(PDO::FETCH_COLUMN);



// Cargar las OP existentes.

$stmtOP = $conexion->prepare("

    SELECT OP

    FROM dbo.OrdenesPedidoSprint

    ORDER BY OP ASC

");

$stmtOP->execute();

$ordenesPedido = $stmtOP->fetchAll(PDO::FETCH_COLUMN);





function escapar($valor) {

    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');

}





function redirigirArchivos($idSprint = '') {

    $url = 'archivos_sprint.php';



    if ($idSprint !== '' && ctype_digit((string)$idSprint)) {

        $url .= '?sprint=' . $idSprint;

    }



    header('Location: ' . $url);

    exit;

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





$mensaje = $_SESSION['mensaje_archivos'] ?? '';

$tipoMensaje = $_SESSION['tipo_mensaje_archivos'] ?? 'success';



unset(

    $_SESSION['mensaje_archivos'],

    $_SESSION['tipo_mensaje_archivos']

);



$datosFormularioError = $_SESSION['datos_archivos_error'] ?? null;

unset($_SESSION['datos_archivos_error']);



$abrirModalNuevo = false;

$abrirModalEditar = false;

$datosNuevo = [];

$datosEditar = [];





/*

 * -------------------------------------------------------------------------- *

 * Procesamiento de formularios

 * -------------------------------------------------------------------------- *

 */



if ($_SERVER['REQUEST_METHOD'] === 'POST') {



    $accion = $_POST['accion'] ?? '';

    $idSprintRedireccion = trim((string)($_POST['sprint_filtro'] ?? ''));



    try {



        if ($accion === 'guardar' || $accion === 'actualizar') {



            $idSprint = trim((string)($_POST['IdSprint'] ?? ''));

            $archivo = trim($_POST['Archivo'] ?? '');

            $firma1 = trim($_POST['Firma1'] ?? '');

            $firma2 = trim($_POST['Firma2'] ?? '');

            $po = trim($_POST['PO'] ?? '');

            $op = trim($_POST['OP'] ?? '');
            $facturado = trim($_POST['Facturado'] ?? 'No');



            $datosFormulario = [

                'IdSprint' => $idSprint,

                'Archivo' => $archivo,

                'Firma1' => $firma1,

                'Firma2' => $firma2,

                'PO' => $po,

                'OP' => $op,
                'Facturado' => $facturado
            ];



            if (!in_array($facturado, ['Sí', 'No'], true)) {
                throw new Exception('Seleccioná si el archivo está facturado o no.');
            }

            $idSprintRedireccion = $idSprint;



            if ($idSprint === '' || !ctype_digit($idSprint)) {

                throw new Exception('Seleccioná un sprint válido.');

            }



            if ($archivo === '') {

                throw new Exception('El nombre o la ruta del archivo es obligatorio.');

            }



            if (strlen($archivo) > 255) {

                throw new Exception('El nombre o la ruta del archivo no puede superar 255 caracteres.');

            }



            foreach ([

                'Firma1' => $firma1,

                'Firma2' => $firma2,

                'PO' => $po,

                'OP' => $op

            ] as $campo => $valor) {



                if (strlen($valor) > 100) {

                    throw new Exception(

                        "El campo $campo no puede superar 100 caracteres."

                    );

                }

            }



            // Verificar que los nombres seleccionados existan en Item.

            foreach ([

                'Firma 1' => [$firma1, $nombresFirmas],

                'Firma 2' => [$firma2, $nombresFirmas],

                'PO'      => [$po, $nombresPO]

            ] as $campo => [$valor, $permitidos]) {



                if ($valor !== '' && !in_array($valor, $permitidos, true)) {

                    throw new Exception("Seleccioná un nombre válido para $campo.");

                }

            }



            // Verificar que la OP seleccionada exista.

            if ($op !== '' && !in_array($op, $ordenesPedido, true)) {

                throw new Exception('Seleccioná una OP válida.');

            }



            // Verificar que el sprint exista.

            $stmtSprint = $conexion->prepare(

                "SELECT COUNT(*) FROM Sprints WHERE IdSprint = ?"

            );



            $stmtSprint->execute([(int)$idSprint]);



            if ((int)$stmtSprint->fetchColumn() === 0) {

                throw new Exception('El sprint seleccionado no existe.');

            }



            if ($accion === 'guardar') {



                $sql = "

                    INSERT INTO SprintArchivos

                        (IdSprint, Archivo, Firma1, Firma2, PO, OP, Facturado)
                    VALUES
                        (:IdSprint, :Archivo, :Firma1, :Firma2, :PO, :OP, :Facturado)

                ";



                $stmt = $conexion->prepare($sql);



                $stmt->execute([

                    ':IdSprint' => (int)$idSprint,

                    ':Archivo' => $archivo,

                    ':Firma1' => $firma1 !== '' ? $firma1 : null,

                    ':Firma2' => $firma2 !== '' ? $firma2 : null,

                    ':PO' => $po !== '' ? $po : null,

                    ':OP' => $op !== '' ? $op : null,
                    ':Facturado' => $facturado
                ]);



                $_SESSION['mensaje_archivos'] =

                    'El archivo se registró correctamente.';



            } else {



                $idArchivo = trim((string)($_POST['IdSprintArchivo'] ?? ''));



                if ($idArchivo === '' || !ctype_digit($idArchivo)) {

                    throw new Exception('El registro que intentás editar no es válido.');

                }



                $sql = "

                    UPDATE SprintArchivos

                    SET

                        IdSprint = :IdSprint,

                        Archivo = :Archivo,

                        Firma1 = :Firma1,

                        Firma2 = :Firma2,

                        PO = :PO,

                        OP = :OP,
                        Facturado = :Facturado
                    WHERE IdSprintArchivo = :IdSprintArchivo

                ";



                $stmt = $conexion->prepare($sql);



                $stmt->execute([

                    ':IdSprint' => (int)$idSprint,

                    ':Archivo' => $archivo,

                    ':Firma1' => $firma1 !== '' ? $firma1 : null,

                    ':Firma2' => $firma2 !== '' ? $firma2 : null,

                    ':PO' => $po !== '' ? $po : null,

                    ':OP' => $op !== '' ? $op : null,
                    ':Facturado' => $facturado,

                    ':IdSprintArchivo' => (int)$idArchivo

                ]);



                $_SESSION['mensaje_archivos'] =

                    'El registro se actualizó correctamente.';

            }



            $_SESSION['tipo_mensaje_archivos'] = 'success';



            // Conservar el filtro del sprint seleccionado.

            redirigirArchivos($idSprintRedireccion);

        }



        if ($accion === 'eliminar') {



            $idArchivo = trim((string)($_POST['IdSprintArchivo'] ?? ''));



            if ($idArchivo === '' || !ctype_digit($idArchivo)) {

                throw new Exception('El registro que intentás eliminar no es válido.');

            }



            $stmt = $conexion->prepare(

                "DELETE FROM SprintArchivos WHERE IdSprintArchivo = ?"

            );



            $stmt->execute([(int)$idArchivo]);



            $_SESSION['mensaje_archivos'] =

                'El registro se eliminó correctamente.';



            $_SESSION['tipo_mensaje_archivos'] = 'success';



            redirigirArchivos($idSprintRedireccion);

        }



    } catch (PDOException $e) {



        error_log('Error SQL en archivos_sprint.php: ' . $e->getMessage());



        $_SESSION['mensaje_archivos'] =

            'Ocurrió un error al procesar la operación en la base de datos.';



        $_SESSION['tipo_mensaje_archivos'] = 'error';



        if (isset($datosFormulario)) {

            $_SESSION['datos_archivos_error'] = [

                'accion' => $accion,

                'datos' => $datosFormulario,

                'id' => $_POST['IdSprintArchivo'] ?? ''

            ];

        }



        redirigirArchivos($idSprintRedireccion);



    } catch (Exception $e) {



        $_SESSION['mensaje_archivos'] = $e->getMessage();

        $_SESSION['tipo_mensaje_archivos'] = 'error';



        if (isset($datosFormulario)) {

            $_SESSION['datos_archivos_error'] = [

                'accion' => $accion,

                'datos' => $datosFormulario,

                'id' => $_POST['IdSprintArchivo'] ?? ''

            ];

        } else {

            error_log('Error en archivos_sprint.php: ' . $e->getMessage());

        }



        redirigirArchivos($idSprintRedireccion);

    }

}





/*

 * -------------------------------------------------------------------------- *

 * Cargar sprints

 * -------------------------------------------------------------------------- *

 */



$stmtSprints = $conexion->query("

    SELECT

        IdSprint,

        CodigoSprint,

        FechaInicio,

        FechaFin

    FROM Sprints

    ORDER BY CodigoSprint ASC

");



$sprints = $stmtSprints->fetchAll(PDO::FETCH_ASSOC);



$sprintsPorId = [];



foreach ($sprints as $sprint) {

    $sprintsPorId[(int)$sprint['IdSprint']] = $sprint;

}





/*

 * -------------------------------------------------------------------------- *

 * Filtro por sprint

 * -------------------------------------------------------------------------- *

 */



$filtroSprint = trim((string)($_GET['sprint'] ?? ''));



if (

    $filtroSprint !== '' &&

    (

        !ctype_digit($filtroSprint) ||

        !isset($sprintsPorId[(int)$filtroSprint])

    )

) {

    $filtroSprint = '';

}





/*

 * -------------------------------------------------------------------------- *

 * Cargar archivos

 * -------------------------------------------------------------------------- *

 */



$sqlArchivos = "

    SELECT

        A.IdSprintArchivo,

        A.IdSprint,

        A.Archivo,

        A.Firma1,

        A.Firma2,

        A.PO,

        A.OP,

        A.Facturado,

        S.CodigoSprint,

        S.FechaInicio,

        S.FechaFin

    FROM SprintArchivos A

    INNER JOIN Sprints S ON S.IdSprint = A.IdSprint

";



if ($filtroSprint !== '') {

    $sqlArchivos .= " WHERE A.IdSprint = :IdSprint ";

}



$sqlArchivos .= "

    ORDER BY A.IdSprintArchivo ASC

";



$stmtArchivos = $conexion->prepare($sqlArchivos);



if ($filtroSprint !== '') {

    $stmtArchivos->bindValue(':IdSprint', (int)$filtroSprint, PDO::PARAM_INT);

}



$stmtArchivos->execute();

$archivos = $stmtArchivos->fetchAll(PDO::FETCH_ASSOC);





/*

 * -------------------------------------------------------------------------- *

 * Recuperar formulario si hubo un error de validación

 * -------------------------------------------------------------------------- *

 */



if ($datosFormularioError !== null) {



    $datos = $datosFormularioError['datos'] ?? [];



    if (($datosFormularioError['accion'] ?? '') === 'actualizar') {



        $datosEditar = $datos;

        $datosEditar['IdSprintArchivo'] = $datosFormularioError['id'] ?? '';

        $abrirModalEditar = true;



    } else {



        $datosNuevo = $datos;

        $abrirModalNuevo = true;

    }

}



?>



<!DOCTYPE html>

<html lang="es">



<head>



    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">



    <title>Archivos de Sprints</title>



    <style>



        * {

            box-sizing: border-box;

        }



        body {

            margin: 0;

            padding: 30px;

            font-family: Arial, Helvetica, sans-serif;

            background: #f4f6f9;

            color: #263238;

        }



        .contenedor {

            max-width: 1250px;

            margin: 0 auto;

        }



        h1 {

            margin: 0 0 8px;

            color: #1f2937;

        }



        .subtitulo {

            margin: 0 0 25px;

            color: #64748b;

            font-size: 14px;

        }



        /* Paneles */

        .panel {

            background: #fff;

            border-radius: 12px;

            padding: 25px;

            margin-bottom: 25px;

            box-shadow: 0 3px 12px rgba(0, 0, 0, .06);

        }



        .encabezado-panel {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 15px;

        }



        .encabezado-panel h2 {

            margin: 0 0 8px;

            font-size: 20px;

            color: #1f2937;

        }



        .subtitulo-panel {

            margin: 0;

            color: #64748b;

            font-size: 14px;

        }



        /* Filtros */

        .barra-filtros {

            display: flex;

            align-items: end;

            gap: 14px;

            flex-wrap: wrap;

        }



        .campo-filtro {

            flex: 1;

            min-width: 230px;

        }



        label {

            display: block;

            margin-bottom: 7px;

            font-size: 14px;

            font-weight: bold;

            color: #374151;

        }



        input,

        select {

            width: 100%;

            min-width: 0;

            padding: 11px 12px;

            border: 1px solid #cbd5e1;

            border-radius: 7px;

            background: #fff;

            color: #263238;

            font-size: 14px;

            outline: none;

        }



        input:focus,

        select:focus {

            border-color: #2563eb;

            box-shadow: 0 0 0 3px rgba(37, 99, 235, .12);

        }



        /* Botones */

        .boton {

            display: inline-block;

            border: 0;

            border-radius: 7px;

            padding: 10px 15px;

            font-size: 14px;

            font-weight: bold;

            text-decoration: none;

            cursor: pointer;

            text-align: center;

            white-space: nowrap;

        }



        .boton-azul {

            background: #2563eb;

            color: #fff;

        }



        .boton-azul:hover {

            background: #1d4ed8;

        }



        .boton-gris {

            background: #e5e7eb;

            color: #374151;

        }



        .boton-gris:hover {

            background: #d1d5db;

        }



        .boton-amarillo {

            background: #e0ecff;

            color: #1d4ed8;

        }



        .boton-amarillo:hover {

            background: #bfdbfe;

        }



        .boton-rojo {

            background: #fee2e2;

            color: #b91c1c;

        }



        .boton-rojo:hover {

            background: #fecaca;

        }



        /* Tabla */

        .titulo-tabla {

            display: flex;

            justify-content: space-between;

            align-items: center;

            gap: 15px;

            margin-bottom: 18px;

        }



        .titulo-tabla h2 {

            margin: 0;

            font-size: 20px;

            color: #1f2937;

        }



        .contador {

            font-size: 14px;

            color: #64748b;

        }



        .tabla-contenedor {

            width: 100%;

            overflow-x: auto;

        }



        table {

            width: 100%;

            border-collapse: collapse;

            font-size: 14px;

        }



        th,

        td {

            padding: 13px 12px;

            border-bottom: 1px solid #e5e7eb;

            text-align: left;

            white-space: nowrap;

        }



        th {

            background: #f8fafc;

            color: #475569;

            font-weight: bold;

        }



        tbody tr:hover {

            background: #f8fafc;

        }



        .nombre-archivo {

            overflow-wrap: anywhere;

            min-width: 180px;

            max-width: 350px;

            white-space: normal;

        }



        .codigo-sprint {

            display: inline-block;

            padding: 5px 9px;

            background: #eff6ff;

            color: #1d4ed8;

            border-radius: 6px;

            font-weight: 600;

            white-space: nowrap;

        }



        .acciones {

            display: flex;

            gap: 7px;

            align-items: center;

        }



        .form-eliminar {

            margin: 0;

        }



        .vacio {

            text-align: center;

            padding: 25px;

            color: #64748b;

        }



        /* Mensajes */

        .alerta {

            padding: 13px 16px;

            margin-bottom: 20px;

            border-radius: 8px;

            font-size: 14px;

        }



        .alerta.success {

            color: #166534;

            background: #dcfce7;

            border: 1px solid #bbf7d0;

        }



        .alerta.error {

            color: #991b1b;

            background: #fee2e2;

            border: 1px solid #fecaca;

        }



        /* Modales */

        dialog {

            width: min(800px, calc(100% - 30px));

            max-width: 800px;

            max-height: 90vh;

            overflow-y: auto;

            padding: 25px;

            border: 0;

            border-radius: 14px;

            background: #fff;

            color: #263238;

            box-shadow: 0 15px 45px rgba(0, 0, 0, .25);

        }



        dialog::backdrop {

            background: rgba(15, 23, 42, .60);

        }



        .modal-encabezado {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 15px;

            margin-bottom: 22px;

        }



        .modal-encabezado h2 {

            margin: 0;

            color: #1f2937;

        }



        .cerrar-modal {

            display: inline-flex;

            align-items: center;

            justify-content: center;

            width: 36px;

            height: 36px;

            border: 0;

            border-radius: 7px;

            background: #f1f5f9;

            color: #334155;

            font-size: 24px;

            cursor: pointer;

        }



        .cerrar-modal:hover {

            background: #e2e8f0;

        }



        .modal-cuerpo {

            padding: 0;

        }



        .modal-cuerpo form {

            display: grid;

            grid-template-columns: repeat(2, minmax(0, 1fr));

            gap: 18px;

        }



        .rejilla-formulario {

            display: contents;

        }



        .campo {

            min-width: 0;

        }



        .campo-completo {

            grid-column: 1 / -1;

        }



        .ayuda {

            display: block;

            margin-top: 6px;

            font-size: 12px;

            color: #64748b;

        }



        .modal-pie {

            display: flex;

            grid-column: 2;

            align-self: end;

            justify-content: flex-end;

            gap: 10px;

            margin-top: 0;

        }



        /* Responsive */

        @media (max-width: 800px) {

            body {

                padding: 15px;

            }



            .panel {

                padding: 18px;

            }

        }



        @media (max-width: 520px) {

            .encabezado-panel {

                align-items: flex-start;

                flex-direction: column;

            }



            .modal-cuerpo form {

                grid-template-columns: 1fr;

            }



            .modal-pie {

                grid-column: 1;

                justify-content: flex-start;

            }



            .campo-completo {

                grid-column: auto;

            }



            dialog {

                padding: 18px;

            }



            .titulo-tabla {

                align-items: flex-start;

                flex-direction: column;

            }

        }



    </style>



</head>



<body>



<div class="contenedor">



    <header>



        <h1>Archivos de Sprints</h1>



        <p class="subtitulo">

            Administrá los archivos y responsables de cada sprint.

        </p>



    </header>



    <?php if ($mensaje !== ''): ?>



        <div class="alerta <?= escapar($tipoMensaje) ?>">

            <?= escapar($mensaje) ?>

        </div>



    <?php endif; ?>



    <!-- Panel de encabezado y registro -->

    <section class="panel">



        <div class="encabezado-panel">



            <div>



                <h2>Archivos registrados</h2>



                <p class="subtitulo-panel">

                    Consultá, registrá y administrá los archivos de cada sprint.

                </p>



            </div>



            <button type="button" class="boton boton-azul" id="btnNuevo">

                + Registrar archivo

            </button>



        </div>



        <br>



        <!-- Panel de filtros -->

        <form method="GET" action="archivos_sprint.php">



            <div class="barra-filtros">



                <div class="campo-filtro">



                    <label for="filtroSprint">Filtrar por sprint</label>



                    <select name="sprint" id="filtroSprint">



                        <option value="">Todos los sprints</option>



                        <?php foreach ($sprints as $sprint): ?>



                            <option

                                value="<?= (int)$sprint['IdSprint'] ?>"

                                <?= $filtroSprint !== '' &&

                                    (int)$filtroSprint === (int)$sprint['IdSprint']

                                    ? 'selected'

                                    : '' ?>

                            >

                                <?= escapar($sprint['CodigoSprint']) ?>

                                (<?= escapar(date('d/m/Y', strtotime($sprint['FechaInicio']))) ?>

                                al <?= escapar(date('d/m/Y', strtotime($sprint['FechaFin']))) ?>)

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <button type="submit" class="boton boton-azul">

                    Filtrar

                </button>



                <a href="archivos_sprint.php" class="boton boton-gris">

                    Limpiar filtro

                </a>



            </div>



        </form>



    </section>



    <!-- Panel de tabla -->

    <section class="panel">



        <div class="titulo-tabla">



            <h2>Listado de archivos</h2>



            <span class="contador">

                <?= count($archivos) ?>

                <?= count($archivos) === 1 ? 'registro' : 'registros' ?>

            </span>



        </div>



        <div class="tabla-contenedor">



            <table>



                <thead>



                    <tr>

                        <th>ID</th>

                        <th>Sprint</th>

                        <th>Archivo / ruta</th>

                        <th>Firma 1</th>

                        <th>Firma 2</th>

                        <th>PO</th>

                        <th>OP</th>

                        <th>Facturado</th>

                        <th>Acciones</th>

                    </tr>



                </thead>



                <tbody>



                <?php if (count($archivos) > 0): ?>



                    <?php foreach ($archivos as $archivo): ?>



                        <tr>



                            <td><?= (int)$archivo['IdSprintArchivo'] ?></td>



                            <td>

                                <span class="codigo-sprint">

                                    <?= escapar($archivo['CodigoSprint']) ?>

                                </span>

                            </td>



                            <td class="nombre-archivo">

                                <?= escapar($archivo['Archivo']) ?>

                            </td>



                            <td><?= escapar($archivo['Firma1'] ?: '—') ?></td>

                            <td><?= escapar($archivo['Firma2'] ?: '—') ?></td>

                            <td><?= escapar($archivo['PO'] ?: '—') ?></td>

                            <td><?= escapar($archivo['OP'] ?: '—') ?></td>
                            <td><?= escapar($archivo['Facturado'] ?? 'No') ?></td>

                            <td>



                                <div class="acciones">



                                    <button

                                        type="button"

                                        class="boton boton-amarillo btnEditar"

                                        data-id="<?= (int)$archivo['IdSprintArchivo'] ?>"

                                        data-sprint="<?= (int)$archivo['IdSprint'] ?>"

                                        data-archivo="<?= escapar($archivo['Archivo']) ?>"

                                        data-firma1="<?= escapar($archivo['Firma1']) ?>"

                                        data-firma2="<?= escapar($archivo['Firma2']) ?>"

                                        data-po="<?= escapar($archivo['PO']) ?>"

                                        data-op="<?= escapar($archivo['OP']) ?>"
                                        data-facturado="<?= escapar($archivo['Facturado'] ?? 'No') ?>"

                                    >

                                        Editar

                                    </button>



                                    <form

                                        method="POST"

                                        class="form-eliminar"

                                        onsubmit="return confirm('¿Seguro que deseás eliminar este registro?');"

                                    >



                                        <input

                                            type="hidden"

                                            name="accion"

                                            value="eliminar"

                                        >



                                        <input

                                            type="hidden"

                                            name="IdSprintArchivo"

                                            value="<?= (int)$archivo['IdSprintArchivo'] ?>"

                                        >



                                        <input

                                            type="hidden"

                                            name="sprint_filtro"

                                            value="<?= escapar($filtroSprint) ?>"

                                        >



                                        <button

                                            type="submit"

                                            class="boton boton-rojo"

                                        >

                                            Eliminar

                                        </button>



                                    </form>



                                </div>



                            </td>



                        </tr>



                    <?php endforeach; ?>



                <?php else: ?>



                    <tr>



                        <td colspan="9" class="vacio">



                            No hay archivos registrados

                            <?= $filtroSprint !== ''

                                ? 'para este sprint.'

                                : 'todavía.' ?>



                        </td>



                    </tr>



                <?php endif; ?>



                </tbody>



            </table>



        </div>



    </section>



</div>





<!-- Modal para registrar -->

<dialog id="modalNuevo">



    <div class="modal-encabezado">



        <h2>Registrar archivo</h2>



        <button

            type="button"

            class="cerrar-modal"

            data-cerrar="modalNuevo"

            aria-label="Cerrar"

        >&times;</button>



    </div>



    <div class="modal-cuerpo">



        <form method="POST" id="formNuevo">



            <input type="hidden" name="accion" value="guardar">



            <input

                type="hidden"

                name="sprint_filtro"

                value="<?= escapar($filtroSprint) ?>"

            >



            <div class="rejilla-formulario">



                <div class="campo campo-completo">



                    <label for="nuevoSprint">Sprint *</label>



                    <select name="IdSprint" id="nuevoSprint" required>



                        <option value="">Seleccioná un sprint</option>



                        <?php foreach ($sprints as $sprint): ?>



                            <option

                                value="<?= (int)$sprint['IdSprint'] ?>"

                                <?= (string)($datosNuevo['IdSprint'] ?? $filtroSprint)

                                    === (string)$sprint['IdSprint']

                                    ? 'selected'

                                    : '' ?>

                            >

                                <?= escapar($sprint['CodigoSprint']) ?>

                                (<?= escapar(date('d/m/Y', strtotime($sprint['FechaInicio']))) ?>

                                al <?= escapar(date('d/m/Y', strtotime($sprint['FechaFin']))) ?>)

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <div class="campo campo-completo">



                    <label for="nuevoArchivo">Nombre o ruta del archivo *</label>



                    <input

                        type="text"

                        name="Archivo"

                        id="nuevoArchivo"

                        maxlength="255"

                        required

                        placeholder="Ej. documentos/sprint-01.xlsx"

                        value="<?= escapar($datosNuevo['Archivo'] ?? '') ?>"

                    >



                    <span class="ayuda">

                        Se guarda el texto de la ruta o del nombre, no el archivo físico.

                    </span>



                </div>



                <div class="campo">



                    <label for="nuevoFirma1">Firma 1</label>



                    <select name="Firma1" id="nuevoFirma1">



                        <option value="">Seleccioná un nombre</option>



                        <?php foreach ($nombresFirmas as $nombre): ?>



                            <option

                                value="<?= escapar($nombre) ?>"

                                <?= ($datosNuevo['Firma1'] ?? '') === $nombre ? 'selected' : '' ?>

                            >

                                <?= escapar($nombre) ?>

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <div class="campo">



                    <label for="nuevoFirma2">Firma 2</label>



                    <select name="Firma2" id="nuevoFirma2">



                        <option value="">Seleccioná un nombre</option>



                        <?php foreach ($nombresFirmas as $nombre): ?>



                            <option

                                value="<?= escapar($nombre) ?>"

                                <?= ($datosNuevo['Firma2'] ?? '') === $nombre ? 'selected' : '' ?>

                            >

                                <?= escapar($nombre) ?>

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <div class="campo">



                    <label for="nuevoPO">PO</label>



                    <select name="PO" id="nuevoPO">



                        <option value="">Seleccioná un nombre</option>



                        <?php foreach ($nombresPO as $nombre): ?>



                            <option

                                value="<?= escapar($nombre) ?>"

                                <?= ($datosNuevo['PO'] ?? '') === $nombre ? 'selected' : '' ?>

                            >

                                <?= escapar($nombre) ?>

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <div class="campo">



                    <label for="nuevoOP">OP</label>



                    <select name="OP" id="nuevoOP">



                        <option value="">Seleccioná una OP</option>



                        <?php foreach ($ordenesPedido as $orden): ?>



                            <option

                                value="<?= escapar($orden) ?>"

                                <?= ($datosNuevo['OP'] ?? '') === $orden ? 'selected' : '' ?>

                            >

                                <?= escapar($orden) ?>

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                            <div class="campo">
                    <label for="nuevoFacturado">Facturado</label>
                    <select name="Facturado" id="nuevoFacturado" required>
                        <option value="No" <?= ($datosNuevo['Facturado'] ?? 'No') === 'No' ? 'selected' : '' ?>>No</option>
                        <option value="Sí" <?= ($datosNuevo['Facturado'] ?? 'No') === 'Sí' ? 'selected' : '' ?>>Sí</option>
                    </select>
                </div>



            </div>



            <div class="modal-pie">



                <button

                    type="button"

                    class="boton boton-gris"

                    data-cerrar="modalNuevo"

                >

                    Cancelar

                </button>



                <button type="submit" class="boton boton-azul">

                    Guardar archivo

                </button>



            </div>



        </form>



    </div>



</dialog>





<!-- Modal para editar -->

<dialog id="modalEditar">



    <div class="modal-encabezado">



        <h2>Editar archivo</h2>



        <button

            type="button"

            class="cerrar-modal"

            data-cerrar="modalEditar"

            aria-label="Cerrar"

        >&times;</button>



    </div>



    <div class="modal-cuerpo">



        <form method="POST" id="formEditar">



            <input type="hidden" name="accion" value="actualizar">



            <input

                type="hidden"

                name="IdSprintArchivo"

                id="editarIdArchivo"

            >



            <input

                type="hidden"

                name="sprint_filtro"

                value="<?= escapar($filtroSprint) ?>"

            >



            <div class="rejilla-formulario">



                <div class="campo campo-completo">



                    <label for="editarSprint">Sprint *</label>



                    <select name="IdSprint" id="editarSprint" required>



                        <option value="">Seleccioná un sprint</option>



                        <?php foreach ($sprints as $sprint): ?>



                            <option value="<?= (int)$sprint['IdSprint'] ?>">



                                <?= escapar($sprint['CodigoSprint']) ?>



                                (<?= escapar($sprint['FechaInicio']) ?>

                                al <?= escapar($sprint['FechaFin']) ?>)



                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <div class="campo campo-completo">



                    <label for="editarArchivo">Nombre o ruta del archivo *</label>



                    <input

                        type="text"

                        name="Archivo"

                        id="editarArchivo"

                        maxlength="255"

                        required

                    >



                </div>



                <div class="campo">



                    <label for="editarFirma1">Firma 1</label>



                    <select name="Firma1" id="editarFirma1">



                        <option value="">Seleccioná un nombre</option>



                        <?php foreach ($nombresFirmas as $nombre): ?>



                            <option value="<?= escapar($nombre) ?>">

                                <?= escapar($nombre) ?>

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <div class="campo">



                    <label for="editarFirma2">Firma 2</label>



                    <select name="Firma2" id="editarFirma2">



                        <option value="">Seleccioná un nombre</option>



                        <?php foreach ($nombresFirmas as $nombre): ?>



                            <option value="<?= escapar($nombre) ?>">

                                <?= escapar($nombre) ?>

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <div class="campo">



                    <label for="editarPO">PO</label>



                    <select name="PO" id="editarPO">



                        <option value="">Seleccioná un nombre</option>



                        <?php foreach ($nombresPO as $nombre): ?>



                            <option value="<?= escapar($nombre) ?>">

                                <?= escapar($nombre) ?>

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                <div class="campo">



                    <label for="editarOP">OP</label>



                    <select name="OP" id="editarOP">



                        <option value="">Seleccioná una OP</option>



                        <?php foreach ($ordenesPedido as $orden): ?>



                            <option value="<?= escapar($orden) ?>">

                                <?= escapar($orden) ?>

                            </option>



                        <?php endforeach; ?>



                    </select>



                </div>



                            <div class="campo">
                    <label for="editarFacturado">Facturado</label>
                    <select name="Facturado" id="editarFacturado" required>
                        <option value="No">No</option>
                        <option value="Sí">Sí</option>
                    </select>
                </div>



            </div>



            <div class="modal-pie">



                <button

                    type="button"

                    class="boton boton-gris"

                    data-cerrar="modalEditar"

                >

                    Cancelar

                </button>



                <button type="submit" class="boton boton-azul">

                    Guardar cambios

                </button>



            </div>



        </form>



    </div>



</dialog>





<script>



    const modalNuevo = document.getElementById('modalNuevo');

    const modalEditar = document.getElementById('modalEditar');



    document.getElementById('btnNuevo').addEventListener('click', function () {

        modalNuevo.showModal();

    });



    document.querySelectorAll('[data-cerrar]').forEach(function (boton) {



        boton.addEventListener('click', function () {



            const modal = document.getElementById(

                this.getAttribute('data-cerrar')

            );



            if (modal) {

                modal.close();

            }



        });



    });



    document.querySelectorAll('.btnEditar').forEach(function (boton) {



        boton.addEventListener('click', function () {



            document.getElementById('editarIdArchivo').value =

                this.dataset.id || '';



            document.getElementById('editarSprint').value =

                this.dataset.sprint || '';



            document.getElementById('editarArchivo').value =

                this.dataset.archivo || '';



            document.getElementById('editarFirma1').value =

                this.dataset.firma1 || '';



            document.getElementById('editarFirma2').value =

                this.dataset.firma2 || '';



            document.getElementById('editarPO').value =

                this.dataset.po || '';



            document.getElementById('editarOP').value =

                this.dataset.op || '';

            document.getElementById('editarFacturado').value =

                this.dataset.facturado || 'No';



            modalEditar.showModal();



        });



    });





    <?php if ($abrirModalNuevo): ?>



        modalNuevo.showModal();



    <?php endif; ?>





    <?php if ($abrirModalEditar): ?>



        document.getElementById('editarIdArchivo').value =

            <?= json_encode((string)($datosEditar['IdSprintArchivo'] ?? '')) ?>;



        document.getElementById('editarSprint').value =

            <?= json_encode((string)($datosEditar['IdSprint'] ?? '')) ?>;



        document.getElementById('editarArchivo').value =

            <?= json_encode((string)($datosEditar['Archivo'] ?? '')) ?>;



        document.getElementById('editarFirma1').value =

            <?= json_encode((string)($datosEditar['Firma1'] ?? '')) ?>;



        document.getElementById('editarFirma2').value =

            <?= json_encode((string)($datosEditar['Firma2'] ?? '')) ?>;



        document.getElementById('editarPO').value =

            <?= json_encode((string)($datosEditar['PO'] ?? '')) ?>;



        document.getElementById('editarOP').value =

            <?= json_encode((string)($datosEditar['OP'] ?? '')) ?>;

        document.getElementById('editarFacturado').value =

            <?= json_encode((string)($datosEditar['Facturado'] ?? 'No')) ?>;



        modalEditar.showModal();



    <?php endif; ?>



</script>



</body>

</html>