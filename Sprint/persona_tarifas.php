
<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'conexion.php';

function escapar($valor) {
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirigir() {
    header('Location: persona_tarifas.php');
    exit;
}

// --------------------------------------------------
// Convertir tarifa a número para el cálculo
// --------------------------------------------------

function convertirMonto($valor) {

    $valor = trim((string)$valor);
    $valor = preg_replace('/[^\d,.\-]/u', '', $valor);

    if ($valor === '' || $valor === '-') {
        return 0;
    }

    $posComa = strrpos($valor, ',');
    $posPunto = strrpos($valor, '.');

    if ($posComa !== false && $posPunto !== false) {

        if ($posComa > $posPunto) {
            $valor = str_replace('.', '', $valor);
            $valor = str_replace(',', '.', $valor);
        } else {
            $valor = str_replace(',', '', $valor);
        }

    } elseif ($posComa !== false || $posPunto !== false) {

        $separador = ($posComa !== false) ? ',' : '.';
        $partes = explode($separador, $valor);

        if (count($partes) === 2 && strlen($partes[1]) <= 2) {
            $valor = str_replace(',', '.', $valor);
        } else {
            $valor = str_replace([',', '.'], '', $valor);
        }
    }

    return is_numeric($valor) ? (float)$valor : 0;
}

// --------------------------------------------------
// Cargar personas
// --------------------------------------------------

$stmtPersonas = $conexion->query("
    SELECT
        id_Persona,
        Identificacion,
        Nombre
    FROM dbo.Datos_Personales
    ORDER BY Nombre ASC
");

$personas = $stmtPersonas->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// Cargar tarifas activas desde Item
// --------------------------------------------------

$stmtTarifas = $conexion->query("
    SELECT
        cod_item,
        item_name
    FROM dbo.Item
    WHERE cod_service = 13
      AND cod_category = 1
      AND item_is_active = 1
    ORDER BY item_name ASC
");

$tarifas = $stmtTarifas->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// Mensajes
// --------------------------------------------------

$mensaje = $_SESSION['mensaje_tarifas'] ?? '';
$tipoMensaje = $_SESSION['tipo_mensaje_tarifas'] ?? 'success';

unset(
    $_SESSION['mensaje_tarifas'],
    $_SESSION['tipo_mensaje_tarifas']
);

$datosError = $_SESSION['datos_tarifas_error'] ?? null;
unset($_SESSION['datos_tarifas_error']);

$abrirModalNuevo = false;
$abrirModalEditar = false;

$datosNuevo = [];
$datosEditar = [];

// --------------------------------------------------
// Procesamiento de formularios
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $accion = $_POST['accion'] ?? '';

    try {

        if ($accion === 'guardar' || $accion === 'actualizar') {

            $idPersona = trim((string)($_POST['IdPersona'] ?? ''));
            $codItem = trim((string)($_POST['cod_item'] ?? ''));

            $datosFormulario = [
                'IdPersona' => $idPersona,
                'cod_item' => $codItem
            ];

            $idRegistro = trim((string)($_POST['IdPersonaTarifa'] ?? ''));

            if ($idPersona === '' || !ctype_digit($idPersona)) {
                throw new Exception('Seleccioná una persona válida.');
            }

            if ($codItem === '' || !ctype_digit($codItem)) {
                throw new Exception('Seleccioná una tarifa válida.');
            }

            // Verificar que la persona exista.

            $stmt = $conexion->prepare("
                SELECT COUNT(*)
                FROM dbo.Datos_Personales
                WHERE id_Persona = ?
            ");

            $stmt->execute([(int)$idPersona]);

            if ((int)$stmt->fetchColumn() === 0) {
                throw new Exception('La persona seleccionada no existe.');
            }

            // Verificar que la tarifa exista y esté activa.

            $stmt = $conexion->prepare("
                SELECT COUNT(*)
                FROM dbo.Item
                WHERE cod_service = 13
                  AND cod_category = 1
                  AND cod_item = ?
                  AND item_is_active = 1
            ");

            $stmt->execute([(int)$codItem]);

            if ((int)$stmt->fetchColumn() === 0) {
                throw new Exception('La tarifa seleccionada no es válida.');
            }

            // Comprobar que la persona no tenga otra asignación.

            $sqlDuplicado = "
                SELECT COUNT(*)
                FROM dbo.PersonaTarifa
                WHERE IdPersona = ?
            ";

            $parametros = [(int)$idPersona];

            if ($accion === 'actualizar') {

                if ($idRegistro === '' || !ctype_digit($idRegistro)) {
                    throw new Exception('El registro que intentás editar no es válido.');
                }

                $sqlDuplicado .= " AND IdPersonaTarifa <> ?";
                $parametros[] = (int)$idRegistro;
            }

            $stmt = $conexion->prepare($sqlDuplicado);
            $stmt->execute($parametros);

            if ((int)$stmt->fetchColumn() > 0) {
                throw new Exception('Esta persona ya tiene una tarifa asignada.');
            }

            if ($accion === 'guardar') {

                $stmt = $conexion->prepare("
                    INSERT INTO dbo.PersonaTarifa
                        (IdPersona, cod_service, cod_category, cod_item)
                    VALUES
                        (?, 13, 1, ?)
                ");

                $stmt->execute([
                    (int)$idPersona,
                    (int)$codItem
                ]);

                $_SESSION['mensaje_tarifas'] =
                    'La tarifa se asignó correctamente.';

            } else {

                $stmt = $conexion->prepare("
                    UPDATE dbo.PersonaTarifa
                    SET
                        IdPersona = ?,
                        cod_item = ?
                    WHERE IdPersonaTarifa = ?
                ");

                $stmt->execute([
                    (int)$idPersona,
                    (int)$codItem,
                    (int)$idRegistro
                ]);

                $_SESSION['mensaje_tarifas'] =
                    'La tarifa se actualizó correctamente.';
            }

            $_SESSION['tipo_mensaje_tarifas'] = 'success';

            redirigir();
        }

        // --------------------------------------------------
        // Eliminar
        // --------------------------------------------------

        if ($accion === 'eliminar') {

            $idRegistro = trim((string)($_POST['IdPersonaTarifa'] ?? ''));

            if ($idRegistro === '' || !ctype_digit($idRegistro)) {
                throw new Exception('El registro que intentás eliminar no es válido.');
            }

            $stmt = $conexion->prepare("
                DELETE FROM dbo.PersonaTarifa
                WHERE IdPersonaTarifa = ?
            ");

            $stmt->execute([(int)$idRegistro]);

            $_SESSION['mensaje_tarifas'] =
                'La asignación se eliminó correctamente.';

            $_SESSION['tipo_mensaje_tarifas'] = 'success';

            redirigir();
        }

    } catch (PDOException $e) {

        error_log('Error SQL en persona_tarifas.php: ' . $e->getMessage());

        $_SESSION['mensaje_tarifas'] =
            'Ocurrió un error al procesar la operación en la base de datos.';

        $_SESSION['tipo_mensaje_tarifas'] = 'error';

        if (isset($datosFormulario)) {
            $_SESSION['datos_tarifas_error'] = [
                'accion' => $accion,
                'datos' => $datosFormulario,
                'id' => $idRegistro
            ];
        }

        redirigir();

    } catch (Exception $e) {

        $_SESSION['mensaje_tarifas'] = $e->getMessage();
        $_SESSION['tipo_mensaje_tarifas'] = 'error';

        if (isset($datosFormulario)) {
            $_SESSION['datos_tarifas_error'] = [
                'accion' => $accion,
                'datos' => $datosFormulario,
                'id' => $idRegistro
            ];
        }

        redirigir();
    }
}

// --------------------------------------------------
// Consultar asignaciones
// --------------------------------------------------

$stmt = $conexion->query("
    SELECT
        PT.IdPersonaTarifa,
        PT.IdPersona,
        PT.cod_item,
        DP.Identificacion,
        DP.Nombre,
        I.item_name
    FROM dbo.PersonaTarifa PT
    INNER JOIN dbo.Datos_Personales DP
        ON DP.id_Persona = PT.IdPersona
    INNER JOIN dbo.Item I
        ON I.cod_service = PT.cod_service
        AND I.cod_category = PT.cod_category
        AND I.cod_item = PT.cod_item
    ORDER BY PT.IdPersonaTarifa ASC
");

$asignaciones = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// Recuperar formulario si ocurrió un error
// --------------------------------------------------

if ($datosError !== null) {

    $datos = $datosError['datos'] ?? [];

    if (($datosError['accion'] ?? '') === 'actualizar') {

        $datosEditar = $datos;
        $datosEditar['IdPersonaTarifa'] = $datosError['id'] ?? '';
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

    <title>Tarifas por Persona</title>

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

        /* Buscador desplegable de personas */

        .persona-select {
            position: relative;
            width: 100%;
        }

        .persona-select input {
            width: 100%;
            padding: 11px 12px;
        }

        .persona-opciones {
            display: none;
            position: absolute;
            top: calc(100% + 4px);
            left: 0;
            right: 0;
            max-height: 220px;
            overflow-y: auto;
            background: #fff;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            box-shadow: 0 5px 15px rgba(0, 0, 0, .12);
            z-index: 100;
        }

        .persona-opciones.activo {
            display: block;
        }

        .persona-opcion {
            display: block;
            width: 100%;
            padding: 11px 12px;
            border: 0;
            background: #fff;
            color: #263238;
            text-align: left;
            font-size: 14px;
            cursor: pointer;
        }

        .persona-opcion:hover {
            background: #eff6ff;
            color: #1d4ed8;
        }

        .persona-sin-resultados {
            padding: 12px;
            color: #64748b;
            font-size: 13px;
        }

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

        /* Buscador de la tabla */

        .buscador-contenedor {
            margin-bottom: 18px;
            max-width: 450px;
            margin-left: auto;
        }

        .buscador-contenedor input {
            width: 100%;
            padding: 12px 15px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
        }

        .buscador-contenedor input:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .12);
            outline: none;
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

        .tarifa {
            display: inline-block;
            padding: 5px 9px;
            background: #eff6ff;
            color: #1d4ed8;
            border-radius: 6px;
            font-weight: 600;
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
            width: min(550px, calc(100% - 30px));
            max-width: 550px;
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

        .rejilla-formulario {
            display: grid;
            grid-template-columns: 1fr;
            gap: 18px;
        }

        .modal-pie {
            display: flex;
            justify-content: flex-start;
            gap: 10px;
            margin-top: 24px;
        }

        /* Estilos del cálculo */

        .campo-calculo {
            margin-bottom: 18px;
        }

        .campo-calculo input[readonly] {
            background: #f8fafc;
        }

        .total-destacado {
            color: #166534 !important;
            font-weight: bold;
            font-size: 17px !important;
            background: #f0fdf4 !important;
        }

        .texto-ayuda {
            margin: 7px 0 0;
            color: #64748b;
            font-size: 12px;
            line-height: 1.5;
        }

        @media (max-width: 800px) {
            body {
                padding: 15px;
            }

            .panel {
                padding: 18px;
            }
        }

        @media (max-width: 520px) {
            .encabezado-panel,
            .titulo-tabla {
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

    <header>

        <h1>Tarifas por Persona</h1>

        <p class="subtitulo">
            Administrá la tarifa asignada a cada persona.
        </p>

    </header>

    <?php if ($mensaje !== ''): ?>

        <div class="alerta <?= escapar($tipoMensaje) ?>">
            <?= escapar($mensaje) ?>
        </div>

    <?php endif; ?>

    <!-- Encabezado -->

    <section class="panel">

        <div class="encabezado-panel">

            <div>

                <h2>Tarifas registradas</h2>

                <p class="subtitulo-panel">
                    Consultá y administrá las tarifas de cada persona.
                </p>

            </div>

            <div style="display:flex; gap:10px; flex-wrap:wrap;">

                <button
                    type="button"
                    class="boton boton-azul"
                    id="btnCalcular"
                >
                    Calcular pago
                </button>

                <button
                    type="button"
                    class="boton boton-azul"
                    id="btnNuevo"
                >
                    + Asignar tarifa
                </button>

            </div>

        </div>

    </section>

    <!-- Tabla -->

    <section class="panel">

        <div class="titulo-tabla">

            <h2>Listado de personas</h2>

            <span class="contador" id="contadorRegistros">
                <?= count($asignaciones) ?>
                <?= count($asignaciones) === 1 ? 'registro' : 'registros' ?>
            </span>

        </div>

        <div class="buscador-contenedor">

            <input
                type="text"
                id="buscarPersona"
                placeholder="Buscar por nombre o cédula..."
                autocomplete="off"
            >

        </div>

        <div class="tabla-contenedor">

            <table>

                <thead>

                    <tr>
                        <th>ID</th>
                        <th>Identificación</th>
                        <th>Nombre</th>
                        <th>Tarifa</th>
                        <th>Acciones</th>
                    </tr>

                </thead>

                <tbody id="cuerpoTabla">

                <?php if (count($asignaciones) > 0): ?>

                    <?php foreach ($asignaciones as $registro): ?>

                        <tr>

                            <td>
                                <?= (int)$registro['IdPersonaTarifa'] ?>
                            </td>

                            <td>
                                <?= escapar($registro['Identificacion']) ?>
                            </td>

                            <td>
                                <?= escapar($registro['Nombre']) ?>
                            </td>

                            <td>
                                <span class="tarifa">
                                    <?= escapar($registro['item_name']) ?>
                                </span>
                            </td>

                            <td>

                                <div class="acciones">

                                    <button
                                        type="button"
                                        class="boton boton-amarillo btnEditar"
                                        data-id="<?= (int)$registro['IdPersonaTarifa'] ?>"
                                        data-persona="<?= (int)$registro['IdPersona'] ?>"
                                        data-item="<?= (int)$registro['cod_item'] ?>"
                                    >
                                        Editar
                                    </button>

                                    <form
                                        method="POST"
                                        class="form-eliminar"
                                        onsubmit="return confirm('¿Seguro que deseás eliminar esta asignación?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="accion"
                                            value="eliminar"
                                        >

                                        <input
                                            type="hidden"
                                            name="IdPersonaTarifa"
                                            value="<?= (int)$registro['IdPersonaTarifa'] ?>"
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

                        <td colspan="5" class="vacio">
                            Todavía no hay tarifas asignadas.
                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

            <p
                id="sinResultados"
                class="vacio"
                style="display:none;"
            >
                No se encontraron personas con esa búsqueda.
            </p>

        </div>

    </section>

</div>


<!-- ==================================================
     MODAL PARA AGREGAR
================================================== -->

<dialog id="modalNuevo">

    <div class="modal-encabezado">

        <h2>Asignar tarifa</h2>

        <button
            type="button"
            class="cerrar-modal"
            data-cerrar="modalNuevo"
            aria-label="Cerrar"
        >&times;</button>

    </div>

    <form method="POST">

        <input type="hidden" name="accion" value="guardar">

        <div class="rejilla-formulario">

            <div class="campo">

                <label for="nuevoPersonaBusqueda">Persona *</label>

                <div class="persona-select">

                    <input
                        type="text"
                        id="nuevoPersonaBusqueda"
                        placeholder="Buscar por nombre o cédula..."
                        autocomplete="off"
                        required
                    >

                    <input
                        type="hidden"
                        name="IdPersona"
                        id="nuevoPersona"
                        value="<?= escapar($datosNuevo['IdPersona'] ?? '') ?>"
                    >

                    <div class="persona-opciones" id="nuevoPersonaOpciones">

                        <?php foreach ($personas as $persona): ?>

                            <button
                                type="button"
                                class="persona-opcion"
                                data-value="<?= (int)$persona['id_Persona'] ?>"
                                data-label="<?= escapar($persona['Nombre'] . ' (' . $persona['Identificacion'] . ')') ?>"
                            >
                                <?= escapar($persona['Nombre']) ?>
                                (<?= escapar($persona['Identificacion']) ?>)
                            </button>

                        <?php endforeach; ?>

                    </div>

                </div>

            </div>

            <div class="campo">

                <label for="nuevoTarifa">Tarifa *</label>

                <select name="cod_item" id="nuevoTarifa" required>

                    <option value="">Seleccioná una tarifa</option>

                    <?php foreach ($tarifas as $tarifa): ?>

                        <option
                            value="<?= (int)$tarifa['cod_item'] ?>"
                            <?= (string)($datosNuevo['cod_item'] ?? '') ===
                                (string)$tarifa['cod_item'] ? 'selected' : '' ?>
                        >
                            <?= escapar($tarifa['item_name']) ?>
                        </option>

                    <?php endforeach; ?>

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
                Guardar asignación
            </button>

        </div>

    </form>

</dialog>


<!-- ==================================================
     MODAL PARA EDITAR
================================================== -->

<dialog id="modalEditar">

    <div class="modal-encabezado">

        <h2>Editar tarifa</h2>

        <button
            type="button"
            class="cerrar-modal"
            data-cerrar="modalEditar"
            aria-label="Cerrar"
        >&times;</button>

    </div>

    <form method="POST">

        <input type="hidden" name="accion" value="actualizar">

        <input
            type="hidden"
            name="IdPersonaTarifa"
            id="editarId"
        >

        <div class="rejilla-formulario">

            <div class="campo">

                <label for="editarPersonaBusqueda">Persona *</label>

                <div class="persona-select">

                    <input
                        type="text"
                        id="editarPersonaBusqueda"
                        placeholder="Buscar por nombre o cédula..."
                        autocomplete="off"
                        required
                    >

                    <input
                        type="hidden"
                        name="IdPersona"
                        id="editarPersona"
                    >

                    <div class="persona-opciones" id="editarPersonaOpciones">

                        <?php foreach ($personas as $persona): ?>

                            <button
                                type="button"
                                class="persona-opcion"
                                data-value="<?= (int)$persona['id_Persona'] ?>"
                                data-label="<?= escapar($persona['Nombre'] . ' (' . $persona['Identificacion'] . ')') ?>"
                            >
                                <?= escapar($persona['Nombre']) ?>
                                (<?= escapar($persona['Identificacion']) ?>)
                            </button>

                        <?php endforeach; ?>

                    </div>

                </div>

            </div>

            <div class="campo">

                <label for="editarTarifa">Tarifa *</label>

                <select name="cod_item" id="editarTarifa" required>

                    <option value="">Seleccioná una tarifa</option>

                    <?php foreach ($tarifas as $tarifa): ?>

                        <option value="<?= (int)$tarifa['cod_item'] ?>">
                            <?= escapar($tarifa['item_name']) ?>
                        </option>

                    <?php endforeach; ?>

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

</dialog>


<!-- ==================================================
     TERCER MODAL: CALCULAR PAGO
================================================== -->

<dialog id="modalCalcular">

    <div class="modal-encabezado">

        <h2>Calcular pago</h2>

        <button
            type="button"
            class="cerrar-modal"
            data-cerrar="modalCalcular"
            aria-label="Cerrar"
        >&times;</button>

    </div>

    <div class="rejilla-formulario">

        <div class="campo-calculo">

            <label for="calcularPersonaBusqueda">Persona *</label>

            <div class="persona-select">

                <input
                    type="text"
                    id="calcularPersonaBusqueda"
                    placeholder="Buscar por nombre o cédula..."
                    autocomplete="off"
                    required
                >

                <input
                    type="hidden"
                    id="calcularPersona"
                >

                <input
                    type="hidden"
                    id="calcularTarifaSeleccionada"
                >

                <div class="persona-opciones" id="calcularPersonaOpciones">

                    <?php foreach ($asignaciones as $registro): ?>

                        <?php
                        $montoTarifa = convertirMonto($registro['item_name']);
                        ?>

                        <button
                            type="button"
                            class="persona-opcion"
                            data-value="<?= (int)$registro['IdPersona'] ?>"
                            data-label="<?= escapar($registro['Nombre'] . ' (' . $registro['Identificacion'] . ')') ?>"
                            data-tarifa="<?= escapar((string)$montoTarifa) ?>"
                        >
                            <?= escapar($registro['Nombre']) ?>
                            (<?= escapar($registro['Identificacion']) ?>)
                        </button>

                    <?php endforeach; ?>

                </div>

            </div>

        </div>

        <div class="campo-calculo">

            <label for="horasTrabajadas">Horas trabajadas *</label>

            <input
                type="number"
                id="horasTrabajadas"
                min="0.01"
                step="0.01"
                placeholder="Ej. 40"
            >

        </div>

        <div class="campo-calculo">

            <label for="tarifaPorHora">Tarifa por hora</label>

            <input
                type="text"
                id="tarifaPorHora"
                readonly
                placeholder="Se calcula automáticamente"
            >

        </div>

        <div class="campo-calculo">

            <label for="totalPagar">Total a pagar</label>

            <input
                type="text"
                id="totalPagar"
                class="total-destacado"
                readonly
                placeholder="₡0,00"
            >

            <p class="texto-ayuda">
                El total se calcula multiplicando las horas trabajadas
                por la tarifa asignada a la persona.
            </p>

        </div>

    </div>

    <div class="modal-pie">

        <button
            type="button"
            class="boton boton-gris"
            data-cerrar="modalCalcular"
        >
            Cerrar
        </button>

    </div>

</dialog>


<script>

    const modalNuevo = document.getElementById('modalNuevo');
    const modalEditar = document.getElementById('modalEditar');
    const modalCalcular = document.getElementById('modalCalcular');


    // ==================================================
    // BUSCADORES DESPLEGABLES DE PERSONAS
    // ==================================================

    function configurarBuscadorPersona(inputId, opcionesId, hiddenId, tarifaId = null) {

        const input = document.getElementById(inputId);
        const opciones = document.getElementById(opcionesId);
        const hidden = document.getElementById(hiddenId);
        const tarifa = tarifaId ? document.getElementById(tarifaId) : null;

        const botones = Array.from(
            opciones.querySelectorAll('.persona-opcion')
        );

        function seleccionarPersona(boton) {

            input.value = boton.dataset.label;
            hidden.value = boton.dataset.value;

            if (tarifa) {
                tarifa.value = boton.dataset.tarifa || '';
            }

            opciones.classList.remove('activo');

            input.setCustomValidity('');

            if (tarifa) {
                calcularTotal();
            }
        }

        function filtrarOpciones() {

            const busqueda = input.value
                .toLowerCase()
                .trim();

            let encontrados = 0;

            botones.forEach(function (boton) {

                const texto = boton.dataset.label.toLowerCase();

                const coincide = texto.includes(busqueda);

                boton.style.display = coincide ? 'block' : 'none';

                if (coincide) {
                    encontrados++;
                }

            });

            let mensaje = opciones.querySelector('.persona-sin-resultados');

            if (!mensaje) {

                mensaje = document.createElement('div');
                mensaje.className = 'persona-sin-resultados';
                mensaje.textContent = 'No se encontraron personas.';

                opciones.appendChild(mensaje);

            }

            mensaje.style.display = encontrados === 0 ? 'block' : 'none';
        }

        input.addEventListener('focus', function () {
            filtrarOpciones();
            opciones.classList.add('activo');
        });

        input.addEventListener('input', function () {

            hidden.value = '';

            if (tarifa) {
                tarifa.value = '';
                calcularTotal();
            }

            input.setCustomValidity('Seleccioná una persona de la lista.');

            filtrarOpciones();

            opciones.classList.add('activo');
        });

        botones.forEach(function (boton) {

            boton.addEventListener('mousedown', function (evento) {
                evento.preventDefault();
            });

            boton.addEventListener('click', function () {
                seleccionarPersona(this);
            });

        });

        input.addEventListener('blur', function () {

            setTimeout(function () {
                opciones.classList.remove('activo');
            }, 150);

        });

        function establecerSeleccion(id) {

            const boton = botones.find(function (elemento) {
                return elemento.dataset.value === String(id);
            });

            if (boton) {
                seleccionarPersona(boton);
            } else {
                input.value = '';
                hidden.value = '';

                if (tarifa) {
                    tarifa.value = '';
                }
            }
        }

        function limpiar() {

            input.value = '';
            hidden.value = '';

            if (tarifa) {
                tarifa.value = '';
            }

            opciones.classList.remove('activo');

            input.setCustomValidity('');

            filtrarOpciones();
        }

        return {
            establecerSeleccion,
            limpiar
        };
    }


    // Inicializar los tres buscadores.

    const buscadorNuevo = configurarBuscadorPersona(
        'nuevoPersonaBusqueda',
        'nuevoPersonaOpciones',
        'nuevoPersona'
    );

    const buscadorEditar = configurarBuscadorPersona(
        'editarPersonaBusqueda',
        'editarPersonaOpciones',
        'editarPersona'
    );

    const buscadorCalcular = configurarBuscadorPersona(
        'calcularPersonaBusqueda',
        'calcularPersonaOpciones',
        'calcularPersona',
        'calcularTarifaSeleccionada'
    );

    // Validar que se haya seleccionado una persona de la lista.

    document.querySelectorAll('.persona-select input[required]').forEach(function (input) {

        input.addEventListener('invalid', function () {

            const hidden = input.nextElementSibling;

            if (!hidden.value) {
                input.setCustomValidity('Seleccioná una persona de la lista.');
            }

        });

    });


    // ==================================================
    // ABRIR MODAL NUEVO
    // ==================================================

    document.getElementById('btnNuevo').addEventListener('click', function () {
        modalNuevo.showModal();
    });


    // ==================================================
    // CERRAR MODALES
    // ==================================================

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


    // ==================================================
    // ABRIR MODAL DE EDICIÓN
    // ==================================================

    document.querySelectorAll('.btnEditar').forEach(function (boton) {

        boton.addEventListener('click', function () {

            document.getElementById('editarId').value =
                this.dataset.id || '';

            buscadorEditar.establecerSeleccion(
                this.dataset.persona || ''
            );

            document.getElementById('editarTarifa').value =
                this.dataset.item || '';

            modalEditar.showModal();

        });

    });


    // ==================================================
    // RECUPERAR MODAL DESPUÉS DE UN ERROR
    // ==================================================

    <?php if ($abrirModalNuevo): ?>

        buscadorNuevo.establecerSeleccion(
            <?= json_encode((string)($datosNuevo['IdPersona'] ?? '')) ?>
        );

        modalNuevo.showModal();

    <?php endif; ?>


    <?php if ($abrirModalEditar): ?>

        document.getElementById('editarId').value =
            <?= json_encode((string)($datosEditar['IdPersonaTarifa'] ?? '')) ?>;

        buscadorEditar.establecerSeleccion(
            <?= json_encode((string)($datosEditar['IdPersona'] ?? '')) ?>
        );

        document.getElementById('editarTarifa').value =
            <?= json_encode((string)($datosEditar['cod_item'] ?? '')) ?>;

        modalEditar.showModal();

    <?php endif; ?>


    // ==================================================
    // CALCULAR PAGO
    // ==================================================

    const calcularPersona = document.getElementById('calcularPersona');
    const horasTrabajadas = document.getElementById('horasTrabajadas');
    const tarifaPorHora = document.getElementById('tarifaPorHora');
    const totalPagar = document.getElementById('totalPagar');


    // Abrir el modal de cálculo.

    document.getElementById('btnCalcular').addEventListener('click', function () {

        buscadorCalcular.limpiar();

        horasTrabajadas.value = '';
        tarifaPorHora.value = '';
        totalPagar.value = '';

        modalCalcular.showModal();

    });


    // Formato de moneda costarricense.

    function formatoColones(monto) {

        return new Intl.NumberFormat('es-CR', {
            style: 'currency',
            currency: 'CRC',
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }).format(monto);

    }


    // Realizar el cálculo.

    function calcularTotal() {

        const horas = Number(horasTrabajadas.value);

        const tarifa = Number(
            document.getElementById('calcularTarifaSeleccionada').value || 0
        );

        if (
            !calcularPersona.value ||
            !Number.isFinite(tarifa) ||
            tarifa <= 0 ||
            !Number.isFinite(horas) ||
            horas <= 0
        ) {

            tarifaPorHora.value = '';
            totalPagar.value = '';

            return;

        }

        const total = tarifa * horas;

        tarifaPorHora.value = formatoColones(tarifa);

        totalPagar.value = formatoColones(total);

    }


    // Recalcular cuando cambian las horas.

    horasTrabajadas.addEventListener('input', calcularTotal);


    // ==================================================
    // BUSCADOR POR NOMBRE O CÉDULA EN LA TABLA
    // ==================================================

    const buscarPersona = document.getElementById('buscarPersona');
    const cuerpoTabla = document.getElementById('cuerpoTabla');
    const contadorRegistros = document.getElementById('contadorRegistros');
    const sinResultados = document.getElementById('sinResultados');

    buscarPersona.addEventListener('input', function () {

        const busqueda = this.value
            .toLowerCase()
            .trim();

        const filas = cuerpoTabla.querySelectorAll('tr');

        let encontrados = 0;

        filas.forEach(function (fila) {

            if (fila.querySelector('.vacio')) {
                return;
            }

            const cedula = fila.cells[1]?.textContent
                .toLowerCase() || '';

            const nombre = fila.cells[2]?.textContent
                .toLowerCase() || '';

            const coincide =
                cedula.includes(busqueda) ||
                nombre.includes(busqueda);

            fila.style.display = coincide ? '' : 'none';

            if (coincide) {
                encontrados++;
            }

        });

        contadorRegistros.textContent =
            encontrados + (encontrados === 1 ? ' registro' : ' registros');

        const hayRegistros = filas.length > 0 &&
            !filas[0].querySelector('.vacio');

        sinResultados.style.display =
            hayRegistros && encontrados === 0 ? 'block' : 'none';

    });

</script>

</body>
</html>
