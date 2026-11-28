<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'conexion.php';

/* =========================================
   VARIABLES INICIALES
========================================= */
$mensaje = '';
$tipoMensaje = '';
$datosNuevo = [];
$datosEditar = null;
$abrirModalNuevoConError = false;
$abrirModalConError = false;

$meses = [
    'Enero', 'Febrero', 'Marzo', 'Abril',
    'Mayo', 'Junio', 'Julio', 'Agosto',
    'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'
];

/* =========================================
   PROCESAR FORMULARIOS POST
========================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $estadoExito = null;
    $mensajeError = '';

    $datosFormulario = [
        'IdSprint' => $_POST['IdSprint'] ?? '',
        'CodigoSprint' => trim($_POST['CodigoSprint'] ?? ''),
        'FechaInicio' => $_POST['FechaInicio'] ?? '',
        'FechaFin' => $_POST['FechaFin'] ?? '',
        'FeriadosAConsiderar' => trim(
            $_POST['FeriadosAConsiderar'] ?? ''
        ),
        'DiasEfectivos' => trim($_POST['DiasEfectivos'] ?? ''),
        'MesOperacion' => trim($_POST['MesOperacion'] ?? ''),
        'Anio' => trim($_POST['Anio'] ?? '')
    ];

    try {
        /* =====================================
           REGISTRAR O ACTUALIZAR
        ===================================== */
        if ($accion === 'guardar' || $accion === 'actualizar') {
            $codigo = $datosFormulario['CodigoSprint'];
            $fechaInicio = $datosFormulario['FechaInicio'];
            $fechaFin = $datosFormulario['FechaFin'];
            $feriadosTexto = $datosFormulario['FeriadosAConsiderar'];
            $diasTexto = $datosFormulario['DiasEfectivos'];
            $mes = $datosFormulario['MesOperacion'];
            $anioTexto = $datosFormulario['Anio'];

            if (
                $codigo === '' ||
                strlen($codigo) > 10 ||
                $fechaInicio === '' ||
                $fechaFin === '' ||
                $diasTexto === '' ||
                !in_array($mes, $meses, true) ||
                !preg_match('/^\d{4}$/', $anioTexto) ||
                !ctype_digit($diasTexto) ||
                (
                    $feriadosTexto !== '' &&
                    !ctype_digit($feriadosTexto)
                )
            ) {
                throw new Exception(
                    'Completa correctamente todos los campos obligatorios.'
                );
            }

            $inicio = DateTime::createFromFormat(
                '!Y-m-d',
                $fechaInicio
            );

            $fin = DateTime::createFromFormat(
                '!Y-m-d',
                $fechaFin
            );

            if (
                !$inicio ||
                $inicio->format('Y-m-d') !== $fechaInicio ||
                !$fin ||
                $fin->format('Y-m-d') !== $fechaFin
            ) {
                throw new Exception('Las fechas ingresadas no son válidas.');
            }

            if ($fin < $inicio) {
                throw new Exception(
                    'La fecha final no puede ser anterior a la inicial.'
                );
            }

            $dias = (int)$diasTexto;
            $anio = (int)$anioTexto;

            $feriados = $feriadosTexto === ''
                ? null
                : (int)$feriadosTexto;

            if (
                $dias < 0 ||
                $anio < 1 ||
                $anio > 32767 ||
                ($feriados !== null && $feriados < 0)
            ) {
                throw new Exception(
                    'Revisa el año, los días efectivos y los feriados.'
                );
            }

            if ($accion === 'guardar') {
                $sql = "
                    INSERT INTO Sprints (
                        CodigoSprint,
                        FechaInicio,
                        FechaFin,
                        FeriadosAConsiderar,
                        DiasEfectivos,
                        MesOperacion,
                        [Año]
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ";

                $stmt = $conexion->prepare($sql);

                $stmt->execute([
                    $codigo,
                    $fechaInicio,
                    $fechaFin,
                    $feriados,
                    $dias,
                    $mes,
                    $anio
                ]);

                $estadoExito = 'creado';

            } else {
                $idSprint = filter_var(
                    $datosFormulario['IdSprint'],
                    FILTER_VALIDATE_INT
                );

                if (!$idSprint || $idSprint < 1) {
                    throw new Exception(
                        'El sprint seleccionado no es válido.'
                    );
                }

                $sql = "
                    UPDATE Sprints
                    SET
                        CodigoSprint = ?,
                        FechaInicio = ?,
                        FechaFin = ?,
                        FeriadosAConsiderar = ?,
                        DiasEfectivos = ?,
                        MesOperacion = ?,
                        [Año] = ?
                    WHERE IdSprint = ?
                ";

                $stmt = $conexion->prepare($sql);

                $stmt->execute([
                    $codigo,
                    $fechaInicio,
                    $fechaFin,
                    $feriados,
                    $dias,
                    $mes,
                    $anio,
                    $idSprint
                ]);

                $estadoExito = 'actualizado';
            }

        /* =====================================
           ELIMINAR
        ===================================== */
        } elseif ($accion === 'eliminar') {
            $idSprint = filter_var(
                $_POST['IdSprint'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$idSprint || $idSprint < 1) {
                throw new Exception(
                    'El sprint seleccionado no es válido.'
                );
            }

            $stmt = $conexion->prepare(
                'DELETE FROM Sprints WHERE IdSprint = ?'
            );

            $stmt->execute([$idSprint]);

            $estadoExito = 'eliminado';
        }

    } catch (PDOException $e) {
        error_log($e->getMessage());

        if (
            $e->getCode() === '23000' ||
            $e->getCode() === '23505'
        ) {
            $mensajeError =
                'No se pudo completar la operación. '
                . 'El código puede estar repetido o el sprint '
                . 'puede tener registros relacionados.';
        } else {
            $mensajeError =
                'Ocurrió un error al comunicarse con la base de datos.';
        }

    } catch (Exception $e) {
        $mensajeError = $e->getMessage();
    }

    /* =========================================
       REDIRECCIÓN DESPUÉS DEL ÉXITO
    ========================================= */
    if ($estadoExito !== null) {
        $mensajesExito = [
            'creado' => 'Sprint registrado correctamente.',
            'actualizado' => 'Sprint actualizado correctamente.',
            'eliminado' => 'Sprint eliminado correctamente.'
        ];

        $_SESSION['mensaje_sprint'] =
            $mensajesExito[$estadoExito];

        $_SESSION['tipo_mensaje_sprint'] = 'exito';

        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    /* =========================================
       REDIRECCIÓN SI HAY UN ERROR
       Se conservan los datos en la sesión.
    ========================================= */
    if ($mensajeError !== '') {
        $_SESSION['mensaje_sprint'] = $mensajeError;
        $_SESSION['tipo_mensaje_sprint'] = 'error';

        $_SESSION['formulario_sprint_error'] = [
            'accion' => $accion,
            'datos' => $datosFormulario
        ];

        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    /* Evita volver a mostrar la página con un POST desconocido. */
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

/* =========================================
   RECUPERAR MENSAJE DESPUÉS DE REDIRECCIÓN
========================================= */
if (isset($_SESSION['mensaje_sprint'])) {
    $mensaje = $_SESSION['mensaje_sprint'];
    $tipoMensaje = $_SESSION['tipo_mensaje_sprint'] ?? 'exito';

    unset($_SESSION['mensaje_sprint']);
    unset($_SESSION['tipo_mensaje_sprint']);
}

/* =========================================
   RECUPERAR FORMULARIO SI HUBO UN ERROR
========================================= */
if (isset($_SESSION['formulario_sprint_error'])) {
    $errorFormulario = $_SESSION['formulario_sprint_error'];

    unset($_SESSION['formulario_sprint_error']);

    $datosRecuperados = $errorFormulario['datos'] ?? [];

    if (($errorFormulario['accion'] ?? '') === 'guardar') {
        $datosNuevo = $datosRecuperados;
        $abrirModalNuevoConError = true;
    }

    if (($errorFormulario['accion'] ?? '') === 'actualizar') {
        $datosEditar = $datosRecuperados;
        $abrirModalConError = true;
    }
}

/* =========================================
   CONSULTAR SPRINTS
========================================= */
$stmt = $conexion->query("
    SELECT *
    FROM Sprints
    ORDER BY CodigoSprint ASC
");

$sprints = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================================
   FUNCIÓN PARA ESCAPAR TEXTO
========================================= */
function h($valor) {
    return htmlspecialchars(
        (string)($valor ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Administrar sprints</title>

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
        }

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
        }

        .subtitulo-panel {
            margin: 0;
            color: #64748b;
            font-size: 14px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
        }

        .campo {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .campo label {
            font-size: 14px;
            font-weight: bold;
            color: #374151;
        }

        .campo input,
        .campo select {
            width: 100%;
            min-width: 0;
            padding: 11px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            background: #fff;
            font-size: 14px;
        }

        .campo input:focus,
        .campo select:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .12);
        }

        .acciones-formulario {
            margin-top: 22px;
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .boton {
            display: inline-block;
            border: none;
            border-radius: 7px;
            padding: 10px 15px;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
            cursor: pointer;
            text-align: center;
        }

        .boton-primario {
            background: #2563eb;
            color: white;
        }

        .boton-primario:hover {
            background: #1d4ed8;
        }

        .boton-editar {
            background: #e0ecff;
            color: #1d4ed8;
        }

        .boton-cancelar {
            background: #e5e7eb;
            color: #374151;
        }

        .boton-eliminar {
            background: #fee2e2;
            color: #b91c1c;
        }

        .mensaje {
            padding: 13px 16px;
            margin-bottom: 20px;
            border-radius: 8px;
        }

        .mensaje.exito {
            color: #166534;
            background: #dcfce7;
            border: 1px solid #bbf7d0;
        }

        .mensaje.error {
            color: #991b1b;
            background: #fee2e2;
            border: 1px solid #fecaca;
        }

        .tabla-contenedor {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }

        th, td {
            padding: 13px 12px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            white-space: nowrap;
        }

        th {
            background: #f8fafc;
            color: #475569;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        .acciones-tabla {
            display: flex;
            align-items: center;
            gap: 7px;
        }

        .form-eliminar {
            margin: 0;
        }

        .sin-datos {
            padding: 25px;
            text-align: center;
            color: #64748b;
        }

        /* BUSCADOR DE SPRINTS */
        .buscador-sprints {
            margin-bottom: 20px;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
        }

        .buscador-sprints input {
            width: 100%;
            max-width: 400px;
            padding: 11px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            font-size: 14px;
        }

        .resultado-busqueda {
            margin-top: 8px;
            color: #64748b;
            font-size: 13px;
            text-align: right;
            width: 100%;
            max-width: 400px;
        }

        /* MODALES NATIVOS */
        dialog {
            width: min(800px, calc(100% - 30px));
            max-width: 800px;
            max-height: 90vh;
            padding: 25px;
            border: none;
            border-radius: 14px;
            background: white;
            color: #263238;
            box-shadow: 0 15px 45px rgba(0, 0, 0, .25);
            overflow-y: auto;
        }

        dialog::backdrop {
            background: rgba(15, 23, 42, .60);
        }

        .modal-cabecera {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-bottom: 22px;
        }

        .modal-cabecera h2 {
            margin: 0;
        }

        .cerrar-modal {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            border: none;
            border-radius: 7px;
            background: #f1f5f9;
            color: #334155;
            font-size: 24px;
            cursor: pointer;
        }

        @media (max-width: 800px) {
            body {
                padding: 15px;
            }

            .form-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .panel {
                padding: 18px;
            }
        }

        @media (max-width: 520px) {
            .form-grid {
                grid-template-columns: 1fr;
            }

            .encabezado-panel {
                align-items: flex-start;
                flex-direction: column;
            }

            dialog {
                padding: 18px;
            }
        }
    </style>
</head>

<body>
<div class="contenedor">

    <h1>Administración de sprints</h1>

    <p class="subtitulo">
        Registra, consulta y administra los sprints de operación.
    </p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= h($tipoMensaje) ?>">
            <?= h($mensaje) ?>
        </div>
    <?php endif; ?>

    <!-- ENCABEZADO Y BOTÓN PARA REGISTRAR -->
    <section class="panel">
        <div class="encabezado-panel">
            <div>
                <h2>Sprints registrados</h2>
                <p class="subtitulo-panel">
                    Consulta y administra los periodos de trabajo.
                </p>
            </div>

            <button
                type="button"
                class="boton boton-primario"
                id="abrirModalNuevo"
            >
                + Nuevo sprint
            </button>
        </div>
    </section>

    <!-- TABLA DE SPRINTS -->
    <section class="panel">

        <!-- BUSCADOR -->
        <div class="buscador-sprints">
            <input
                type="text"
                id="buscarSprint"
                placeholder="Buscar por sprint, mes, año o fecha..."
                autocomplete="off"
            >

            <div class="resultado-busqueda" id="resultadoBusqueda">
                Mostrando <?= count($sprints) ?> sprints.
            </div>
        </div>

        <div class="tabla-contenedor">
            <table>
                <thead>
                    <tr>
                        <th>Sprint</th>
                        <th>Inicio</th>
                        <th>Fin</th>
                        <th>Feriados</th>
                        <th>Días efectivos</th>
                        <th>Mes</th>
                        <th>Año</th>
                        <th>Acciones</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (count($sprints) > 0): ?>
                    <?php foreach ($sprints as $sprint): ?>
                        <tr>
                            <td><?= h($sprint['CodigoSprint']) ?></td>
                            <td><?= h(date('d/m/Y', strtotime($sprint['FechaInicio']))) ?></td>
                            <td><?= h(date('d/m/Y', strtotime($sprint['FechaFin']))) ?></td>
                            <td><?= h($sprint['FeriadosAConsiderar'] ?? '—') ?></td>
                            <td><?= h($sprint['DiasEfectivos']) ?></td>
                            <td><?= h($sprint['MesOperacion']) ?></td>
                            <td><?= h($sprint['Año']) ?></td>

                            <td>
                                <div class="acciones-tabla">
                                    <button
                                        type="button"
                                        class="boton boton-editar btn-abrir-edicion"
                                        data-id="<?= (int)$sprint['IdSprint'] ?>"
                                        data-codigo="<?= h($sprint['CodigoSprint']) ?>"
                                        data-inicio="<?= h(substr((string)$sprint['FechaInicio'], 0, 10)) ?>"
                                        data-fin="<?= h(substr((string)$sprint['FechaFin'], 0, 10)) ?>"
                                        data-feriados="<?= h($sprint['FeriadosAConsiderar']) ?>"
                                        data-dias="<?= h($sprint['DiasEfectivos']) ?>"
                                        data-mes="<?= h($sprint['MesOperacion']) ?>"
                                        data-anio="<?= h($sprint['Año']) ?>"
                                    >
                                        Editar
                                    </button>

                                    <form
                                        class="form-eliminar"
                                        method="POST"
                                        onsubmit="return confirm('¿Seguro que deseas eliminar este sprint?');"
                                    >
                                        <input
                                            type="hidden"
                                            name="accion"
                                            value="eliminar"
                                        >

                                        <input
                                            type="hidden"
                                            name="IdSprint"
                                            value="<?= (int)$sprint['IdSprint'] ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="boton boton-eliminar"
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
                        <td colspan="8" class="sin-datos">
                            Todavía no hay sprints registrados.
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<!-- =====================================
     MODAL PARA REGISTRAR
====================================== -->
<dialog id="modalNuevo">
    <div class="modal-cabecera">
        <h2>Registrar sprint</h2>

        <button
            type="button"
            class="cerrar-modal"
            id="cerrarModalNuevo"
            aria-label="Cerrar modal"
        >
            &times;
        </button>
    </div>

    <form method="POST">
        <input type="hidden" name="accion" value="guardar">

        <div class="form-grid">
            <div class="campo">
                <label for="NuevoCodigoSprint">Sprint *</label>
                <input
                    type="text"
                    id="NuevoCodigoSprint"
                    name="CodigoSprint"
                    maxlength="10"
                    placeholder="Ej. SPR-001"
                    required
                    value="<?= h($datosNuevo['CodigoSprint'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="NuevoFechaInicio">Fecha de inicio *</label>
                <input
                    type="date"
                    id="NuevoFechaInicio"
                    name="FechaInicio"
                    required
                    value="<?= h($datosNuevo['FechaInicio'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="NuevoFechaFin">Fecha final *</label>
                <input
                    type="date"
                    id="NuevoFechaFin"
                    name="FechaFin"
                    required
                    value="<?= h($datosNuevo['FechaFin'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="NuevoFeriados">Feriados a considerar</label>
                <input
                    type="number"
                    id="NuevoFeriados"
                    name="FeriadosAConsiderar"
                    min="0"
                    step="1"
                    value="<?= h($datosNuevo['FeriadosAConsiderar'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="NuevoDias">Días efectivos *</label>
                <input
                    type="number"
                    id="NuevoDias"
                    name="DiasEfectivos"
                    min="0"
                    step="1"
                    required
                    value="<?= h($datosNuevo['DiasEfectivos'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="NuevoMes">Mes de operación *</label>
                <select id="NuevoMes" name="MesOperacion" required>
                    <option value="">Selecciona un mes</option>

                    <?php foreach ($meses as $nombreMes): ?>
                        <option
                            value="<?= h($nombreMes) ?>"
                            <?= (
                                ($datosNuevo['MesOperacion'] ?? '') === $nombreMes
                            ) ? 'selected' : '' ?>
                        >
                            <?= h($nombreMes) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="campo">
                <label for="NuevoAnio">Año *</label>
                <input
                    type="number"
                    id="NuevoAnio"
                    name="Anio"
                    min="1"
                    max="32767"
                    step="1"
                    required
                    value="<?= h($datosNuevo['Anio'] ?? date('Y')) ?>"
                >
            </div>
        </div>

        <div class="acciones-formulario">
            <button type="submit" class="boton boton-primario">
                Registrar sprint
            </button>

            <button
                type="button"
                class="boton boton-cancelar"
                id="cancelarModalNuevo"
            >
                Cancelar
            </button>
        </div>
    </form>
</dialog>

<!-- =====================================
     MODAL PARA EDITAR
====================================== -->
<dialog id="modalEditar">
    <div class="modal-cabecera">
        <h2>Editar sprint</h2>

        <button
            type="button"
            class="cerrar-modal"
            id="cerrarModal"
            aria-label="Cerrar modal"
        >
            &times;
        </button>
    </div>

    <form method="POST">
        <input type="hidden" name="accion" value="actualizar">

        <input
            type="hidden"
            name="IdSprint"
            id="EditarIdSprint"
            value="<?= h($datosEditar['IdSprint'] ?? '') ?>"
        >

        <div class="form-grid">
            <div class="campo">
                <label for="EditarCodigoSprint">Sprint *</label>
                <input
                    type="text"
                    id="EditarCodigoSprint"
                    name="CodigoSprint"
                    maxlength="10"
                    required
                    value="<?= h($datosEditar['CodigoSprint'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="EditarFechaInicio">Fecha de inicio *</label>
                <input
                    type="date"
                    id="EditarFechaInicio"
                    name="FechaInicio"
                    required
                    value="<?= h($datosEditar['FechaInicio'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="EditarFechaFin">Fecha final *</label>
                <input
                    type="date"
                    id="EditarFechaFin"
                    name="FechaFin"
                    required
                    value="<?= h($datosEditar['FechaFin'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="EditarFeriados">Feriados a considerar</label>
                <input
                    type="number"
                    id="EditarFeriados"
                    name="FeriadosAConsiderar"
                    min="0"
                    step="1"
                    value="<?= h($datosEditar['FeriadosAConsiderar'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="EditarDias">Días efectivos *</label>
                <input
                    type="number"
                    id="EditarDias"
                    name="DiasEfectivos"
                    min="0"
                    step="1"
                    required
                    value="<?= h($datosEditar['DiasEfectivos'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="EditarMes">Mes de operación *</label>
                <select id="EditarMes" name="MesOperacion" required>
                    <option value="">Selecciona un mes</option>

                    <?php foreach ($meses as $nombreMes): ?>
                        <option
                            value="<?= h($nombreMes) ?>"
                            <?= (
                                ($datosEditar['MesOperacion'] ?? '') === $nombreMes
                            ) ? 'selected' : '' ?>
                        >
                            <?= h($nombreMes) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="campo">
                <label for="EditarAnio">Año *</label>
                <input
                    type="number"
                    id="EditarAnio"
                    name="Anio"
                    min="1"
                    max="32767"
                    step="1"
                    required
                    value="<?= h($datosEditar['Anio'] ?? '') ?>"
                >
            </div>
        </div>

        <div class="acciones-formulario">
            <button type="submit" class="boton boton-primario">
                Guardar cambios
            </button>

            <button
                type="button"
                class="boton boton-cancelar"
                id="cancelarModal"
            >
                Cancelar
            </button>
        </div>
    </form>
</dialog>

<script>
    /* =====================================
       MODAL PARA REGISTRAR
    ===================================== */
    const modalNuevo = document.getElementById('modalNuevo');

    document.getElementById('abrirModalNuevo').addEventListener('click', () => {
        modalNuevo.showModal();
    });

    document.getElementById('cerrarModalNuevo').addEventListener('click', () => {
        modalNuevo.close();
    });

    document.getElementById('cancelarModalNuevo').addEventListener('click', () => {
        modalNuevo.close();
    });

    modalNuevo.addEventListener('click', event => {
        if (event.target === modalNuevo) {
            modalNuevo.close();
        }
    });

    /* =====================================
       MODAL PARA EDITAR
    ===================================== */
    const modalEditar = document.getElementById('modalEditar');

    const campoId = document.getElementById('EditarIdSprint');
    const campoCodigo = document.getElementById('EditarCodigoSprint');
    const campoInicio = document.getElementById('EditarFechaInicio');
    const campoFin = document.getElementById('EditarFechaFin');
    const campoFeriados = document.getElementById('EditarFeriados');
    const campoDias = document.getElementById('EditarDias');
    const campoMes = document.getElementById('EditarMes');
    const campoAnio = document.getElementById('EditarAnio');

    document.querySelectorAll('.btn-abrir-edicion').forEach(boton => {
        boton.addEventListener('click', () => {
            campoId.value = boton.dataset.id;
            campoCodigo.value = boton.dataset.codigo;
            campoInicio.value = boton.dataset.inicio;
            campoFin.value = boton.dataset.fin;
            campoFeriados.value = boton.dataset.feriados;
            campoDias.value = boton.dataset.dias;
            campoMes.value = boton.dataset.mes;
            campoAnio.value = boton.dataset.anio;

            modalEditar.showModal();
        });
    });

    document.getElementById('cerrarModal').addEventListener('click', () => {
        modalEditar.close();
    });

    document.getElementById('cancelarModal').addEventListener('click', () => {
        modalEditar.close();
    });

    modalEditar.addEventListener('click', event => {
        if (event.target === modalEditar) {
            modalEditar.close();
        }
    });

    /* =====================================
       BUSCADOR DE SPRINTS
    ===================================== */
    const buscarSprint = document.getElementById('buscarSprint');
    const resultadoBusqueda = document.getElementById('resultadoBusqueda');

    buscarSprint.addEventListener('input', () => {
        const busqueda = buscarSprint.value
            .toLowerCase()
            .trim();

        const filas = document.querySelectorAll('tbody tr');
        let encontrados = 0;
        let total = 0;

        filas.forEach(fila => {
            if (fila.querySelector('.sin-datos')) {
                return;
            }

            total++;

            const texto = fila.textContent.toLowerCase();

            if (texto.includes(busqueda)) {
                fila.style.display = '';
                encontrados++;
            } else {
                fila.style.display = 'none';
            }
        });

        if (busqueda === '') {
            resultadoBusqueda.textContent =
                `Mostrando ${total} sprints.`;
        } else if (encontrados === 0) {
            resultadoBusqueda.textContent =
                'No se encontraron sprints con esa búsqueda.';
        } else {
            resultadoBusqueda.textContent =
                `Se encontraron ${encontrados} de ${total} sprints.`;
        }
    });

    /* Reabrir el modal si hubo un error de validación. */
    <?php if ($abrirModalNuevoConError): ?>
        modalNuevo.showModal();
    <?php endif; ?>

    <?php if ($abrirModalConError): ?>
        modalEditar.showModal();
    <?php endif; ?>
</script>

</body>
</html>