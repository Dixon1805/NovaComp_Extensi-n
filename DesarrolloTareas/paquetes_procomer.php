
<?php
session_start();
require_once 'conexion.php';

$service = 15;
$category = 1;

$mensaje = $_SESSION['mensaje_procomer'] ?? null;
unset($_SESSION['mensaje_procomer']);
$error = null;

function limpiar($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function redireccionar(): void {
    $buscar = $_POST['buscar'] ?? $_GET['buscar'] ?? '';
    $mes = $_POST['filtro_mes'] ?? $_GET['mes'] ?? '';
    $anio = $_POST['filtro_anio'] ?? $_GET['anio'] ?? '';

    $parametros = [];

    if ($buscar !== '') $parametros['buscar'] = $buscar;
    if ($mes !== '') $parametros['mes'] = $mes;
    if ($anio !== '') $parametros['anio'] = $anio;

    header('Location: paquetes_procomer.php' . ($parametros ? '?' . http_build_query($parametros) : ''));
    exit;
}

function validarActividades($conexion, array $ids, array $estimaciones, array $observaciones, int $service, int $category): array {

    if (count($ids) !== count($estimaciones) || count($ids) !== count($observaciones)) {
        throw new Exception('Los datos de las actividades no son válidos.');
    }

    if (!$ids) {
        throw new Exception('Debes agregar al menos una actividad.');
    }

    $resultado = [];

    $validar = $conexion->prepare("
        SELECT COUNT(*)
        FROM dbo.Item
        WHERE cod_service = ?
        AND cod_category = ?
        AND cod_item = ?
        AND item_is_active = 1
    ");

    foreach ($ids as $i => $id) {

        $idItem = filter_var($id, FILTER_VALIDATE_INT);
        $estimacion = $estimaciones[$i] ?? '';
        $observacion = trim((string)($observaciones[$i] ?? ''));

        if (
            $idItem === false ||
            $idItem <= 0 ||
            $estimacion === '' ||
            !is_numeric($estimacion) ||
            (float)$estimacion < 0
        ) {
            throw new Exception('Verifica la actividad y su estimación de horas.');
        }

        if (isset($resultado[$idItem])) {
            throw new Exception('No puedes agregar una misma actividad dos veces.');
        }

        if (mb_strlen($observacion, 'UTF-8') > 500) {
            throw new Exception('Una observación supera los 500 caracteres permitidos.');
        }

        $validar->execute([$service, $category, $idItem]);

        if (!$validar->fetchColumn()) {
            throw new Exception('Una de las actividades seleccionadas ya no está disponible.');
        }

        $resultado[$idItem] = [
            'estimacion' => (float)$estimacion,
            'observaciones' => $observacion
        ];
    }

    return $resultado;
}

// ======================================================
// PROCESAMIENTO DE FORMULARIOS
// ======================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $accion = $_POST['accion'] ?? '';

    // ELIMINAR PAQUETE
    if ($accion === 'eliminar') {

        try {

            $id = trim($_POST['Id_Paquete'] ?? '');

            if ($id === '') {
                throw new Exception('El identificador del paquete no es válido.');
            }

            $stmt = $conexion->prepare("
                SELECT COUNT(*)
                FROM dbo.PaquetesProcomer
                WHERE Id = ?
            ");

            $stmt->execute([$id]);

            if (!$stmt->fetchColumn()) {
                throw new Exception('El paquete que intentas eliminar no existe.');
            }

            $stmt = $conexion->prepare("
                DELETE FROM dbo.PaquetesProcomer
                WHERE Id = ?
            ");

            $stmt->execute([$id]);

            $_SESSION['mensaje_procomer'] = [
                'tipo' => 'success',
                'texto' => 'El paquete y sus actividades se eliminaron correctamente.'
            ];

        } catch (Throwable $e) {

            $_SESSION['mensaje_procomer'] = [
                'tipo' => 'error',
                'texto' => 'No se pudo eliminar el paquete: ' . $e->getMessage()
            ];
        }

        redireccionar();
    }

    // REGISTRAR Y EDITAR PAQUETE
    if (in_array($accion, ['registrar', 'editar'], true)) {

        try {

            $id = trim($_POST['Id'] ?? '');

            $mes = filter_var($_POST['Mes'] ?? null, FILTER_VALIDATE_INT);
            $anio = filter_var($_POST['Año'] ?? null, FILTER_VALIDATE_INT);

            $requerimiento = trim($_POST['Requerimiento'] ?? '');
            $consultor = trim($_POST['Consultor'] ?? '');

            $ids = $_POST['actividad_id'] ?? [];
            $estimaciones = $_POST['actividad_estimacion'] ?? [];
            $observaciones = $_POST['actividad_observaciones'] ?? [];

            if (
                $id === '' ||
                $mes === false ||
                $anio === false ||
                $requerimiento === '' ||
                $consultor === ''
            ) {
                throw new Exception('Completa todos los campos obligatorios.');
            }

            if (!preg_match('/^[0-9]+(?:\.[0-9]+)*$/', $id)) {
                throw new Exception('El ID debe contener números y, opcionalmente, puntos. Ejemplo: 2.10.');
            }

            if ($mes < 1 || $mes > 12) {
                throw new Exception('Selecciona un mes válido.');
            }

            if ($anio < 2000 || $anio > 2100) {
                throw new Exception('Ingresa un año válido entre 2000 y 2100.');
            }

            if (
                mb_strlen($id, 'UTF-8') > 20 ||
                mb_strlen($requerimiento, 'UTF-8') > 250 ||
                mb_strlen($consultor, 'UTF-8') > 50
            ) {
                throw new Exception('Uno de los campos supera la longitud permitida.');
            }

            if (
                !is_array($ids) ||
                !is_array($estimaciones) ||
                !is_array($observaciones)
            ) {
                throw new Exception('Los datos de las actividades no son válidos.');
            }

            $actividadesValidas = validarActividades(
                $conexion,
                $ids,
                $estimaciones,
                $observaciones,
                $service,
                $category
            );

            $total = array_sum(array_column($actividadesValidas, 'estimacion'));

            $conexion->beginTransaction();

            if ($accion === 'registrar') {

                $stmt = $conexion->prepare("
                    INSERT INTO dbo.PaquetesProcomer
                    (Id, Mes, Año, Requerimiento, Consultor, Total)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $id,
                    $mes,
                    $anio,
                    $requerimiento,
                    $consultor,
                    $total
                ]);

            } else {

                $stmt = $conexion->prepare("
                    SELECT COUNT(*)
                    FROM dbo.PaquetesProcomer
                    WHERE Id = ?
                ");

                $stmt->execute([$id]);

                if (!$stmt->fetchColumn()) {
                    throw new Exception('El paquete que intentas editar no existe.');
                }

                $stmt = $conexion->prepare("
                    UPDATE dbo.PaquetesProcomer
                    SET Mes = ?,
                        Año = ?,
                        Requerimiento = ?,
                        Consultor = ?,
                        Total = ?
                    WHERE Id = ?
                ");

                $stmt->execute([
                    $mes,
                    $anio,
                    $requerimiento,
                    $consultor,
                    $total,
                    $id
                ]);

                // Se reemplazan las actividades anteriores
                // con los valores actualizados del formulario.

                $stmt = $conexion->prepare("
                    DELETE FROM dbo.Actividad_PaquetesProcomer
                    WHERE Id_Paquete = ?
                ");

                $stmt->execute([$id]);
            }

            // Insertar las actividades
            $insertar = $conexion->prepare("
                INSERT INTO dbo.Actividad_PaquetesProcomer
                (
                    Id_Paquete,
                    cod_service,
                    cod_category,
                    cod_item,
                    Estimacion,
                    Observaciones
                )
                VALUES (?, ?, ?, ?, ?, ?)
            ");

            foreach ($actividadesValidas as $idItem => $datos) {

                $insertar->execute([
                    $id,
                    $service,
                    $category,
                    $idItem,
                    $datos['estimacion'],
                    $datos['observaciones'] !== '' ? $datos['observaciones'] : null
                ]);
            }

            $conexion->commit();

            $_SESSION['mensaje_procomer'] = [
                'tipo' => 'success',
                'texto' => $accion === 'registrar'
                    ? 'Paquete PROCOMER registrado correctamente.'
                    : 'Paquete PROCOMER actualizado correctamente.'
            ];

            redireccionar();

        } catch (Throwable $e) {

            if ($conexion->inTransaction()) {
                $conexion->rollBack();
            }

            $error = $e->getMessage();

            if (
                str_contains($error, '2601') ||
                str_contains($error, '2627')
            ) {
                $error = 'Ya existe un paquete con ese ID.';
            }
        }
    }
}

// ======================================================
// CATÁLOGO DE ACTIVIDADES
// ======================================================

$stmt = $conexion->prepare("
    SELECT cod_item, item_name
    FROM dbo.Item
    WHERE cod_service = ?
    AND cod_category = ?
    AND item_is_active = 1
    ORDER BY cod_item
");

$stmt->execute([$service, $category]);

$actividades = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ======================================================
// FILTROS Y LISTADO DE PAQUETES
// ======================================================

$busqueda = trim($_GET['buscar'] ?? '');
$filtroMes = trim($_GET['mes'] ?? '');
$filtroAnio = trim($_GET['anio'] ?? '');

$sql = "
    SELECT
        P.Id,
        P.Mes,
        P.Año,
        P.Requerimiento,
        P.Consultor,
        P.Total,
        (
            SELECT COUNT(*)
            FROM dbo.Actividad_PaquetesProcomer D
            WHERE D.Id_Paquete = P.Id
        ) AS Cantidad_Actividades
    FROM dbo.PaquetesProcomer P
    WHERE (
        P.Id LIKE ?
        OR P.Requerimiento LIKE ?
        OR P.Consultor LIKE ?
    )
";

$parametros = [];

$termino = '%' . $busqueda . '%';

$parametros[] = $termino;
$parametros[] = $termino;
$parametros[] = $termino;

if (
    $filtroMes !== '' &&
    ctype_digit($filtroMes) &&
    (int)$filtroMes >= 1 &&
    (int)$filtroMes <= 12
) {
    $sql .= " AND P.Mes = ?";
    $parametros[] = (int)$filtroMes;
}

if ($filtroAnio !== '' && ctype_digit($filtroAnio)) {
    $sql .= " AND P.Año = ?";
    $parametros[] = (int)$filtroAnio;
}

$sql .= " ORDER BY P.Id ASC";

$stmt = $conexion->prepare($sql);
$stmt->execute($parametros);

$paquetes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ======================================================
// CARGAR DETALLES DE LOS PAQUETES
// ======================================================

$detallesPaquetes = [];

if ($paquetes) {

    $idsPaquetes = array_column($paquetes, 'Id');

    $marcadores = implode(',', array_fill(0, count($idsPaquetes), '?'));

    $sqlDetalles = "
        SELECT
            P.Id,
            P.Mes,
            P.Año,
            P.Requerimiento,
            P.Consultor,
            P.Total,
            D.cod_item,
            I.item_name,
            D.Estimacion,
            D.Observaciones
        FROM dbo.PaquetesProcomer P
        LEFT JOIN dbo.Actividad_PaquetesProcomer D
            ON D.Id_Paquete = P.Id
        LEFT JOIN dbo.Item I
            ON I.cod_service = D.cod_service
            AND I.cod_category = D.cod_category
            AND I.cod_item = D.cod_item
        WHERE P.Id IN ($marcadores)
        ORDER BY P.Año DESC, P.Mes DESC, P.Id, D.Id
    ";

    $stmt = $conexion->prepare($sqlDetalles);
    $stmt->execute($idsPaquetes);

    while ($fila = $stmt->fetch(PDO::FETCH_ASSOC)) {

        $idActual = $fila['Id'];

        if (!isset($detallesPaquetes[$idActual])) {

            $detallesPaquetes[$idActual] = [
                'Id' => $fila['Id'],
                'Mes' => (int)$fila['Mes'],
                'Año' => (int)$fila['Año'],
                'Requerimiento' => $fila['Requerimiento'],
                'Consultor' => $fila['Consultor'],
                'Total' => (float)$fila['Total'],
                'Actividades' => []
            ];
        }

        if ($fila['cod_item'] !== null) {

            $detallesPaquetes[$idActual]['Actividades'][] = [
                'id' => (int)$fila['cod_item'],
                'nombre' => $fila['item_name'] ?? 'Actividad no disponible',
                'estimacion' => (float)$fila['Estimacion'],
                'observaciones' => $fila['Observaciones'] ?? ''
            ];
        }
    }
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

$datosJS = json_encode(
    $detallesPaquetes,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);

$catalogoJS = json_encode(
    $actividades,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Paquetes PROCOMER</title>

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
    width: min(950px, 95%);
    max-height: 92vh;
    overflow-y: auto;
    box-shadow: 0 20px 60px rgba(0,0,0,.2);
}

dialog::backdrop {
    background: rgba(15,23,42,.65);
    backdrop-filter: blur(3px);
}

#modalEliminar {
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
    box-shadow: 0 0 0 3px rgba(37,99,235,.1);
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

th, td {
    padding: 13px 16px;
    text-align: left;
    white-space: nowrap;
}

th {
    color: #64748b;
    font-size: 12px;
    text-transform: uppercase;
    background: #f8fafc;
}

td {
    font-size: 13px;
    color: #334155;
}

@media(max-width:640px) {
    .grid-form {
        grid-template-columns: 1fr !important;
    }
}

</style>

</head>

<body class="text-slate-800">

<div class="max-w-7xl mx-auto px-5 py-8">

    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-8">

        <div>
            <h1 class="text-2xl font-bold text-slate-900">
                Paquetes PROCOMER
            </h1>

            <p class="text-sm text-slate-500 mt-1">
                Administración de requerimientos y estimaciones de actividades
            </p>
        </div>

        <button
            type="button"
            onclick="abrirNuevo()"
            class="btn-azul"
        >
            + Nuevo paquete
        </button>

    </div>

    <?php if ($mensaje): ?>

        <div class="mb-5 p-4 rounded-lg <?= ($mensaje['tipo'] ?? '') === 'success' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' ?>">
            <?= limpiar($mensaje['texto'] ?? '') ?>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="mb-5 p-4 rounded-lg bg-red-100 text-red-800">
            <?= limpiar($error) ?>
        </div>

    <?php endif; ?>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200">

        <div class="p-5 border-b border-slate-200 flex flex-col gap-4">

            <div>
                <h2 class="font-bold text-lg">
                    Paquetes registrados
                </h2>

                <p class="text-xs text-slate-500 mt-1">
                    <?= count($paquetes) ?> registros encontrados
                </p>
            </div>

            <form method="GET" class="grid grid-cols-1 sm:grid-cols-4 gap-3">

                <input
                    type="text"
                    name="buscar"
                    value="<?= limpiar($busqueda) ?>"
                    placeholder="Buscar por ID, requerimiento o consultor..."
                    class="campo sm:col-span-2"
                >

                <select name="mes" class="campo">

                    <option value="">Todos los meses</option>

                    <?php foreach ($meses as $num => $nombre): ?>

                        <option
                            value="<?= $num ?>"
                            <?= (string)$filtroMes === (string)$num ? 'selected' : '' ?>
                        >
                            <?= $nombre ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <div class="flex gap-2">

                    <input
                        type="number"
                        name="anio"
                        value="<?= limpiar($filtroAnio) ?>"
                        placeholder="Año"
                        class="campo"
                    >

                    <button type="submit" class="btn-azul">
                        Filtrar
                    </button>

                    <a
                        href="paquetes_procomer.php"
                        class="btn-secundario whitespace-nowrap flex items-center justify-center"
                    >
                        Limpiar filtro
                    </a>

                </div>

            </form>

        </div>

        <div class="overflow-x-auto">

            <table class="w-full">

                <thead>

                    <tr>
                        <th>ID</th>
                        <th>Mes</th>
                        <th>Año</th>
                        <th>Requerimiento</th>
                        <th>Consultor</th>
                        <th>Actividades</th>
                        <th>Total horas</th>
                        <th>Acciones</th>
                    </tr>

                </thead>

                <tbody>

                    <?php if ($paquetes): ?>

                        <?php foreach ($paquetes as $p): ?>

                            <tr class="border-t border-slate-100 hover:bg-slate-50">

                                <td class="font-semibold">
                                    <?= limpiar($p['Id']) ?>
                                </td>

                                <td>
                                    <?= limpiar($meses[(int)$p['Mes']] ?? $p['Mes']) ?>
                                </td>

                                <td>
                                    <?= (int)$p['Año'] ?>
                                </td>

                                <td
                                    class="max-w-sm truncate"
                                    title="<?= limpiar($p['Requerimiento']) ?>"
                                >
                                    <?= limpiar($p['Requerimiento']) ?>
                                </td>

                                <td>
                                    <?= limpiar($p['Consultor']) ?>
                                </td>

                                <td>
                                    <?= (int)$p['Cantidad_Actividades'] ?>
                                </td>

                                <td class="font-semibold">
                                    <?= number_format((float)$p['Total'], 2) ?> h
                                </td>

                                <td>

                                    <div class="flex items-center gap-3">

                                        <button
                                            type="button"
                                            data-accion-paquete="ver"
                                            data-id-paquete="<?= limpiar($p['Id']) ?>"
                                            class="text-blue-600 hover:text-blue-800 font-semibold"
                                        >
                                            Ver
                                        </button>

                                        <button
                                            type="button"
                                            data-accion-paquete="editar"
                                            data-id-paquete="<?= limpiar($p['Id']) ?>"
                                            class="text-amber-600 hover:text-amber-800 font-semibold"
                                        >
                                            Editar
                                        </button>

                                        <button
                                            type="button"
                                            data-accion-paquete="eliminar"
                                            data-id-paquete="<?= limpiar($p['Id']) ?>"
                                            class="text-red-600 hover:text-red-800 font-semibold"
                                        >
                                            Eliminar
                                        </button>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8" class="text-center py-10 text-slate-400">
                                No se encontraron paquetes registrados.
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

<dialog id="modalPaquete">

<form method="POST" id="formPaquete" class="p-6 sm:p-8">

    <input type="hidden" name="accion" id="accionFormulario" value="registrar">

    <input type="hidden" name="buscar" value="<?= limpiar($busqueda) ?>">

    <div class="flex justify-between items-center mb-7">

        <div>

            <h2 class="text-xl font-bold" id="tituloModal">
                Nuevo paquete PROCOMER
            </h2>

            <p class="text-sm text-slate-500 mt-1">
                Completa los datos y agrega las actividades correspondientes.
            </p>

        </div>

        <button
            type="button"
            onclick="cerrarModal()"
            class="text-2xl text-slate-400 hover:text-slate-800"
        >
            &times;
        </button>

    </div>

    <!-- INFORMACIÓN GENERAL -->

    <div class="mb-7">

        <h3 class="font-bold text-slate-700 mb-4">
            01. Información del requerimiento
        </h3>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 grid-form">

            <div>

                <label class="etiqueta">
                    ID del paquete *
                </label>

                <input
                    type="text"
                    name="Id"
                    id="campoId"
                    class="campo"
                    maxlength="20"
                    placeholder="Ej. 2.10"
                    required
                >

            </div>

            <div>

                <label class="etiqueta">
                    Consultor *
                </label>

                <input
                    type="text"
                    name="Consultor"
                    id="campoConsultor"
                    class="campo"
                    maxlength="50"
                    required
                >

            </div>

            <div>

                <label class="etiqueta">
                    Mes *
                </label>

                <select
                    name="Mes"
                    id="campoMes"
                    class="campo"
                    required
                >

                    <option value="">
                        Seleccionar mes...
                    </option>

                    <?php foreach ($meses as $num => $nombre): ?>

                        <option value="<?= $num ?>">
                            <?= $nombre ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div>

                <label class="etiqueta">
                    Año *
                </label>

                <input
                    type="number"
                    name="Año"
                    id="campoAnio"
                    class="campo"
                    min="2000"
                    max="2100"
                    value="<?= date('Y') ?>"
                    required
                >

            </div>

        </div>

        <div class="mt-4">

            <label class="etiqueta">
                Requerimiento *
            </label>

            <textarea
                name="Requerimiento"
                id="campoRequerimiento"
                class="campo"
                maxlength="250"
                rows="3"
                required
            ></textarea>

        </div>

    </div>

    <!-- ACTIVIDADES -->

    <div class="mb-6">

        <h3 class="font-bold text-slate-700 mb-4">
            02. Actividades y estimaciones
        </h3>

        <div class="bg-slate-50 border border-slate-200 rounded-xl p-4">

            <div class="grid grid-cols-1 md:grid-cols-3 gap-3 items-end">

                <div class="md:col-span-2">

                    <label class="etiqueta">
                        Actividad
                    </label>

                    <select id="selectActividad" class="campo">

                        <option value="">
                            Seleccionar actividad...
                        </option>

                        <?php foreach ($actividades as $a): ?>

                            <option value="<?= (int)$a['cod_item'] ?>">
                                <?= limpiar($a['item_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div>

                    <label class="etiqueta">
                        Estimación (horas)
                    </label>

                    <input
                        type="number"
                        id="inputEstimacion"
                        class="campo"
                        min="0"
                        step="0.01"
                        placeholder="0.00"
                    >

                </div>

            </div>

            <div class="mt-3">

                <label class="etiqueta">
                    Observaciones
                </label>

                <textarea
                    id="inputObservaciones"
                    class="campo"
                    maxlength="500"
                    rows="2"
                    placeholder="Observaciones de esta actividad (opcional)"
                ></textarea>

            </div>

            <button
                type="button"
                onclick="agregarActividad()"
                class="btn-azul mt-4 w-full sm:w-auto"
            >
                + Agregar actividad
            </button>

        </div>

        <div class="overflow-x-auto mt-4 border border-slate-200 rounded-lg">

            <table class="w-full">

                <thead>

                    <tr>
                        <th>Actividad</th>
                        <th>Estimación</th>
                        <th>Observaciones</th>
                        <th>Acción</th>
                    </tr>

                </thead>

                <tbody id="tablaActividades">

                    <tr>
                        <td colspan="4" class="text-center py-6 text-slate-400">
                            Todavía no has agregado actividades.
                        </td>
                    </tr>

                </tbody>

            </table>

        </div>

        <div class="flex justify-end mt-4">

            <div class="bg-blue-50 rounded-lg p-4 min-w-48">

                <p class="text-xs text-blue-600">
                    Total estimado
                </p>

                <p
                    class="text-2xl font-bold text-blue-700"
                    id="totalEstimado"
                >
                    0.00 h
                </p>

            </div>

        </div>

    </div>

    <div class="flex flex-col-reverse sm:flex-row justify-end gap-3 border-t pt-5">

        <button
            type="button"
            onclick="cerrarModal()"
            class="btn-secundario"
        >
            Cancelar
        </button>

        <button
            type="submit"
            class="btn-azul"
        >
            Guardar paquete
        </button>

    </div>

</form>

</dialog>

<!-- ================================================== -->
<!-- MODAL DETALLE -->
<!-- ================================================== -->

<dialog id="modalDetalle">

<div class="p-6 sm:p-8">

    <div class="flex justify-between items-center mb-7">

        <div>

            <h2 class="text-xl font-bold">
                Detalle del paquete
            </h2>

            <p class="text-sm text-slate-500 mt-1">
                Información general y actividades registradas.
            </p>

        </div>

        <button
            type="button"
            onclick="document.getElementById('modalDetalle').close()"
            class="text-2xl text-slate-400"
        >
            &times;
        </button>

    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-5">

        <div class="bg-slate-50 rounded-lg p-4">
            <p class="text-xs text-slate-500">ID</p>
            <p class="font-semibold mt-1" id="detalleId">-</p>
        </div>

        <div class="bg-slate-50 rounded-lg p-4">
            <p class="text-xs text-slate-500">Periodo</p>
            <p class="font-semibold mt-1" id="detallePeriodo">-</p>
        </div>

        <div class="bg-slate-50 rounded-lg p-4 sm:col-span-2">
            <p class="text-xs text-slate-500">Requerimiento</p>
            <p class="font-semibold mt-1 whitespace-pre-wrap" id="detalleRequerimiento">-</p>
        </div>

        <div class="bg-slate-50 rounded-lg p-4">
            <p class="text-xs text-slate-500">Consultor</p>
            <p class="font-semibold mt-1" id="detalleConsultor">-</p>
        </div>

        <div class="bg-blue-50 rounded-lg p-4">
            <p class="text-xs text-blue-600">Total estimado</p>
            <p class="text-xl font-bold text-blue-700 mt-1" id="detalleTotal">0.00 h</p>
        </div>

    </div>

    <h3 class="font-bold text-slate-700 mb-3">
        Actividades
    </h3>

    <div class="overflow-x-auto border border-slate-200 rounded-lg mb-6">

        <table class="w-full">

            <thead>
                <tr>
                    <th>Actividad</th>
                    <th>Estimación</th>
                    <th>Observaciones</th>
                </tr>
            </thead>

            <tbody id="detalleTabla"></tbody>

        </table>

    </div>

    <div class="flex flex-col-reverse sm:flex-row justify-end gap-3 border-t pt-5">

        <button
            type="button"
            onclick="document.getElementById('modalDetalle').close()"
            class="btn-secundario"
        >
            Cerrar
        </button>

        <button
            type="button"
            onclick="descargarPDF()"
            class="btn-azul"
        >
            Descargar PDF
        </button>

    </div>

</div>

</dialog>

<!-- ================================================== -->
<!-- MODAL ELIMINAR -->
<!-- ================================================== -->

<dialog id="modalEliminar">

<form method="POST" class="p-6">

    <input type="hidden" name="accion" value="eliminar">

    <input type="hidden" name="Id_Paquete" id="eliminarId">

    <input type="hidden" name="buscar" value="<?= limpiar($busqueda) ?>">

    <h2 class="text-lg font-bold mb-2">
        Eliminar paquete
    </h2>

    <p class="text-sm text-slate-600 mb-6">
        ¿Estás seguro de que deseas eliminar el paquete
        <strong id="eliminarTexto"></strong>?
        También se eliminarán sus actividades.
    </p>

    <div class="flex justify-end gap-3">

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
<!-- JAVASCRIPT -->
<!-- ================================================== -->

<script>

const paquetes = <?= $datosJS ?: '{}' ?>;
const catalogo = <?= $catalogoJS ?: '[]' ?>;

let actividadesAgregadas = [];

const nombresMeses = [
    '',
    'Enero',
    'Febrero',
    'Marzo',
    'Abril',
    'Mayo',
    'Junio',
    'Julio',
    'Agosto',
    'Septiembre',
    'Octubre',
    'Noviembre',
    'Diciembre'
];

// ESCAPAR HTML

function escaparHTML(valor) {

    return String(valor ?? '').replace(/[&<>"']/g, c => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[c]));

}

// ======================================================
// ABRIR Y CERRAR MODAL
// ======================================================

function abrirNuevo() {

    document.getElementById('formPaquete').reset();

    document.getElementById('accionFormulario').value = 'registrar';

    document.getElementById('tituloModal').textContent = 'Nuevo paquete PROCOMER';

    document.getElementById('campoId').readOnly = false;

    document.getElementById('campoAnio').value = new Date().getFullYear();

    actividadesAgregadas = [];

    renderActividades();

    document.getElementById('modalPaquete').showModal();
}

function cerrarModal() {

    document.getElementById('modalPaquete').close();

}

// ======================================================
// AGREGAR ACTIVIDAD
// ======================================================

function agregarActividad() {

    const select = document.getElementById('selectActividad');

    const id = Number(select.value);

    const estimacion = document.getElementById('inputEstimacion').value;

    const observaciones = document.getElementById('inputObservaciones').value.trim();

    if (!id) {
        alert('Selecciona una actividad.');
        return;
    }

    if (
        estimacion === '' ||
        !Number.isFinite(Number(estimacion)) ||
        Number(estimacion) < 0
    ) {
        alert('Ingresa una estimación válida mayor o igual a cero.');
        return;
    }

    if (actividadesAgregadas.some(a => a.id === id)) {
        alert('Esa actividad ya fue agregada.');
        return;
    }

    const item = catalogo.find(a => Number(a.cod_item) === id);

    if (!item) {
        alert('No se encontró la actividad seleccionada.');
        return;
    }

    actividadesAgregadas.push({
        id: id,
        nombre: item.item_name,
        estimacion: Number(estimacion),
        observaciones: observaciones
    });

    select.value = '';

    document.getElementById('inputEstimacion').value = '';

    document.getElementById('inputObservaciones').value = '';

    renderActividades();

}

// ======================================================
// QUITAR ACTIVIDAD
// ======================================================

function quitarActividad(id) {

    actividadesAgregadas = actividadesAgregadas.filter(
        a => a.id !== Number(id)
    );

    renderActividades();

}

// ======================================================
// ACTUALIZAR HORAS DE ACTIVIDADES
// ======================================================

function actualizarEstimacion(index, valor) {

    actividadesAgregadas[index].estimacion =
        valor === '' ? 0 : Number(valor);

    actualizarTotal();

}

// ======================================================
// ACTUALIZAR TOTAL
// ======================================================

function actualizarTotal() {

    const total = actividadesAgregadas.reduce(
        (suma, actividad) => {
            return suma + (Number(actividad.estimacion) || 0);
        },
        0
    );

    document.getElementById('totalEstimado').textContent =
        total.toFixed(2) + ' h';

}

// ======================================================
// MOSTRAR ACTIVIDADES
// ======================================================

function renderActividades() {

    const tbody = document.getElementById('tablaActividades');

    if (!actividadesAgregadas.length) {

        tbody.innerHTML = `
            <tr>
                <td colspan="4" class="text-center py-6 text-slate-400">
                    Todavía no has agregado actividades.
                </td>
            </tr>
        `;

    } else {

        tbody.innerHTML = actividadesAgregadas.map((a, i) => `

            <tr class="border-t border-slate-100">

                <td class="font-medium">

                    ${escaparHTML(a.nombre)}

                    <input
                        type="hidden"
                        name="actividad_id[]"
                        value="${a.id}"
                    >

                </td>

                <td class="min-w-32">

                    <input
                        type="number"
                        name="actividad_estimacion[]"
                        class="campo"
                        min="0"
                        step="0.01"
                        value="${Number(a.estimacion).toFixed(2)}"
                        oninput="actualizarEstimacion(${i}, this.value)"
                        required
                    >

                </td>

                <td class="whitespace-normal min-w-48">

                    ${escaparHTML(a.observaciones || '—')}

                    <input
                        type="hidden"
                        name="actividad_observaciones[]"
                        value="${escaparHTML(a.observaciones)}"
                    >

                </td>

                <td>

                    <button
                        type="button"
                        onclick="quitarActividad(${a.id})"
                        class="text-red-600 font-semibold"
                    >
                        Quitar
                    </button>

                </td>

            </tr>

        `).join('');

    }

    actualizarTotal();

}

// ======================================================
// VER DETALLE
// ======================================================

function verDetalle(id) {

    const p = paquetes[String(id)];

    if (!p) {
        alert('No se encontró la información del paquete.');
        return;
    }

    document.getElementById('modalDetalle').dataset.idPaquete = p.Id;

    document.getElementById('detalleId').textContent = p.Id;

    document.getElementById('detallePeriodo').textContent =
        nombresMeses[p.Mes] + ' ' + p.Año;

    document.getElementById('detalleRequerimiento').textContent =
        p.Requerimiento;

    document.getElementById('detalleConsultor').textContent =
        p.Consultor;

    document.getElementById('detalleTotal').textContent =
        Number(p.Total).toFixed(2) + ' h';

    const tbody = document.getElementById('detalleTabla');

    if (!p.Actividades.length) {

        tbody.innerHTML = `
            <tr>
                <td colspan="3" class="text-center py-5 text-slate-400">
                    No hay actividades registradas.
                </td>
            </tr>
        `;

    } else {

        tbody.innerHTML = p.Actividades.map(a => `

            <tr class="border-t border-slate-100">

                <td>
                    ${escaparHTML(a.nombre)}
                </td>

                <td>
                    ${Number(a.estimacion).toFixed(2)} h
                </td>

                <td class="whitespace-normal min-w-48">
                    ${escaparHTML(a.observaciones || '—')}
                </td>

            </tr>

        `).join('');

    }

    document.getElementById('modalDetalle').showModal();

}

// ======================================================
// EDITAR PAQUETE
// ======================================================

function editarPaquete(id) {

    const p = paquetes[String(id)];

    if (!p) {
        alert('No se encontró la información del paquete.');
        return;
    }

    document.getElementById('formPaquete').reset();

    document.getElementById('accionFormulario').value = 'editar';

    document.getElementById('tituloModal').textContent =
        'Editar paquete PROCOMER';

    document.getElementById('campoId').value = p.Id;

    document.getElementById('campoId').readOnly = true;

    document.getElementById('campoMes').value = p.Mes;

    document.getElementById('campoAnio').value = p.Año;

    document.getElementById('campoRequerimiento').value =
        p.Requerimiento;

    document.getElementById('campoConsultor').value =
        p.Consultor;

    // Cargar actividades existentes.
    // Sus horas ahora serán editables.

    actividadesAgregadas = p.Actividades.map(a => ({
        id: Number(a.id),
        nombre: a.nombre,
        estimacion: Number(a.estimacion),
        observaciones: a.observaciones || ''
    }));

    renderActividades();

    document.getElementById('modalPaquete').showModal();

}

// ======================================================
// CONFIRMAR ELIMINACIÓN
// ======================================================

function confirmarEliminar(id) {

    document.getElementById('eliminarId').value = id;

    document.getElementById('eliminarTexto').textContent = id;

    document.getElementById('modalEliminar').showModal();

}

// ======================================================
// DESCARGAR PDF
// ======================================================

function descargarPDF() {

    const id = document.getElementById('modalDetalle').dataset.idPaquete;

    if (!id) {
        alert('No se pudo identificar el paquete.');
        return;
    }

    window.open(
        'pdf_paquete_procomer.php?id=' + encodeURIComponent(id),
        '_blank'
    );

}

// ======================================================
// EVENTOS DE BOTONES
// ======================================================

document.querySelectorAll('[data-accion-paquete]').forEach(boton => {

    boton.addEventListener('click', () => {

        const id = boton.dataset.idPaquete;

        const accion = boton.dataset.accionPaquete;

        if (accion === 'ver') {
            verDetalle(id);
        }

        if (accion === 'editar') {
            editarPaquete(id);
        }

        if (accion === 'eliminar') {
            confirmarEliminar(id);
        }

    });

});

// ======================================================
// VALIDAR FORMULARIO ANTES DE GUARDAR
// ======================================================

document.getElementById('formPaquete').addEventListener('submit', function(e) {

    if (!actividadesAgregadas.length) {

        e.preventDefault();

        alert('Debes agregar al menos una actividad.');

        return;
    }

    // Los campos de estimación visibles se envían
    // directamente mediante actividad_estimacion[].

});

</script>

</body>
</html>
