
<?php

session_start();

require_once 'conexion.php';

$mensaje = $_SESSION['mensaje_versiones'] ?? null;
unset($_SESSION['mensaje_versiones']);

function limpiar($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function redireccionar(): void {
    $buscar = trim($_POST['buscar'] ?? $_GET['buscar'] ?? '');
    $url = 'control_versiones.php';

    if ($buscar !== '') {
        $url .= '?buscar=' . urlencode($buscar);
    }

    header("Location: $url");
    exit;
}

// ==================================================
// VALIDAR DETALLES
// ==================================================

function validarDetalles(array $datos): array {

    $sistemas = $datos['sistemas'] ?? [];
    $ramas = $datos['ramas'] ?? [];
    $contactos = $datos['contactos'] ?? [];
    $descripciones = $datos['descripciones'] ?? [];
    $estados = $datos['estados'] ?? [];

    if (
        !is_array($sistemas) ||
        !is_array($ramas) ||
        !is_array($contactos) ||
        !is_array($descripciones) ||
        !is_array($estados)
    ) {
        throw new Exception('Los datos de los detalles no son válidos.');
    }

    $cantidad = count($sistemas);

    if (
        count($ramas) !== $cantidad ||
        count($contactos) !== $cantidad ||
        count($descripciones) !== $cantidad ||
        count($estados) !== $cantidad
    ) {
        throw new Exception('La información de los detalles está incompleta.');
    }

    $resultado = [];

    $sistemasRegistrados = [];

    for ($i = 0; $i < $cantidad; $i++) {

        $sistema = trim($sistemas[$i] ?? '');
        $rama = trim($ramas[$i] ?? '');
        $contacto = trim($contactos[$i] ?? '');
        $descripcion = trim($descripciones[$i] ?? '');
        $estado = trim($estados[$i] ?? '');

        if (
            $sistema === '' &&
            $rama === '' &&
            $contacto === '' &&
            $descripcion === '' &&
            $estado === ''
        ) {
            continue;
        }

        if (
            $sistema === '' ||
            $rama === '' ||
            $contacto === '' ||
            $descripcion === '' ||
            $estado === ''
        ) {
            throw new Exception(
                'Completa todos los campos de cada detalle agregado.'
            );
        }

        $sistemaNormalizado = mb_strtolower(trim($sistema), 'UTF-8');

        if (in_array($sistemaNormalizado, $sistemasRegistrados, true)) {
            throw new Exception(
                'El sistema "' . $sistema . '" ya fue agregado. No puedes registrar sistemas duplicados.'
            );
        }

        $sistemasRegistrados[] = $sistemaNormalizado;

        if (
            mb_strlen($sistema) > 150 ||
            mb_strlen($rama) > 150 ||
            mb_strlen($contacto) > 150 ||
            mb_strlen($descripcion) > 250 ||
            mb_strlen($estado) > 50
        ) {
            throw new Exception(
                'Uno o varios campos de los detalles superan el máximo de caracteres.'
            );
        }

        $resultado[] = [
            'Sistema' => $sistema,
            'Rama' => $rama,
            'Contacto' => $contacto,
            'Descripcion' => $descripcion,
            'Estado' => $estado
        ];
    }

    if (!$resultado) {
        throw new Exception('Debes agregar al menos un detalle.');
    }

    return $resultado;
}

// ==================================================
// PROCESAR FORMULARIOS
// ==================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $accion = $_POST['accion'] ?? '';

    if (in_array($accion, ['registrar', 'editar'], true)) {

        $id = trim($_POST['id_version'] ?? '');

        $fecha = trim($_POST['fecha'] ?? '');
        $version = trim($_POST['version'] ?? '');
        $descripcion = trim($_POST['descripcion'] ?? '');
        $contacto = trim($_POST['contacto'] ?? '');
        $estado = trim($_POST['estado'] ?? '');
        $fechaImplementacion = trim($_POST['fecha_implementacion'] ?? '');
        $observacion = trim($_POST['observacion'] ?? '');

        try {

            if (
                $id === '' ||
                $fecha === '' ||
                $version === '' ||
                $descripcion === '' ||
                $contacto === '' ||
                $estado === ''
            ) {
                throw new Exception(
                    'Completa todos los campos obligatorios.'
                );
            }

            if (
                mb_strlen($id) > 20 ||
                mb_strlen($version) > 50 ||
                mb_strlen($descripcion) > 250 ||
                mb_strlen($contacto) > 150 ||
                mb_strlen($estado) > 50 ||
                mb_strlen($observacion) > 250
            ) {
                throw new Exception(
                    'Uno o varios campos superan la cantidad máxima de caracteres.'
                );
            }

            $fechaValida = DateTime::createFromFormat('!Y-m-d', $fecha);

            if (!$fechaValida || $fechaValida->format('Y-m-d') !== $fecha) {
                throw new Exception('La fecha no es válida.');
            }

            if ($fechaImplementacion !== '') {

                $fechaValida = DateTime::createFromFormat(
                    '!Y-m-d',
                    $fechaImplementacion
                );

                if (
                    !$fechaValida ||
                    $fechaValida->format('Y-m-d') !== $fechaImplementacion
                ) {
                    throw new Exception('La fecha de implementación no es válida.');
                }
            }

            $detalles = validarDetalles($_POST);

            $conexion->beginTransaction();

            if ($accion === 'registrar') {

                // Verificar que el ID no exista.

                $verificar = $conexion->prepare("
                    SELECT COUNT(*)
                    FROM dbo.ControlVersiones
                    WHERE Id = ?
                ");

                $verificar->execute([$id]);

                if ((int)$verificar->fetchColumn() > 0) {
                    throw new Exception(
                        'El ID ingresado ya existe. Debes utilizar uno diferente.'
                    );
                }

                // Insertar registro principal con ID manual.

                $sql = "
                    INSERT INTO dbo.ControlVersiones
                    (
                        Id,
                        Fecha,
                        Version,
                        Descripcion,
                        Contacto,
                        Estado,
                        Fecha_Implementacion,
                        Observacion
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ";

                $stmt = $conexion->prepare($sql);

                $stmt->execute([
                    $id,
                    $fecha,
                    $version,
                    $descripcion,
                    $contacto,
                    $estado,
                    $fechaImplementacion !== '' ? $fechaImplementacion : null,
                    $observacion !== '' ? $observacion : null
                ]);

            } else {

                // Verificar que la versión exista.

                $verificar = $conexion->prepare("
                    SELECT COUNT(*)
                    FROM dbo.ControlVersiones
                    WHERE Id = ?
                ");

                $verificar->execute([$id]);

                if ((int)$verificar->fetchColumn() === 0) {
                    throw new Exception(
                        'No se encontró la versión que intentas editar.'
                    );
                }

                $stmt = $conexion->prepare("
                    UPDATE dbo.ControlVersiones
                    SET
                        Fecha = ?,
                        Version = ?,
                        Descripcion = ?,
                        Contacto = ?,
                        Estado = ?,
                        Fecha_Implementacion = ?,
                        Observacion = ?
                    WHERE Id = ?
                ");

                $stmt->execute([
                    $fecha,
                    $version,
                    $descripcion,
                    $contacto,
                    $estado,
                    $fechaImplementacion !== '' ? $fechaImplementacion : null,
                    $observacion !== '' ? $observacion : null,
                    $id
                ]);

                // Eliminar detalles anteriores para registrar los actuales.

                $stmtEliminar = $conexion->prepare("
                    DELETE FROM dbo.DetalleControlVersiones
                    WHERE Id = ?
                ");

                $stmtEliminar->execute([$id]);
            }

            // ==================================================
            // INSERTAR DETALLES
            // ==================================================

            $stmtDetalle = $conexion->prepare("
                INSERT INTO dbo.DetalleControlVersiones
                (
                    Id,
                    Sistema,
                    Rama,
                    Contacto,
                    Descripcion,
                    Estado
                )
                VALUES (?, ?, ?, ?, ?, ?)
            ");

            foreach ($detalles as $detalle) {

                $stmtDetalle->execute([
                    $id,
                    $detalle['Sistema'],
                    $detalle['Rama'],
                    $detalle['Contacto'],
                    $detalle['Descripcion'],
                    $detalle['Estado']
                ]);
            }

            $conexion->commit();

            $_SESSION['mensaje_versiones'] = $accion === 'registrar'
                ? 'Versión registrada correctamente.'
                : 'Versión actualizada correctamente.';

        } catch (Throwable $e) {

            if ($conexion->inTransaction()) {
                $conexion->rollBack();
            }

            $_SESSION['mensaje_versiones'] =
                'Error: ' . $e->getMessage();
        }

        redireccionar();
    }

    // ==================================================
    // ELIMINAR VERSIÓN
    // ==================================================

    if ($accion === 'eliminar') {

        $id = trim($_POST['id_version'] ?? '');

        try {

            if ($id === '') {
                throw new Exception('El ID de la versión no es válido.');
            }

            $stmt = $conexion->prepare("
                DELETE FROM dbo.ControlVersiones
                WHERE Id = ?
            ");

            $stmt->execute([$id]);

            if ($stmt->rowCount() === 0) {
                throw new Exception('No se encontró la versión seleccionada.');
            }

            $_SESSION['mensaje_versiones'] =
                'Versión eliminada correctamente.';

        } catch (Throwable $e) {

            $_SESSION['mensaje_versiones'] =
                'Error al eliminar la versión: ' . $e->getMessage();
        }

        redireccionar();
    }
}

// ==================================================
// BÚSQUEDA Y LISTADO PRINCIPAL
// ==================================================

$buscar = trim($_GET['buscar'] ?? '');

$sql = "
    SELECT
        V.Id,
        V.Fecha,
        V.Version,
        V.Descripcion,
        V.Contacto,
        V.Estado,
        V.Fecha_Implementacion,
        V.Observacion,
        COUNT(D.Id_Detalle) AS Cantidad_Detalles
    FROM dbo.ControlVersiones V
    LEFT JOIN dbo.DetalleControlVersiones D
        ON V.Id = D.Id
    WHERE 1 = 1
";

$parametros = [];

if ($buscar !== '') {

    $sql .= "
        AND (
            V.Id LIKE ?
            OR V.Version LIKE ?
            OR V.Descripcion LIKE ?
            OR V.Contacto LIKE ?
            OR V.Estado LIKE ?
        )
    ";

    $filtro = "%$buscar%";

    $parametros = [
        $filtro,
        $filtro,
        $filtro,
        $filtro,
        $filtro
    ];
}

$sql .= "
    GROUP BY
        V.Id,
        V.Fecha,
        V.Version,
        V.Descripcion,
        V.Contacto,
        V.Estado,
        V.Fecha_Implementacion,
        V.Observacion
    ORDER BY
        TRY_CONVERT(DECIMAL(18,6), V.Id) ASC,
        V.Id ASC
";

$stmt = $conexion->prepare($sql);
$stmt->execute($parametros);

$versiones = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ==================================================
// CARGAR DETALLES DE LAS VERSIONES
// ==================================================

$detallesVersiones = [];

if ($versiones) {

    $ids = array_column($versiones, 'Id');

    $marcas = implode(',', array_fill(0, count($ids), '?'));

    $stmtDetalle = $conexion->prepare("
        SELECT
            Id_Detalle,
            Id,
            Sistema,
            Rama,
            Contacto,
            Descripcion,
            Estado
        FROM dbo.DetalleControlVersiones
        WHERE Id IN ($marcas)
        ORDER BY Id_Detalle ASC
    ");

    $stmtDetalle->execute($ids);

    foreach ($stmtDetalle->fetchAll(PDO::FETCH_ASSOC) as $detalle) {

        $idDetalle = (string)$detalle['Id'];

        $detallesVersiones[$idDetalle][] = $detalle;
    }
}

// ==================================================
// PREPARAR DATOS PARA JAVASCRIPT
// ==================================================

$datosVersiones = [];

foreach ($versiones as $version) {

    $id = (string)$version['Id'];

    $datosVersiones[$id] = [
        'Id' => $id,
        'Fecha' => date('Y-m-d', strtotime($version['Fecha'])),
        'Version' => $version['Version'],
        'Descripcion' => $version['Descripcion'],
        'Contacto' => $version['Contacto'],
        'Estado' => $version['Estado'],
        'Fecha_Implementacion' => $version['Fecha_Implementacion']
            ? date('Y-m-d', strtotime($version['Fecha_Implementacion']))
            : '',
        'Observacion' => $version['Observacion'] ?? '',
        'Detalles' => array_map(static function ($detalle) {

            return [
                'Sistema' => $detalle['Sistema'],
                'Rama' => $detalle['Rama'],
                'Contacto' => $detalle['Contacto'],
                'Descripcion' => $detalle['Descripcion'],
                'Estado' => $detalle['Estado']
            ];

        }, $detallesVersiones[$id] ?? [])
    ];
}

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Control de Versiones</title>

    <script src="https://cdn.tailwindcss.com"></script>

    <style>

        body {
            background: #f4f6fa;
            font-family: Arial, sans-serif;
        }

        dialog {
            border: none;
            border-radius: 16px;
            padding: 0;
            width: min(1050px, 95%);
            max-height: 92vh;
            overflow-y: auto;
            box-shadow: 0 20px 60px rgba(0, 0, 0, .2);
        }

        dialog::backdrop {
            background: rgba(15, 23, 42, .65);
            backdrop-filter: blur(3px);
        }

        #modalEliminar {
            width: min(450px, 95%);
        }

        #modalDetalle {
            width: min(1000px, 95%);
        }

        /* Tamaño del modal de alertas personalizadas */

        #modalAlerta {
            width: min(450px, 95%);
        }

        .campo {
            width: 100%;
            border: 1px solid #dbe1ea;
            border-radius: 8px;
            padding: 10px 12px;
            outline: none;
            background: white;
        }

        .campo:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .1);
        }

        .campo:read-only {
            background: #f1f5f9;
            color: #64748b;
            cursor: not-allowed;
        }

        .etiqueta {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #475569;
            margin-bottom: 6px;
        }

        .btn-azul {
            background: #1d4ed8;
            color: white;
            padding: 10px 18px;
            border-radius: 8px;
            font-weight: 600;
        }

        .btn-azul:hover {
            background: #1e40af;
        }

        .btn-secundario {
            background: #e2e8f0;
            color: #334155;
            padding: 10px 18px;
            border-radius: 8px;
        }

        .btn-secundario:hover {
            background: #cbd5e1;
        }

        .tabla th,
        .tabla td {
            padding: 13px 16px;
            text-align: left;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            white-space: nowrap;
        }

        .tabla th {
            color: #64748b;
            font-size: 12px;
            text-transform: uppercase;
            background: #f8fafc;
        }

        .tabla td {
            font-size: 13px;
            color: #334155;
        }

        @media (max-width: 640px) {

            .grid-form {
                grid-template-columns: 1fr !important;
            }

        }

    </style>

</head>

<body class="text-slate-800">

<div class="max-w-7xl mx-auto px-5 py-8">

    <!-- ENCABEZADO -->

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-8">

        <div>

            <h1 class="text-2xl font-bold text-slate-900">
                Control de Versiones
            </h1>

            <p class="text-sm text-slate-500 mt-1">
                Administración y registro de versiones e implementaciones.
            </p>

        </div>

        <button
            type="button"
            onclick="abrirNuevo()"
            class="btn-azul"
        >
            + Nueva versión
        </button>

    </div>

    <?php if ($mensaje): ?>

        <div class="mb-5 p-4 rounded-lg bg-green-100 text-green-800">
            <?= limpiar($mensaje) ?>
        </div>

    <?php endif; ?>

    <!-- TABLA PRINCIPAL -->

    <div class="bg-white rounded-xl shadow-sm border border-slate-200">

        <div class="p-5 border-b border-slate-200">

            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">

                <div>

                    <h2 class="font-bold text-lg">
                        Versiones registradas
                    </h2>

                    <p class="text-xs text-slate-500 mt-1">
                        <?= count($versiones) ?> registros encontrados
                    </p>

                </div>

                <form
                    method="GET"
                    class="flex flex-col sm:flex-row gap-2 w-full lg:w-auto"
                >

                    <input
                        type="text"
                        name="buscar"
                        value="<?= limpiar($buscar) ?>"
                        placeholder="Buscar versiones..."
                        class="campo w-full sm:w-72"
                    >

                    <div class="flex gap-2">

                        <button
                            type="submit"
                            class="btn-azul whitespace-nowrap"
                        >
                            Buscar
                        </button>

                        <a
                            href="control_versiones.php"
                            class="btn-secundario whitespace-nowrap flex items-center justify-center"
                        >
                            Limpiar filtro
                        </a>

                    </div>

                </form>

            </div>

        </div>

        <div class="overflow-x-auto">

            <table class="tabla w-full text-sm">

                <thead>

                    <tr>
                        <th>ID</th>
                        <th>Fecha</th>
                        <th>Versión</th>
                        <th>Descripción</th>
                        <th>Contacto</th>
                        <th>Estado</th>
                        <th>Fecha implementación</th>
                        <th>Observación</th>
                        <th>Detalles</th>
                        <th>Acciones</th>
                    </tr>

                </thead>

                <tbody>

                    <?php if ($versiones): ?>

                        <?php foreach ($versiones as $version): ?>

                            <?php
                                $idJson = json_encode(
                                    (string)$version['Id'],
                                    JSON_HEX_TAG |
                                    JSON_HEX_APOS |
                                    JSON_HEX_AMP |
                                    JSON_HEX_QUOT
                                );
                            ?>

                            <tr class="hover:bg-slate-50">

                                <td class="font-semibold">
                                    <?= limpiar($version['Id']) ?>
                                </td>

                                <td>
                                    <?= limpiar(date(
                                        'd/m/Y',
                                        strtotime($version['Fecha'])
                                    )) ?>
                                </td>

                                <td class="font-semibold">
                                    <?= limpiar($version['Version']) ?>
                                </td>

                                <td class="min-w-[180px]">
                                    <?= limpiar($version['Descripcion']) ?>
                                </td>

                                <td>
                                    <?= limpiar($version['Contacto']) ?>
                                </td>

                                <td>

                                    <span class="inline-block px-2 py-1 rounded-full bg-blue-100 text-blue-700 text-xs font-semibold">
                                        <?= limpiar($version['Estado']) ?>
                                    </span>

                                </td>

                                <td>
                                    <?= $version['Fecha_Implementacion']
                                        ? limpiar(date(
                                            'd/m/Y',
                                            strtotime($version['Fecha_Implementacion'])
                                        ))
                                        : '—'
                                    ?>
                                </td>

                                <td class="min-w-[150px]">
                                    <?= limpiar($version['Observacion'] ?? '') ?>
                                </td>

                                <td class="text-center">
                                    <?= limpiar($version['Cantidad_Detalles']) ?>
                                </td>

                                <td class="whitespace-nowrap">

                                    <div class="inline-flex items-center gap-4">

                                        <button
                                            type="button"
                                            onclick='verDetalle(<?= $idJson ?>)'
                                            class="text-blue-600 hover:text-blue-800 font-semibold"
                                        >
                                            Ver
                                        </button>

                                        <button
                                            type="button"
                                            onclick='abrirEditar(<?= $idJson ?>)'
                                            class="text-amber-600 hover:text-amber-800 font-semibold"
                                        >
                                            Editar
                                        </button>

                                        <button
                                            type="button"
                                            onclick='confirmarEliminar(<?= $idJson ?>)'
                                            class="text-red-600 hover:text-red-800 font-bold"
                                        >
                                            Eliminar
                                        </button>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="10" class="text-center py-10 text-slate-400">
                                No se encontraron versiones registradas.
                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

<!-- ================================================== -->
<!-- MODAL REGISTRAR / EDITAR -->
<!-- ================================================== -->

<dialog id="modalFormulario">

    <form method="POST" id="formVersion" class="p-6 sm:p-8">

        <input type="hidden" name="accion" id="accionFormulario" value="registrar">

        <input type="hidden" name="buscar" value="<?= limpiar($buscar) ?>">

        <div class="flex justify-between items-center mb-7">

            <div>

                <h2 class="text-xl font-bold text-slate-900" id="tituloFormulario">
                    Nueva versión
                </h2>

                <p class="text-sm text-slate-500 mt-1">
                    Completa la información general y agrega los detalles correspondientes.
                </p>

            </div>

            <button
                type="button"
                onclick="document.getElementById('modalFormulario').close()"
                class="text-2xl text-slate-400 hover:text-slate-800"
            >
                &times;
            </button>

        </div>

        <!-- INFORMACIÓN GENERAL -->

        <div class="mb-7">

            <h3 class="font-bold text-slate-700 mb-4">
                01. Información general
            </h3>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 grid-form">

                <div>

                    <label class="etiqueta">ID *</label>

                    <input
                        type="text"
                        name="id_version"
                        id="idVersionFormulario"
                        maxlength="20"
                        class="campo"
                        placeholder="Ej. 1.1"
                        required
                    >

                    <p class="text-xs text-slate-400 mt-1">
                        Ingresa un identificador único, por ejemplo 1.1 o 2.1.
                    </p>

                </div>

                <div>

                    <label class="etiqueta">Fecha *</label>

                    <input
                        type="date"
                        name="fecha"
                        id="fecha"
                        class="campo"
                        required
                    >

                </div>

                <div>

                    <label class="etiqueta">Versión *</label>

                    <input
                        type="text"
                        name="version"
                        id="version"
                        maxlength="50"
                        class="campo"
                        placeholder="Ej. 1.0.0"
                        required
                    >

                </div>

                <div>

                    <label class="etiqueta">Contacto *</label>

                    <input
                        type="text"
                        name="contacto"
                        id="contacto"
                        maxlength="150"
                        class="campo"
                        required
                    >

                </div>

                <div>

                    <label class="etiqueta">Estado *</label>

                    <input
                        type="text"
                        name="estado"
                        id="estado"
                        maxlength="50"
                        class="campo"
                        placeholder="Ej. Pendiente, Implementado..."
                        required
                    >

                </div>

                <div class="md:col-span-2">

                    <label class="etiqueta">Descripción *</label>

                    <input
                        type="text"
                        name="descripcion"
                        id="descripcion"
                        maxlength="250"
                        class="campo"
                        required
                    >

                </div>

                <div>

                    <label class="etiqueta">Fecha de implementación</label>

                    <input
                        type="date"
                        name="fecha_implementacion"
                        id="fechaImplementacion"
                        class="campo"
                    >

                </div>

                <div>

                    <label class="etiqueta">Observación</label>

                    <input
                        type="text"
                        name="observacion"
                        id="observacion"
                        maxlength="250"
                        class="campo"
                    >

                </div>

            </div>

        </div>

        <!-- DETALLES -->

        <div class="mb-6">

            <h3 class="font-bold text-slate-700 mb-1">
                02. Detalles de la versión
            </h3>

            <p class="text-sm text-slate-500 mb-4">
                Agrega los sistemas y ramas relacionados con esta versión.
            </p>

            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4">

                <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-3 mb-4">

                    <div>

                        <p class="font-semibold text-slate-700">
                            Sistemas relacionados
                        </p>

                        <p class="text-xs text-slate-500 mt-1">
                            Puedes agregar tantos detalles como necesites.
                        </p>

                    </div>

                    <button
                        type="button"
                        onclick="agregarDetalle()"
                        class="btn-azul"
                    >
                        + Agregar detalle
                    </button>

                </div>

                <div id="contenedorDetalles" class="space-y-4"></div>

            </div>

        </div>

        <!-- BOTONES -->

        <div class="flex flex-col-reverse sm:flex-row justify-end gap-3 border-t border-slate-200 pt-5">

            <button
                type="button"
                onclick="document.getElementById('modalFormulario').close()"
                class="btn-secundario"
            >
                Cancelar
            </button>

            <button
                type="submit"
                id="botonGuardar"
                class="btn-azul"
            >
                Guardar versión
            </button>

        </div>

    </form>

</dialog>

<!-- ================================================== -->
<!-- MODAL DETALLE -->
<!-- ================================================== -->

<dialog id="modalDetalle">

    <div class="p-5 sm:p-6">

        <div class="flex justify-between items-center mb-5">

            <div>

                <h2 class="text-xl font-bold text-slate-900">
                    Detalle de la versión
                </h2>

                <p class="text-sm text-slate-500 mt-1">
                    Información general y sistemas relacionados.
                </p>

            </div>

            <button
                type="button"
                onclick="document.getElementById('modalDetalle').close()"
                class="text-2xl text-slate-400 hover:text-slate-800"
            >
                &times;
            </button>

        </div>

        <div id="contenidoDetalle"></div>

        <!-- BOTONES: DESCARGAR PDF Y CERRAR -->

        <div class="flex flex-col-reverse sm:flex-row justify-between gap-3 border-t border-slate-200 pt-4 mt-5">

            <form
                action="pdf_control_versiones.php"
                method="GET"
                target="_blank"
            >

                <input
                    type="hidden"
                    name="id"
                    id="pdfIdVersion"
                >

                <button
                    type="submit"
                    class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg font-semibold"
                >
                    Descargar PDF
                </button>

            </form>

            <button
                type="button"
                onclick="document.getElementById('modalDetalle').close()"
                class="btn-secundario"
            >
                Cerrar
            </button>

        </div>

    </div>

</dialog>

<!-- ================================================== -->
<!-- MODAL CONFIRMAR ELIMINACIÓN -->
<!-- ================================================== -->

<dialog id="modalEliminar">

    <form method="POST" class="p-6 sm:p-7">

        <input type="hidden" name="accion" value="eliminar">

        <input type="hidden" name="id_version" id="eliminarId">

        <input type="hidden" name="buscar" value="<?= limpiar($buscar) ?>">

        <div class="mb-6">

            <h2 class="text-lg font-bold text-slate-900">
                Eliminar versión
            </h2>

            <p class="text-sm text-slate-600 mt-2">

                ¿Estás seguro de que deseas eliminar la versión
                <strong id="eliminarTexto"></strong>?

                También se eliminarán todos sus detalles relacionados.

            </p>

        </div>

        <div class="flex justify-end gap-3 border-t border-slate-200 pt-5">

            <button
                type="button"
                onclick="document.getElementById('modalEliminar').close()"
                class="btn-secundario"
            >
                Cancelar
            </button>

            <button
                type="submit"
                class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg font-semibold"
            >
                Eliminar
            </button>

        </div>

    </form>

</dialog>

<!-- ================================================== -->
<!-- MODAL DE ALERTA PERSONALIZADA -->
<!-- ================================================== -->

<dialog id="modalAlerta">

    <div class="p-6 sm:p-7">

        <div class="flex items-start gap-4 mb-6">

            <div class="flex-shrink-0 w-12 h-12 rounded-full bg-amber-100 flex items-center justify-center">

                <svg xmlns="http://www.w3.org/2000/svg"
                    class="w-6 h-6 text-amber-600"
                    fill="none"
                    viewBox="0 0 24 24"
                    stroke="currentColor"
                    stroke-width="2">

                    <path
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        d="M12 9v4m0 4h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"
                    />

                </svg>

            </div>

            <div class="min-w-0">

                <h2 id="tituloAlerta" class="text-lg font-bold text-slate-900">
                    Atención
                </h2>

                <p id="mensajeAlerta" class="text-sm text-slate-600 mt-2">
                    Mensaje de alerta.
                </p>

            </div>

        </div>

        <div class="flex justify-end border-t border-slate-200 pt-4">

            <button
                type="button"
                onclick="cerrarAlerta()"
                class="btn-azul"
            >
                Entendido
            </button>

        </div>

    </div>

</dialog>

<script>

// ==================================================
// DATOS PHP
// ==================================================

const datosVersiones = <?= json_encode(
    $datosVersiones,
    JSON_UNESCAPED_UNICODE |
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_AMP |
    JSON_HEX_QUOT
) ?>;

// ==================================================
// FUNCIONES AUXILIARES
// ==================================================

function escapeHTML(valor) {

    return String(valor ?? '').replace(/[&<>"']/g, caracter => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    })[caracter]);

}

// Normalizar nombres para comparar sistemas.

function normalizarSistema(valor) {

    return String(valor ?? '')
        .trim()
        .toLocaleLowerCase('es');

}

// ==================================================
// ALERTAS PERSONALIZADAS
// ==================================================

let elementoEnfoqueAlerta = null;

function mostrarAlerta(mensaje, titulo = 'Atención', elementoEnfoque = null) {

    document.getElementById('tituloAlerta').textContent = titulo;

    document.getElementById('mensajeAlerta').textContent = mensaje;

    elementoEnfoqueAlerta = elementoEnfoque;

    document.getElementById('modalAlerta').showModal();

}

function cerrarAlerta() {

    document.getElementById('modalAlerta').close();

    if (elementoEnfoqueAlerta) {

        elementoEnfoqueAlerta.focus();

        elementoEnfoqueAlerta = null;

    }

}

// ==================================================
// VALIDAR ID DUPLICADO
// ==================================================

document.getElementById('idVersionFormulario').addEventListener('blur', function() {

    const id = this.value.trim();

    if (!id) {
        return;
    }

    const accion = document.getElementById('accionFormulario').value;

    // Solo validar cuando se está registrando una versión nueva.

    if (accion !== 'registrar') {
        return;
    }

    if (Object.prototype.hasOwnProperty.call(datosVersiones, id)) {

        this.value = '';

        mostrarAlerta(
            'El ID "' + id + '" ya se encuentra registrado. Ingresa uno diferente.',
            'ID duplicado',
            this
        );

    }

});

// ==================================================
// VALIDAR SISTEMAS DUPLICADOS
// ==================================================

document.getElementById('contenedorDetalles').addEventListener('change', function(event) {

    if (!event.target.matches('input[name="sistemas[]"]')) {
        return;
    }

    const campoActual = event.target;

    const sistema = normalizarSistema(campoActual.value);

    if (!sistema) {
        return;
    }

    const campos = this.querySelectorAll('input[name="sistemas[]"]');

    let duplicado = false;

    campos.forEach(campo => {

        if (
            campo !== campoActual &&
            normalizarSistema(campo.value) === sistema
        ) {
            duplicado = true;
        }

    });

    if (duplicado) {

        const nombreSistema = campoActual.value.trim();

        campoActual.value = '';

        mostrarAlerta(
            'El sistema "' + nombreSistema + '" ya fue agregado. No puedes registrar sistemas duplicados.',
            'Sistema duplicado',
            campoActual
        );

    }

});

// ==================================================
// AGREGAR DETALLE
// ==================================================

function agregarDetalle(detalle = null) {

    const contenedor = document.getElementById('contenedorDetalles');

    const fila = document.createElement('div');

    fila.className = `
        detalle-fila
        bg-white
        border
        border-slate-200
        rounded-lg
        p-4
    `;

    fila.innerHTML = `

        <div class="flex justify-between items-center mb-4">

            <p class="font-semibold text-sm text-slate-700">
                Detalle
            </p>

            <button
                type="button"
                class="text-red-600 hover:text-red-800 font-semibold text-sm"
                onclick="this.closest('.detalle-fila').remove()"
                title="Eliminar detalle"
            >
                Eliminar ✕
            </button>

        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3 grid-form">

            <div>

                <label class="etiqueta">Sistema *</label>

                <input
                    type="text"
                    name="sistemas[]"
                    maxlength="150"
                    class="campo"
                    required
                    value="${escapeHTML(detalle?.Sistema ?? '')}"
                >

            </div>

            <div>

                <label class="etiqueta">Rama *</label>

                <input
                    type="text"
                    name="ramas[]"
                    maxlength="150"
                    class="campo"
                    required
                    value="${escapeHTML(detalle?.Rama ?? '')}"
                >

            </div>

            <div>

                <label class="etiqueta">Contacto *</label>

                <input
                    type="text"
                    name="contactos[]"
                    maxlength="150"
                    class="campo"
                    required
                    value="${escapeHTML(detalle?.Contacto ?? '')}"
                >

            </div>

            <div>

                <label class="etiqueta">Estado *</label>

                <input
                    type="text"
                    name="estados[]"
                    maxlength="50"
                    class="campo"
                    required
                    value="${escapeHTML(detalle?.Estado ?? '')}"
                >

            </div>

            <div class="md:col-span-2">

                <label class="etiqueta">Descripción *</label>

                <input
                    type="text"
                    name="descripciones[]"
                    maxlength="250"
                    class="campo"
                    required
                    value="${escapeHTML(detalle?.Descripcion ?? '')}"
                >

            </div>

        </div>

    `;

    contenedor.appendChild(fila);

}

// ==================================================
// LIMPIAR FORMULARIO
// ==================================================

function limpiarFormulario() {

    document.getElementById('formVersion').reset();

    document.getElementById('accionFormulario').value = 'registrar';

    const campoId = document.getElementById('idVersionFormulario');

    campoId.readOnly = false;
    campoId.required = true;

    document.getElementById('tituloFormulario').textContent =
        'Nueva versión';

    document.getElementById('botonGuardar').textContent =
        'Guardar versión';

    document.getElementById('contenedorDetalles').innerHTML = '';

}

// ==================================================
// ABRIR MODAL NUEVO
// ==================================================

function abrirNuevo() {

    limpiarFormulario();

    agregarDetalle();

    document.getElementById('modalFormulario').showModal();

}

// ==================================================
// ABRIR MODAL EDITAR
// ==================================================

function abrirEditar(id) {

    const version = datosVersiones[id];

    if (!version) {

        mostrarAlerta(
            'No se pudo cargar la información de esta versión.',
            'Error al cargar'
        );

        return;
    }

    limpiarFormulario();

    document.getElementById('accionFormulario').value = 'editar';

    const campoId = document.getElementById('idVersionFormulario');

    campoId.value = version.Id;
    campoId.readOnly = true;

    document.getElementById('tituloFormulario').textContent =
        'Editar versión #' + version.Id;

    document.getElementById('botonGuardar').textContent =
        'Guardar cambios';

    document.getElementById('fecha').value = version.Fecha;

    document.getElementById('version').value = version.Version;

    document.getElementById('descripcion').value = version.Descripcion;

    document.getElementById('contacto').value = version.Contacto;

    document.getElementById('estado').value = version.Estado;

    document.getElementById('fechaImplementacion').value =
        version.Fecha_Implementacion;

    document.getElementById('observacion').value = version.Observacion;

    if (version.Detalles.length) {

        version.Detalles.forEach(detalle => {
            agregarDetalle(detalle);
        });

    } else {

        agregarDetalle();

    }

    document.getElementById('modalFormulario').showModal();

}

// ==================================================
// VER DETALLE
// ==================================================

function verDetalle(id) {

    const version = datosVersiones[id];

    if (!version) {

        mostrarAlerta(
            'No se pudo cargar la información de esta versión.',
            'Error al cargar'
        );

        return;
    }

    let filasDetalles = '';

    if (version.Detalles.length) {

        filasDetalles = version.Detalles.map(detalle => `

            <tr class="hover:bg-slate-50">

                <td class="px-3 py-3 border-b border-slate-100">
                    ${escapeHTML(detalle.Sistema)}
                </td>

                <td class="px-3 py-3 border-b border-slate-100">
                    ${escapeHTML(detalle.Rama)}
                </td>

                <td class="px-3 py-3 border-b border-slate-100">
                    ${escapeHTML(detalle.Contacto)}
                </td>

                <td class="px-3 py-3 border-b border-slate-100">
                    ${escapeHTML(detalle.Descripcion)}
                </td>

                <td class="px-3 py-3 border-b border-slate-100">
                    ${escapeHTML(detalle.Estado)}
                </td>

            </tr>

        `).join('');

    } else {

        filasDetalles = `
            <tr>
                <td colspan="5" class="text-center p-5 text-slate-400">
                    No hay detalles registrados.
                </td>
            </tr>
        `;

    }

    document.getElementById('contenidoDetalle').innerHTML = `

        <!-- INFORMACIÓN GENERAL -->

        <div class="mb-5">

            <h3 class="font-bold text-slate-800 mb-3">
                Información general
            </h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">

                <div class="bg-white border border-slate-200 rounded-lg p-3">

                    <p class="text-xs font-bold text-slate-500 uppercase">
                        ID
                    </p>

                    <p class="font-semibold mt-1">
                        ${escapeHTML(version.Id)}
                    </p>

                </div>

                <div class="bg-white border border-slate-200 rounded-lg p-3">

                    <p class="text-xs font-bold text-slate-500 uppercase">
                        Versión
                    </p>

                    <p class="font-semibold mt-1">
                        ${escapeHTML(version.Version)}
                    </p>

                </div>

                <div class="bg-white border border-slate-200 rounded-lg p-3">

                    <p class="text-xs font-bold text-slate-500 uppercase">
                        Fecha
                    </p>

                    <p class="font-semibold mt-1">
                        ${escapeHTML(version.Fecha.split('-').reverse().join('/'))}
                    </p>

                </div>

                <div class="bg-white border border-slate-200 rounded-lg p-3">

                    <p class="text-xs font-bold text-slate-500 uppercase">
                        Estado
                    </p>

                    <p class="font-semibold mt-1">
                        ${escapeHTML(version.Estado)}
                    </p>

                </div>

                <div class="bg-white border border-slate-200 rounded-lg p-3 sm:col-span-2">

                    <p class="text-xs font-bold text-slate-500 uppercase">
                        Descripción
                    </p>

                    <p class="font-medium mt-1 whitespace-pre-wrap">
                        ${escapeHTML(version.Descripcion)}
                    </p>

                </div>

                <div class="bg-white border border-slate-200 rounded-lg p-3">

                    <p class="text-xs font-bold text-slate-500 uppercase">
                        Contacto
                    </p>

                    <p class="font-semibold mt-1">
                        ${escapeHTML(version.Contacto)}
                    </p>

                </div>

                <div class="bg-white border border-slate-200 rounded-lg p-3">

                    <p class="text-xs font-bold text-slate-500 uppercase">
                        Fecha de implementación
                    </p>

                    <p class="font-semibold mt-1">
                        ${version.Fecha_Implementacion
                            ? escapeHTML(version.Fecha_Implementacion.split('-').reverse().join('/'))
                            : '—'
                        }
                    </p>

                </div>

                <div class="bg-white border border-slate-200 rounded-lg p-3 sm:col-span-2">

                    <p class="text-xs font-bold text-slate-500 uppercase">
                        Observación
                    </p>

                    <p class="font-medium mt-1 whitespace-pre-wrap">
                        ${escapeHTML(version.Observacion || '—')}
                    </p>

                </div>

            </div>

        </div>

        <!-- DETALLES -->

        <div class="border-t border-slate-200 pt-5">

            <h3 class="font-bold text-slate-800 mb-3">
                Detalles de la versión
            </h3>

            <div class="overflow-x-auto border border-slate-200 rounded-lg">

                <table class="w-full text-sm">

                    <thead class="bg-slate-100">

                        <tr>

                            <th class="px-3 py-3 text-left text-xs uppercase text-slate-600">
                                Sistema
                            </th>

                            <th class="px-3 py-3 text-left text-xs uppercase text-slate-600">
                                Rama
                            </th>

                            <th class="px-3 py-3 text-left text-xs uppercase text-slate-600">
                                Contacto
                            </th>

                            <th class="px-3 py-3 text-left text-xs uppercase text-slate-600">
                                Descripción
                            </th>

                            <th class="px-3 py-3 text-left text-xs uppercase text-slate-600">
                                Estado
                            </th>

                        </tr>

                    </thead>

                    <tbody>
                        ${filasDetalles}
                    </tbody>

                </table>

            </div>

        </div>

    `;

    // Asignar el ID de la versión al formulario de descarga del PDF.

    document.getElementById('pdfIdVersion').value = version.Id;

    document.getElementById('modalDetalle').showModal();

}

// ==================================================
// CONFIRMAR ELIMINACIÓN
// ==================================================

function confirmarEliminar(id) {

    const version = datosVersiones[id];

    if (!version) {

        mostrarAlerta(
            'No se encontró la versión seleccionada.',
            'Versión no encontrada'
        );

        return;
    }

    document.getElementById('eliminarId').value = version.Id;

    document.getElementById('eliminarTexto').textContent =
        version.Version + ' (#' + version.Id + ')';

    document.getElementById('modalEliminar').showModal();

}

// ==================================================
// CERRAR MODALES AL HACER CLIC FUERA
// ==================================================

document.querySelectorAll('dialog').forEach(dialog => {

    dialog.addEventListener('click', function(event) {

        if (event.target === this) {
            this.close();
        }

    });

});

</script>

</body>
</html>
