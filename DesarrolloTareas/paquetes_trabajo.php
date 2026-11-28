<?php

session_start();

require_once 'conexion.php';

$service = 14;
$category = 1;

$mensaje = $_SESSION['mensaje_paquete'] ?? null;
unset($_SESSION['mensaje_paquete']);

$error = null;

function limpiar($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

// Conserva la búsqueda después de cualquier operación.
function redireccionar() {
    $buscar = $_POST['buscar'] ?? $_GET['buscar'] ?? '';

    $url = 'paquetes_trabajo.php';

    if ($buscar !== '') {
        $url .= '?buscar=' . urlencode($buscar);
    }

    header('Location: ' . $url);
    exit;
}

/*
 * Procesamiento de formularios.
 */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $accion = $_POST['accion'] ?? '';

    // ELIMINAR PAQUETE
    if ($accion === 'eliminar') {

        try {

            $idPaquete = filter_var(
                $_POST['Id_Paquete'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$idPaquete || $idPaquete <= 0) {
                throw new Exception('El paquete seleccionado no es válido.');
            }

            $conexion->beginTransaction();

            // Verificar que el paquete exista.
            $verificar = $conexion->prepare("
                SELECT COUNT(*)
                FROM dbo.PaquetesTrabajo
                WHERE Id_Paquete = ?
            ");

            $verificar->execute([$idPaquete]);

            if (!$verificar->fetchColumn()) {
                throw new Exception('El paquete que intentas eliminar ya no existe.');
            }

            // Primero eliminar las actividades relacionadas.
            $eliminarActividades = $conexion->prepare("
                DELETE FROM dbo.Actividad_Paquetes
                WHERE Id_Paquete = ?
            ");

            $eliminarActividades->execute([$idPaquete]);

            // Después eliminar el paquete.
            $eliminarPaquete = $conexion->prepare("
                DELETE FROM dbo.PaquetesTrabajo
                WHERE Id_Paquete = ?
            ");

            $eliminarPaquete->execute([$idPaquete]);

            $conexion->commit();

            $_SESSION['mensaje_paquete'] = [
                'tipo' => 'success',
                'texto' => 'El paquete y sus actividades fueron eliminados correctamente.'
            ];

            redireccionar();

        } catch (Throwable $e) {

            if ($conexion->inTransaction()) {
                $conexion->rollBack();
            }

            $_SESSION['mensaje_paquete'] = [
                'tipo' => 'error',
                'texto' => 'No se pudo eliminar el paquete: ' . $e->getMessage()
            ];

            redireccionar();
        }
    }

    // REGISTRAR Y EDITAR
    if (in_array($accion, ['registrar', 'editar'], true)) {

        try {

            $idPaquete = null;

            if ($accion === 'editar') {

                $idPaquete = filter_var(
                    $_POST['Id_Paquete'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (!$idPaquete || $idPaquete <= 0) {
                    throw new Exception('El paquete seleccionado no es válido.');
                }
            }

            $codigo = trim($_POST['Codigo_Paquete'] ?? '');
            $fecha = $_POST['Fecha_Solicitud'] ?? '';
            $plazo = $_POST['Plazo_Paquete'] ?? '';
            $esfuerzo = $_POST['Esfuerzo_Paquete'] ?? '';
            $revision = $_POST['Plazo_Revision'] ?? '';
            $tasa = $_POST['Tasa'] ?? '';
            $linea = $_POST['No_Linea'] ?? '';
            $contrato = trim($_POST['Contrato'] ?? '');
            $descripcion = trim($_POST['Descripcion'] ?? '');
            $solicitado = trim($_POST['Solicitado_Por'] ?? '');
            $recibido = trim($_POST['Recibido_Por'] ?? '');

            $items = $_POST['actividad_id'] ?? [];
            $horas = $_POST['actividad_horas'] ?? [];

            if (
                $codigo === '' ||
                $fecha === '' ||
                $plazo === '' ||
                $esfuerzo === '' ||
                $revision === '' ||
                $contrato === ''
            ) {
                throw new Exception('Completa todos los campos obligatorios.');
            }

            foreach ([
                'Plazo del paquete' => $plazo,
                'Esfuerzo del paquete' => $esfuerzo,
                'Plazo de revisión' => $revision
            ] as $campo => $valor) {

                if (!is_numeric($valor) || (float)$valor < 0) {
                    throw new Exception(
                        "$campo debe ser un número válido mayor o igual a cero."
                    );
                }
            }

            if ($tasa !== '' && !is_numeric($tasa)) {
                throw new Exception('La tasa debe ser numérica.');
            }

            if (
                $linea !== '' &&
                (!ctype_digit((string)$linea) || (int)$linea < 0)
            ) {
                throw new Exception(
                    'El número de línea debe ser un entero mayor o igual a cero.'
                );
            }

            if (
                mb_strlen($codigo, 'UTF-8') > 150 ||
                mb_strlen($contrato, 'UTF-8') > 50 ||
                mb_strlen($descripcion, 'UTF-8') > 250 ||
                mb_strlen($solicitado, 'UTF-8') > 150 ||
                mb_strlen($recibido, 'UTF-8') > 150
            ) {
                throw new Exception(
                    'Uno de los campos supera la longitud permitida.'
                );
            }

            if (
                !is_array($items) ||
                !is_array($horas) ||
                count($items) !== count($horas)
            ) {
                throw new Exception(
                    'Los datos de las actividades no son válidos.'
                );
            }

            $actividadesValidas = [];

            foreach ($items as $i => $item) {

                $idItem = filter_var($item, FILTER_VALIDATE_INT);
                $cantidad = $horas[$i] ?? '';

                if (
                    $idItem === false ||
                    $idItem <= 0 ||
                    $cantidad === '' ||
                    !is_numeric($cantidad) ||
                    (float)$cantidad < 0
                ) {
                    throw new Exception(
                        'Verifica las actividades y sus horas.'
                    );
                }

                if (isset($actividadesValidas[$idItem])) {
                    throw new Exception(
                        'No puedes agregar una misma actividad dos veces.'
                    );
                }

                $actividadesValidas[$idItem] = (float)$cantidad;
            }

            if (!$actividadesValidas) {
                throw new Exception(
                    'Debes agregar al menos una actividad.'
                );
            }

            // Validar que las actividades sigan activas.
            $validarItem = $conexion->prepare("
                SELECT COUNT(*)
                FROM dbo.Item
                WHERE cod_service = ?
                  AND cod_category = ?
                  AND cod_item = ?
                  AND item_is_active = 1
            ");

            foreach ($actividadesValidas as $idItem => $cantidad) {

                $validarItem->execute([
                    $service,
                    $category,
                    $idItem
                ]);

                if (!$validarItem->fetchColumn()) {
                    throw new Exception(
                        'Una de las actividades seleccionadas ya no está disponible.'
                    );
                }
            }

            $conexion->beginTransaction();

            if ($accion === 'registrar') {

                $sqlPaquete = "
                    INSERT INTO dbo.PaquetesTrabajo (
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
                    )
                    OUTPUT INSERTED.Id_Paquete
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ";

                $stmtPaquete = $conexion->prepare($sqlPaquete);

                $stmtPaquete->execute([
                    $codigo,
                    $fecha,
                    $plazo,
                    $esfuerzo,
                    $revision,
                    $tasa !== '' ? $tasa : null,
                    $linea !== '' ? $linea : null,
                    $contrato,
                    $descripcion !== '' ? $descripcion : null,
                    $solicitado !== '' ? $solicitado : null,
                    $recibido !== '' ? $recibido : null
                ]);

                $idPaquete = $stmtPaquete->fetchColumn();

            } else {

                $existe = $conexion->prepare("
                    SELECT COUNT(*)
                    FROM dbo.PaquetesTrabajo
                    WHERE Id_Paquete = ?
                ");

                $existe->execute([$idPaquete]);

                if (!$existe->fetchColumn()) {
                    throw new Exception(
                        'El paquete que intentas editar ya no existe.'
                    );
                }

                $sqlActualizar = "
                    UPDATE dbo.PaquetesTrabajo
                    SET Codigo_Paquete = ?,
                        Fecha_Solicitud = ?,
                        Plazo_Paquete = ?,
                        Esfuerzo_Paquete = ?,
                        Plazo_Revision = ?,
                        Tasa = ?,
                        No_Linea = ?,
                        Contrato = ?,
                        Descripcion = ?,
                        Solicitado_Por = ?,
                        Recibido_Por = ?
                    WHERE Id_Paquete = ?
                ";

                $stmtActualizar = $conexion->prepare($sqlActualizar);

                $stmtActualizar->execute([
                    $codigo,
                    $fecha,
                    $plazo,
                    $esfuerzo,
                    $revision,
                    $tasa !== '' ? $tasa : null,
                    $linea !== '' ? $linea : null,
                    $contrato,
                    $descripcion !== '' ? $descripcion : null,
                    $solicitado !== '' ? $solicitado : null,
                    $recibido !== '' ? $recibido : null,
                    $idPaquete
                ]);

                // Reemplazar la distribución anterior.
                $eliminarActividades = $conexion->prepare("
                    DELETE FROM dbo.Actividad_Paquetes
                    WHERE Id_Paquete = ?
                ");

                $eliminarActividades->execute([$idPaquete]);
            }

            // Insertar las actividades.
            $insertarActividad = $conexion->prepare("
                INSERT INTO dbo.Actividad_Paquetes (
                    Id_Paquete,
                    cod_service,
                    cod_category,
                    cod_item,
                    Horas
                )
                VALUES (?, ?, ?, ?, ?)
            ");

            foreach ($actividadesValidas as $idItem => $cantidad) {

                $insertarActividad->execute([
                    $idPaquete,
                    $service,
                    $category,
                    $idItem,
                    $cantidad
                ]);
            }

            $conexion->commit();

            $_SESSION['mensaje_paquete'] = [
                'tipo' => 'success',
                'texto' => $accion === 'registrar'
                    ? 'Paquete registrado correctamente.'
                    : 'Paquete actualizado correctamente.'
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
                $error = 'El código del paquete ya existe.';
            }
        }
    }
}

// Catálogo de actividades activas.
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

// Listado de paquetes.
$busqueda = trim($_GET['buscar'] ?? '');
$termino = "%$busqueda%";

$sql = "
    SELECT
        P.Id_Paquete,
        P.Codigo_Paquete,
        P.Fecha_Solicitud,
        P.Contrato,
        P.Descripcion,
        P.Esfuerzo_Paquete,
        ISNULL((
            SELECT SUM(D.Horas)
            FROM dbo.Actividad_Paquetes D
            WHERE D.Id_Paquete = P.Id_Paquete
        ), 0) AS Horas_Distribuidas,
        (
            SELECT COUNT(*)
            FROM dbo.Actividad_Paquetes D
            WHERE D.Id_Paquete = P.Id_Paquete
        ) AS Cantidad_Actividades
    FROM dbo.PaquetesTrabajo P
    WHERE P.Codigo_Paquete LIKE ?
       OR P.Contrato LIKE ?
       OR P.Descripcion LIKE ?
    ORDER BY P.Id_Paquete ASC
";

$stmt = $conexion->prepare($sql);
$stmt->execute([$termino, $termino, $termino]);

$paquetes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Datos completos para los modales.
$detallesPaquetes = [];

if ($paquetes) {

    $ids = array_column($paquetes, 'Id_Paquete');
    $marcadores = implode(',', array_fill(0, count($ids), '?'));

    $sqlDetalles = "
        SELECT
            P.Id_Paquete,
            P.Codigo_Paquete,
            P.Fecha_Solicitud,
            P.Plazo_Paquete,
            P.Esfuerzo_Paquete,
            P.Plazo_Revision,
            P.Tasa,
            P.No_Linea,
            P.Contrato,
            P.Descripcion,
            P.Solicitado_Por,
            P.Recibido_Por,
            D.cod_item,
            I.item_name,
            D.Horas
        FROM dbo.PaquetesTrabajo P
        LEFT JOIN dbo.Actividad_Paquetes D
            ON D.Id_Paquete = P.Id_Paquete
        LEFT JOIN dbo.Item I
            ON I.cod_service = D.cod_service
           AND I.cod_category = D.cod_category
           AND I.cod_item = D.cod_item
        WHERE P.Id_Paquete IN ($marcadores)
        ORDER BY P.Id_Paquete ASC, D.Id_Actividad ASC
    ";

    $stmtDetalles = $conexion->prepare($sqlDetalles);
    $stmtDetalles->execute($ids);

    while ($fila = $stmtDetalles->fetch(PDO::FETCH_ASSOC)) {

        $id = $fila['Id_Paquete'];

        if (!isset($detallesPaquetes[$id])) {

            $detallesPaquetes[$id] = [
                'Id_Paquete' => (int)$id,
                'Codigo_Paquete' => $fila['Codigo_Paquete'],
                'Fecha_Solicitud' => $fila['Fecha_Solicitud'],
                'Plazo_Paquete' => $fila['Plazo_Paquete'],
                'Esfuerzo_Paquete' => $fila['Esfuerzo_Paquete'],
                'Plazo_Revision' => $fila['Plazo_Revision'],
                'Tasa' => $fila['Tasa'],
                'No_Linea' => $fila['No_Linea'],
                'Contrato' => $fila['Contrato'],
                'Descripcion' => $fila['Descripcion'],
                'Solicitado_Por' => $fila['Solicitado_Por'],
                'Recibido_Por' => $fila['Recibido_Por'],
                'Actividades' => []
            ];
        }

        if ($fila['cod_item'] !== null) {

            $detallesPaquetes[$id]['Actividades'][] = [
                'id' => (int)$fila['cod_item'],
                'nombre' => $fila['item_name'] ?? 'Actividad no disponible',
                'horas' => (float)$fila['Horas']
            ];
        }
    }
}

?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Paquetes de Trabajo</title>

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
                Paquetes de Trabajo
            </h1>

            <p class="text-sm text-slate-500 mt-1">
                Administración y distribución de actividades
            </p>

        </div>

        <button
            onclick="document.getElementById('modalPaquete').showModal()"
            class="btn-azul">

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

        <div class="p-5 border-b border-slate-200 flex flex-col sm:flex-row gap-3 justify-between">

            <div>

                <h2 class="font-bold text-lg">
                    Paquetes registrados
                </h2>

                <p class="text-xs text-slate-500 mt-1">
                    <?= count($paquetes) ?> registros encontrados
                </p>

            </div>

            <form method="GET" class="flex gap-2">

                <input
                    type="text"
                    name="buscar"
                    value="<?= limpiar($busqueda) ?>"
                    placeholder="Buscar paquete..."
                    class="campo sm:w-72">

                <button class="btn-azul">
                    Buscar
                </button>

            </form>

        </div>

        <div class="overflow-x-auto">

            <table class="w-full">

                <thead>

                    <tr>

                        <th>Código</th>
                        <th>Contrato</th>
                        <th>Descripción</th>
                        <th>Fecha</th>
                        <th>Esfuerzo</th>
                        <th>Distribuido</th>
                        <th>Actividades</th>
                        <th>Estado horas</th>
                        <th>Acciones</th>

                    </tr>

                </thead>

                <tbody>

                <?php if ($paquetes): ?>

                    <?php foreach ($paquetes as $p): ?>

                        <?php

                        $diferencia =
                            (float)$p['Esfuerzo_Paquete'] -
                            (float)$p['Horas_Distribuidas'];

                        $estado = abs($diferencia) < 0.01
                            ? 'Completo'
                            : ($diferencia > 0 ? 'Pendiente' : 'Excedido');

                        ?>

                        <tr class="border-t border-slate-100 hover:bg-slate-50">

                            <td class="font-semibold">
                                <?= limpiar($p['Codigo_Paquete']) ?>
                            </td>

                            <td>
                                <?= limpiar($p['Contrato']) ?>
                            </td>

                            <td class="max-w-xs truncate">
                                <?= limpiar($p['Descripcion']) ?>
                            </td>

                            <td>
                                <?= date('d/m/Y', strtotime($p['Fecha_Solicitud'])) ?>
                            </td>

                            <td>
                                <?= number_format((float)$p['Esfuerzo_Paquete'], 2) ?> h
                            </td>

                            <td>
                                <?= number_format((float)$p['Horas_Distribuidas'], 2) ?> h
                            </td>

                            <td>
                                <?= (int)$p['Cantidad_Actividades'] ?>
                            </td>

                            <td>

                                <?php if ($estado === 'Completo'): ?>

                                    <span class="text-green-700 bg-green-100 px-2 py-1 rounded-full text-xs">
                                        Completo
                                    </span>

                                <?php elseif ($estado === 'Pendiente'): ?>

                                    <span class="text-amber-700 bg-amber-100 px-2 py-1 rounded-full text-xs">
                                        Pendiente
                                    </span>

                                <?php else: ?>

                                    <span class="text-red-700 bg-red-100 px-2 py-1 rounded-full text-xs">
                                        Excedido
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <div class="flex items-center gap-3">

                                    <button
                                        type="button"
                                        onclick="verDetalle(<?= (int)$p['Id_Paquete'] ?>)"
                                        class="text-blue-600 hover:text-blue-800 font-semibold">

                                        Ver detalle

                                    </button>

                                    <button
                                        type="button"
                                        onclick="editarPaquete(<?= (int)$p['Id_Paquete'] ?>)"
                                        class="text-amber-600 hover:text-amber-800 font-semibold">

                                        Editar

                                    </button>

                                    <button
                                        type="button"
                                        onclick="confirmarEliminar(
                                            <?= (int)$p['Id_Paquete'] ?>,
                                            <?= htmlspecialchars(json_encode($p['Codigo_Paquete']), ENT_QUOTES, 'UTF-8') ?>
                                        )"
                                        class="text-red-600 hover:text-red-800 font-semibold">

                                        Eliminar

                                    </button>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td colspan="9" class="text-center py-12 text-slate-400">
                            No hay paquetes registrados.
                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

<!-- MODAL REGISTRAR -->

<dialog id="modalPaquete">

<form method="POST" id="formPaquete" class="p-6 sm:p-8">

<input type="hidden" name="accion" value="registrar">

<input type="hidden" name="buscar" value="<?= limpiar($busqueda) ?>">

<div class="flex justify-between items-center mb-7">

    <div>

        <h2 class="text-xl font-bold text-slate-900">
            Registrar paquete
        </h2>

        <p class="text-sm text-slate-500 mt-1">
            Completa la información del paquete de trabajo.
        </p>

    </div>

    <button
        type="button"
        onclick="cerrarModal()"
        class="text-2xl text-slate-400 hover:text-slate-800">

        ×

    </button>

</div>

<div class="mb-7">

<h3 class="font-bold text-slate-700 mb-4">
    01. Información general
</h3>

<div class="grid grid-cols-1 md:grid-cols-2 gap-4 grid-form">

    <div>

        <label class="etiqueta">Código del paquete *</label>

        <input
            type="text"
            name="Codigo_Paquete"
            class="campo"
            maxlength="150"
            required>

    </div>

    <div>

        <label class="etiqueta">Fecha de solicitud *</label>

        <input
            type="date"
            name="Fecha_Solicitud"
            class="campo"
            required>

    </div>

    <div>

        <label class="etiqueta">Plazo del paquete (días) *</label>

        <input
            type="number"
            name="Plazo_Paquete"
            class="campo"
            min="0"
            step="0.01"
            required>

    </div>

    <div>

        <label class="etiqueta">Esfuerzo del paquete (horas) *</label>

        <input
            type="number"
            name="Esfuerzo_Paquete"
            id="esfuerzoPaquete"
            class="campo"
            min="0"
            step="0.01"
            required>

    </div>

    <div>

        <label class="etiqueta">Plazo de revisión (días) *</label>

        <input
            type="number"
            name="Plazo_Revision"
            class="campo"
            min="0"
            step="0.01"
            required>

    </div>

    <div>

        <label class="etiqueta">Tasa</label>

        <input
            type="number"
            name="Tasa"
            class="campo"
            step="0.01">

    </div>

    <div>

        <label class="etiqueta">Número de línea</label>

        <input
            type="number"
            name="No_Linea"
            class="campo"
            min="0"
            step="1">

    </div>

    <div>

        <label class="etiqueta">Contrato *</label>

        <input
            type="text"
            name="Contrato"
            class="campo"
            maxlength="50"
            required>

    </div>

</div>

<div class="mt-4">

    <label class="etiqueta">Descripción</label>

    <textarea
        name="Descripcion"
        class="campo"
        maxlength="250"
        rows="3"></textarea>

</div>

</div>

<div class="mb-7">

<h3 class="font-bold text-slate-700 mb-4">
    02. Responsables
</h3>

<div class="grid grid-cols-1 md:grid-cols-2 gap-4 grid-form">

    <div>

        <label class="etiqueta">Solicitado por</label>

        <input
            type="text"
            name="Solicitado_Por"
            class="campo"
            maxlength="150">

    </div>

    <div>

        <label class="etiqueta">Recibido por</label>

        <input
            type="text"
            name="Recibido_Por"
            class="campo"
            maxlength="150">

    </div>

</div>

</div>

<div class="mb-6">

<h3 class="font-bold text-slate-700 mb-4">
    03. Distribución de actividades
</h3>

<div class="bg-slate-50 border border-slate-200 rounded-xl p-4">

    <div class="grid grid-cols-1 md:grid-cols-3 gap-3 items-end">

        <div class="md:col-span-2">

            <label class="etiqueta">Actividad</label>

            <select id="selectActividad" class="campo">

                <option value="">Seleccionar actividad...</option>

                <?php foreach ($actividades as $a): ?>

                    <option value="<?= (int)$a['cod_item'] ?>">
                        <?= limpiar($a['item_name']) ?>
                    </option>

                <?php endforeach; ?>

            </select>

        </div>

        <div>

            <label class="etiqueta">Horas</label>

            <input
                type="number"
                id="horasActividad"
                class="campo"
                min="0"
                step="0.01"
                placeholder="0.00">

        </div>

    </div>

    <button
        type="button"
        onclick="agregarActividad()"
        class="btn-azul mt-4 w-full sm:w-auto">

        + Agregar actividad

    </button>

</div>

<div class="overflow-x-auto mt-4 border border-slate-200 rounded-lg">

<table class="w-full">

<thead>

<tr>
    <th>Actividad</th>
    <th>Horas</th>
    <th>Acción</th>
</tr>

</thead>

<tbody id="tablaActividades">

<tr>

    <td colspan="3" class="text-center py-6 text-slate-400">
        Todavía no has agregado actividades.
    </td>

</tr>

</tbody>

</table>

</div>

<div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-4">

    <div class="bg-slate-100 rounded-lg p-4">

        <p class="text-xs text-slate-500">Esfuerzo del paquete</p>

        <p class="text-xl font-bold" id="totalEsfuerzo">0.00 h</p>

    </div>

    <div class="bg-blue-50 rounded-lg p-4">

        <p class="text-xs text-blue-600">Horas distribuidas</p>

        <p class="text-xl font-bold text-blue-700" id="totalDistribuido">0.00 h</p>

    </div>

    <div class="bg-amber-50 rounded-lg p-4">

        <p class="text-xs text-amber-600">Diferencia</p>

        <p class="text-xl font-bold text-amber-700" id="diferenciaHoras">0.00 h</p>

    </div>

</div>

<p id="estadoHoras" class="text-sm mt-3 text-slate-500">
    Ingresa el esfuerzo del paquete para comparar las horas.
</p>

</div>

<div class="flex flex-col-reverse sm:flex-row justify-end gap-3 border-t pt-5">

    <button
        type="button"
        onclick="cerrarModal()"
        class="btn-secundario">

        Cancelar

    </button>

    <button type="submit" class="btn-azul">
        Guardar paquete
    </button>

</div>

</form>

</dialog>

<!-- MODAL DETALLE -->

<dialog id="modalDetalle">

<div class="p-6 sm:p-8">

<div class="flex justify-between items-center mb-7">

    <div>

        <h2 class="text-xl font-bold text-slate-900">
            Detalle del paquete
        </h2>

        <p class="text-sm text-slate-500 mt-1">
            Información general y distribución de actividades.
        </p>

    </div>

    <button
        type="button"
        onclick="cerrarDetalle()"
        class="text-2xl text-slate-400 hover:text-slate-800">

        ×

    </button>

</div>

<h3 class="font-bold text-slate-700 mb-4">
    01. Información general
</h3>

<div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Código del paquete</p>
        <p class="font-semibold mt-1" id="detalleCodigo">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Contrato</p>
        <p class="font-semibold mt-1" id="detalleContrato">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Fecha de solicitud</p>
        <p class="font-semibold mt-1" id="detalleFecha">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Plazo del paquete</p>
        <p class="font-semibold mt-1" id="detallePlazo">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Esfuerzo del paquete</p>
        <p class="font-semibold mt-1" id="detalleEsfuerzo">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Plazo de revisión</p>
        <p class="font-semibold mt-1" id="detalleRevision">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Tasa</p>
        <p class="font-semibold mt-1" id="detalleTasa">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Número de línea</p>
        <p class="font-semibold mt-1" id="detalleLinea">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Solicitado por</p>
        <p class="font-semibold mt-1" id="detalleSolicitado">-</p>
    </div>

    <div class="bg-slate-50 rounded-lg p-4">
        <p class="text-xs text-slate-500">Recibido por</p>
        <p class="font-semibold mt-1" id="detalleRecibido">-</p>
    </div>

</div>

<div class="bg-slate-50 rounded-lg p-4 mb-7">

    <p class="text-xs text-slate-500">Descripción</p>

    <p class="text-sm mt-1 whitespace-pre-wrap" id="detalleDescripcion">-</p>

</div>

<h3 class="font-bold text-slate-700 mb-4">
    02. Distribución de actividades
</h3>

<div class="overflow-x-auto border border-slate-200 rounded-lg mb-7">

<table class="w-full">

<thead>

<tr>
    <th>Actividad</th>
    <th>Horas asignadas</th>
</tr>

</thead>

<tbody id="detalleTablaActividades"></tbody>

</table>

</div>

<h3 class="font-bold text-slate-700 mb-4">
    03. Resumen de horas
</h3>

<div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-3">

    <div class="bg-slate-100 rounded-lg p-4">

        <p class="text-xs text-slate-500">Esfuerzo del paquete</p>

        <p class="text-xl font-bold" id="detalleTotalEsfuerzo">0.00 h</p>

    </div>

    <div class="bg-blue-50 rounded-lg p-4">

        <p class="text-xs text-blue-600">Horas distribuidas</p>

        <p class="text-xl font-bold text-blue-700" id="detalleTotalDistribuido">0.00 h</p>

    </div>

    <div class="bg-amber-50 rounded-lg p-4">

        <p class="text-xs text-amber-600">Diferencia</p>

        <p class="text-xl font-bold" id="detalleDiferencia">0.00 h</p>

    </div>

</div>

<p id="detalleEstadoHoras" class="text-sm mt-3 mb-6"></p>

<div class="flex flex-col-reverse sm:flex-row justify-between gap-3 border-t pt-5">

    <button
        type="button"
        onclick="descargarPDF()"
        class="bg-red-600 hover:bg-red-700 text-white px-5 py-2.5 rounded-lg font-semibold">

        Descargar PDF

    </button>

    <button
        type="button"
        onclick="cerrarDetalle()"
        class="btn-secundario">

        Cerrar

    </button>

</div>

</div>

</dialog>

<!-- MODAL EDITAR -->

<dialog id="modalEditar">

<form method="POST" id="formEditar" class="p-6 sm:p-8">

<input type="hidden" name="accion" value="editar">

<input type="hidden" name="Id_Paquete" id="editarIdPaquete">

<input type="hidden" name="buscar" value="<?= limpiar($busqueda) ?>">

<div class="flex justify-between items-center mb-7">

    <div>

        <h2 class="text-xl font-bold text-slate-900">
            Editar paquete
        </h2>

        <p class="text-sm text-slate-500 mt-1">
            Modifica la información y distribución de actividades.
        </p>

    </div>

    <button
        type="button"
        onclick="cerrarEditar()"
        class="text-2xl text-slate-400 hover:text-slate-800">

        ×

    </button>

</div>

<div class="mb-7">

<h3 class="font-bold text-slate-700 mb-4">
    01. Información general
</h3>

<div class="grid grid-cols-1 md:grid-cols-2 gap-4 grid-form">

    <div>

        <label class="etiqueta">Código del paquete *</label>

        <input
            type="text"
            name="Codigo_Paquete"
            id="editarCodigo"
            class="campo"
            maxlength="150"
            required>

    </div>

    <div>

        <label class="etiqueta">Fecha de solicitud *</label>

        <input
            type="date"
            name="Fecha_Solicitud"
            id="editarFecha"
            class="campo"
            required>

    </div>

    <div>

        <label class="etiqueta">Plazo del paquete (días) *</label>

        <input
            type="number"
            name="Plazo_Paquete"
            id="editarPlazo"
            class="campo"
            min="0"
            step="0.01"
            required>

    </div>

    <div>

        <label class="etiqueta">Esfuerzo del paquete (horas) *</label>

        <input
            type="number"
            name="Esfuerzo_Paquete"
            id="editarEsfuerzo"
            class="campo"
            min="0"
            step="0.01"
            required>

    </div>

    <div>

        <label class="etiqueta">Plazo de revisión (días) *</label>

        <input
            type="number"
            name="Plazo_Revision"
            id="editarRevision"
            class="campo"
            min="0"
            step="0.01"
            required>

    </div>

    <div>

        <label class="etiqueta">Tasa</label>

        <input
            type="number"
            name="Tasa"
            id="editarTasa"
            class="campo"
            step="0.01">

    </div>

    <div>

        <label class="etiqueta">Número de línea</label>

        <input
            type="number"
            name="No_Linea"
            id="editarLinea"
            class="campo"
            min="0"
            step="1">

    </div>

    <div>

        <label class="etiqueta">Contrato *</label>

        <input
            type="text"
            name="Contrato"
            id="editarContrato"
            class="campo"
            maxlength="50"
            required>

    </div>

</div>

<div class="mt-4">

    <label class="etiqueta">Descripción</label>

    <textarea
        name="Descripcion"
        id="editarDescripcion"
        class="campo"
        maxlength="250"
        rows="3"></textarea>

</div>

</div>

<div class="mb-7">

<h3 class="font-bold text-slate-700 mb-4">
    02. Responsables
</h3>

<div class="grid grid-cols-1 md:grid-cols-2 gap-4 grid-form">

    <div>

        <label class="etiqueta">Solicitado por</label>

        <input
            type="text"
            name="Solicitado_Por"
            id="editarSolicitado"
            class="campo"
            maxlength="150">

    </div>

    <div>

        <label class="etiqueta">Recibido por</label>

        <input
            type="text"
            name="Recibido_Por"
            id="editarRecibido"
            class="campo"
            maxlength="150">

    </div>

</div>

</div>

<div class="mb-6">

<h3 class="font-bold text-slate-700 mb-4">
    03. Distribución de actividades
</h3>

<div class="bg-slate-50 border border-slate-200 rounded-xl p-4">

    <div class="grid grid-cols-1 md:grid-cols-3 gap-3 items-end">

        <div class="md:col-span-2">

            <label class="etiqueta">Actividad</label>

            <select id="editarSelectActividad" class="campo">

                <option value="">Seleccionar actividad...</option>

                <?php foreach ($actividades as $a): ?>

                    <option value="<?= (int)$a['cod_item'] ?>">
                        <?= limpiar($a['item_name']) ?>
                    </option>

                <?php endforeach; ?>

            </select>

        </div>

        <div>

            <label class="etiqueta">Horas</label>

            <input
                type="number"
                id="editarHorasActividad"
                class="campo"
                min="0"
                step="0.01"
                placeholder="0.00">

        </div>

    </div>

    <button
        type="button"
        onclick="agregarActividadEdicion()"
        class="btn-azul mt-4 w-full sm:w-auto">

        + Agregar actividad

    </button>

</div>

<div class="overflow-x-auto mt-4 border border-slate-200 rounded-lg">

<table class="w-full">

<thead>

<tr>
    <th>Actividad</th>
    <th>Horas</th>
    <th>Acción</th>
</tr>

</thead>

<tbody id="editarTablaActividades"></tbody>

</table>

</div>

<div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-4">

    <div class="bg-slate-100 rounded-lg p-4">

        <p class="text-xs text-slate-500">Esfuerzo del paquete</p>

        <p class="text-xl font-bold" id="editarTotalEsfuerzo">0.00 h</p>

    </div>

    <div class="bg-blue-50 rounded-lg p-4">

        <p class="text-xs text-blue-600">Horas distribuidas</p>

        <p class="text-xl font-bold text-blue-700" id="editarTotalDistribuido">0.00 h</p>

    </div>

    <div class="bg-amber-50 rounded-lg p-4">

        <p class="text-xs text-amber-600">Diferencia</p>

        <p class="text-xl font-bold text-amber-700" id="editarDiferencia">0.00 h</p>

    </div>

</div>

<p id="editarEstadoHoras" class="text-sm mt-3 text-slate-500"></p>

</div>

<div class="flex flex-col-reverse sm:flex-row justify-end gap-3 border-t pt-5">

    <button
        type="button"
        onclick="cerrarEditar()"
        class="btn-secundario">

        Cancelar

    </button>

    <button type="submit" class="btn-azul">
        Guardar cambios
    </button>

</div>

</form>

</dialog>

<!-- MODAL CONFIRMAR ELIMINACIÓN -->

<dialog id="modalEliminar" style="width:min(450px,95%)">

<form method="POST" class="p-6">

    <input type="hidden" name="accion" value="eliminar">

    <input
        type="hidden"
        name="Id_Paquete"
        id="eliminarIdPaquete">

    <input
        type="hidden"
        name="buscar"
        value="<?= limpiar($busqueda) ?>">

    <div class="flex items-start gap-4 mb-5">

        <div class="bg-red-100 text-red-600 rounded-full p-3">

            <svg
                xmlns="http://www.w3.org/2000/svg"
                width="24"
                height="24"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round">

                <path d="M3 6h18"/>
                <path d="M8 6V4h8v2"/>
                <path d="m19 6-1 14H6L5 6"/>
                <path d="M10 11v6"/>
                <path d="M14 11v6"/>

            </svg>

        </div>

        <div>

            <h2 class="text-xl font-bold text-slate-900">
                Eliminar paquete
            </h2>

            <p class="text-sm text-slate-500 mt-2">

                ¿Estás seguro de que deseas eliminar el paquete

                <strong
                    id="eliminarCodigo"
                    class="text-slate-800"></strong>?

            </p>

        </div>

    </div>

    <div class="bg-red-50 border border-red-100 rounded-lg p-3 mb-6">

        <p class="text-sm text-red-700">

            Esta acción también eliminará todas las actividades
            relacionadas con este paquete. Esta operación no se puede deshacer.

        </p>

    </div>

    <div class="flex flex-col-reverse sm:flex-row justify-end gap-3">

        <button
            type="button"
            onclick="cerrarEliminar()"
            class="btn-secundario">

            Cancelar

        </button>

        <button
            type="submit"
            class="bg-red-600 hover:bg-red-700 text-white px-5 py-2.5 rounded-lg font-semibold">

            Sí, eliminar

        </button>

    </div>

</form>

</dialog>

<script>

// Datos de los paquetes.
const detallesPaquetes = <?= json_encode(
    $detallesPaquetes,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
) ?>;

const formatoNumero = valor => Number(valor || 0).toFixed(2);

const mostrarValor = valor =>
    valor === null || valor === undefined || valor === ''
        ? 'No especificado'
        : String(valor);

// ======================================================
// DETALLE DEL PAQUETE
// ======================================================

function verDetalle(id) {

    const paquete = detallesPaquetes[id];

    document.getElementById('modalDetalle').dataset.idPaquete = id;

    if (!paquete) {
        alert('No se encontraron los detalles de este paquete.');
        return;
    }

    document.getElementById('detalleCodigo').textContent =
        mostrarValor(paquete.Codigo_Paquete);

    document.getElementById('detalleContrato').textContent =
        mostrarValor(paquete.Contrato);

    const fecha = paquete.Fecha_Solicitud
        ? String(paquete.Fecha_Solicitud)
            .substring(0, 10)
            .split('-')
            .reverse()
            .join('/')
        : 'No especificado';

    document.getElementById('detalleFecha').textContent = fecha;

    document.getElementById('detallePlazo').textContent =
        formatoNumero(paquete.Plazo_Paquete) + ' días';

    document.getElementById('detalleEsfuerzo').textContent =
        formatoNumero(paquete.Esfuerzo_Paquete) + ' horas';

    document.getElementById('detalleRevision').textContent =
        formatoNumero(paquete.Plazo_Revision) + ' días';

    document.getElementById('detalleTasa').textContent =
        mostrarValor(paquete.Tasa);

    document.getElementById('detalleLinea').textContent =
        mostrarValor(paquete.No_Linea);

    document.getElementById('detalleSolicitado').textContent =
        mostrarValor(paquete.Solicitado_Por);

    document.getElementById('detalleRecibido').textContent =
        mostrarValor(paquete.Recibido_Por);

    document.getElementById('detalleDescripcion').textContent =
        mostrarValor(paquete.Descripcion);

    const tabla = document.getElementById('detalleTablaActividades');

    tabla.innerHTML = '';

    let total = 0;

    if (paquete.Actividades && paquete.Actividades.length) {

        paquete.Actividades.forEach(actividad => {

            const horas = Number(actividad.horas) || 0;

            total += horas;

            const fila = document.createElement('tr');

            fila.className = 'border-t border-slate-100';

            const nombre = document.createElement('td');

            nombre.textContent = actividad.nombre;

            const celdaHoras = document.createElement('td');

            celdaHoras.className = 'font-semibold';

            celdaHoras.textContent = formatoNumero(horas) + ' h';

            fila.append(nombre, celdaHoras);

            tabla.appendChild(fila);

        });

    } else {

        tabla.innerHTML = `
            <tr>
                <td colspan="2" class="text-center py-6 text-slate-400">
                    Este paquete no tiene actividades registradas.
                </td>
            </tr>
        `;

    }

    const esfuerzo = Number(paquete.Esfuerzo_Paquete) || 0;

    const diferencia = esfuerzo - total;

    document.getElementById('detalleTotalEsfuerzo').textContent =
        formatoNumero(esfuerzo) + ' h';

    document.getElementById('detalleTotalDistribuido').textContent =
        formatoNumero(total) + ' h';

    const diferenciaEl = document.getElementById('detalleDiferencia');

    diferenciaEl.textContent = formatoNumero(diferencia) + ' h';

    const estado = document.getElementById('detalleEstadoHoras');

    if (Math.abs(diferencia) < 0.01) {

        estado.textContent =
            'Las horas están distribuidas correctamente.';

        estado.className =
            'text-sm mt-3 text-green-600 font-semibold';

        diferenciaEl.className =
            'text-xl font-bold text-green-700';

    } else if (diferencia > 0) {

        estado.textContent =
            'Quedan ' + formatoNumero(diferencia) +
            ' horas pendientes de distribuir.';

        estado.className =
            'text-sm mt-3 text-amber-600';

        diferenciaEl.className =
            'text-xl font-bold text-amber-700';

    } else {

        estado.textContent =
            'Las horas distribuidas superan el esfuerzo por ' +
            formatoNumero(Math.abs(diferencia)) + ' horas.';

        estado.className =
            'text-sm mt-3 text-red-600 font-semibold';

        diferenciaEl.className =
            'text-xl font-bold text-red-700';

    }

    document.getElementById('modalDetalle').showModal();

}

function descargarPDF() {

    const id = document.getElementById('modalDetalle').dataset.idPaquete;

    if (!id) {
        alert('No se pudo identificar el paquete.');
        return;
    }

    window.open(
        'pdf_paquete.php?id=' + encodeURIComponent(id),
        '_blank'
    );

}

function cerrarDetalle() {
    document.getElementById('modalDetalle').close();
}

document.getElementById('modalDetalle').addEventListener('click', function(e) {

    if (e.target === this) {
        cerrarDetalle();
    }

});

// ======================================================
// REGISTRO DE PAQUETE
// ======================================================

let actividadesAgregadas = [];

const selectActividad = document.getElementById('selectActividad');

const horasActividad = document.getElementById('horasActividad');

const tablaActividades = document.getElementById('tablaActividades');

function agregarActividad() {

    const id = selectActividad.value;

    const nombre =
        selectActividad.options[selectActividad.selectedIndex]?.text;

    const horas = horasActividad.value;

    if (!id) {
        alert('Selecciona una actividad.');
        return;
    }

    if (
        horas === '' ||
        !Number.isFinite(Number(horas)) ||
        Number(horas) < 0
    ) {
        alert('Ingresa una cantidad de horas válida.');
        return;
    }

    if (actividadesAgregadas.some(a => a.id === id)) {
        alert('Esta actividad ya fue agregada.');
        return;
    }

    actividadesAgregadas.push({
        id,
        nombre,
        horas: Number(horas)
    });

    selectActividad.value = '';
    horasActividad.value = '';

    mostrarActividades();
    calcularHoras();

}

function mostrarActividades() {

    tablaActividades.innerHTML = '';

    if (!actividadesAgregadas.length) {

        tablaActividades.innerHTML = `
            <tr>
                <td colspan="3" class="text-center py-6 text-slate-400">
                    Todavía no has agregado actividades.
                </td>
            </tr>
        `;

        return;
    }

    actividadesAgregadas.forEach((actividad, index) => {

        const fila = document.createElement('tr');

        fila.className = 'border-t border-slate-100';

        const nombre = document.createElement('td');

        nombre.textContent = actividad.nombre;

        const celdaHoras = document.createElement('td');

        celdaHoras.textContent =
            formatoNumero(actividad.horas) + ' h';

        const celdaAccion = document.createElement('td');

        const boton = document.createElement('button');

        boton.type = 'button';

        boton.textContent = 'Eliminar';

        boton.className =
            'text-red-600 hover:text-red-800 font-semibold';

        boton.addEventListener('click', () => eliminarActividad(index));

        celdaAccion.appendChild(boton);

        fila.append(nombre, celdaHoras, celdaAccion);

        const inputId = document.createElement('input');

        inputId.type = 'hidden';
        inputId.name = 'actividad_id[]';
        inputId.value = actividad.id;

        const inputHoras = document.createElement('input');

        inputHoras.type = 'hidden';
        inputHoras.name = 'actividad_horas[]';
        inputHoras.value = actividad.horas;

        fila.append(inputId, inputHoras);

        tablaActividades.appendChild(fila);

    });

}

function eliminarActividad(index) {

    actividadesAgregadas.splice(index, 1);

    mostrarActividades();
    calcularHoras();

}

function calcularHoras() {

    const esfuerzo =
        Number(document.getElementById('esfuerzoPaquete').value) || 0;

    const distribuidas = actividadesAgregadas.reduce(
        (total, a) => total + a.horas,
        0
    );

    const diferencia = esfuerzo - distribuidas;

    document.getElementById('totalEsfuerzo').textContent =
        formatoNumero(esfuerzo) + ' h';

    document.getElementById('totalDistribuido').textContent =
        formatoNumero(distribuidas) + ' h';

    document.getElementById('diferenciaHoras').textContent =
        formatoNumero(diferencia) + ' h';

    const estado = document.getElementById('estadoHoras');

    if (Math.abs(diferencia) < 0.01) {

        estado.textContent =
            'Las horas están distribuidas correctamente.';

        estado.className =
            'text-sm mt-3 text-green-600 font-semibold';

    } else if (diferencia > 0) {

        estado.textContent =
            'Quedan ' + formatoNumero(diferencia) +
            ' horas pendientes de distribuir.';

        estado.className =
            'text-sm mt-3 text-amber-600';

    } else {

        estado.textContent =
            'Te excediste por ' +
            formatoNumero(Math.abs(diferencia)) + ' horas.';

        estado.className =
            'text-sm mt-3 text-red-600 font-semibold';

    }

}

document.getElementById('esfuerzoPaquete')
    .addEventListener('input', calcularHoras);

function cerrarModal() {
    document.getElementById('modalPaquete').close();
}

document.getElementById('modalPaquete').addEventListener('click', function(e) {

    if (e.target === this) {
        cerrarModal();
    }

});

document.getElementById('formPaquete').addEventListener('submit', function(e) {

    if (!actividadesAgregadas.length) {

        e.preventDefault();

        alert('Debes agregar al menos una actividad.');

        return;
    }

    const esfuerzo =
        Number(document.getElementById('esfuerzoPaquete').value);

    const distribuidas = actividadesAgregadas.reduce(
        (total, a) => total + a.horas,
        0
    );

    if (
        distribuidas > esfuerzo + 0.000001 &&
        !confirm(
            'Las horas distribuidas superan el esfuerzo del paquete. ¿Deseas continuar?'
        )
    ) {
        e.preventDefault();
    }

});

// ======================================================
// EDICIÓN DE PAQUETE
// ======================================================

let actividadesEdicion = [];

function editarPaquete(id) {

    const paquete = detallesPaquetes[id];

    if (!paquete) {
        alert('No se encontraron los datos del paquete.');
        return;
    }

    document.getElementById('editarIdPaquete').value =
        paquete.Id_Paquete || id;

    document.getElementById('editarCodigo').value =
        paquete.Codigo_Paquete ?? '';

    document.getElementById('editarFecha').value =
        paquete.Fecha_Solicitud
            ? String(paquete.Fecha_Solicitud).substring(0, 10)
            : '';

    document.getElementById('editarPlazo').value =
        paquete.Plazo_Paquete ?? '';

    document.getElementById('editarEsfuerzo').value =
        paquete.Esfuerzo_Paquete ?? '';

    document.getElementById('editarRevision').value =
        paquete.Plazo_Revision ?? '';

    document.getElementById('editarTasa').value =
        paquete.Tasa ?? '';

    document.getElementById('editarLinea').value =
        paquete.No_Linea ?? '';

    document.getElementById('editarContrato').value =
        paquete.Contrato ?? '';

    document.getElementById('editarDescripcion').value =
        paquete.Descripcion ?? '';

    document.getElementById('editarSolicitado').value =
        paquete.Solicitado_Por ?? '';

    document.getElementById('editarRecibido').value =
        paquete.Recibido_Por ?? '';

    // Conservar el ID de actividad desde la consulta SQL.
    actividadesEdicion = (paquete.Actividades || []).map(a => ({
        id: String(a.id),
        nombre: a.nombre,
        horas: Number(a.horas) || 0
    }));

    mostrarActividadesEdicion();
    calcularHorasEdicion();

    document.getElementById('modalEditar').showModal();

}

function agregarActividadEdicion() {

    const select =
        document.getElementById('editarSelectActividad');

    const horasInput =
        document.getElementById('editarHorasActividad');

    const id = select.value;

    const nombre =
        select.options[select.selectedIndex]?.text;

    const horas = horasInput.value;

    if (!id) {
        alert('Selecciona una actividad.');
        return;
    }

    if (
        horas === '' ||
        !Number.isFinite(Number(horas)) ||
        Number(horas) < 0
    ) {
        alert('Ingresa una cantidad de horas válida.');
        return;
    }

    if (actividadesEdicion.some(a => a.id === id)) {
        alert('Esta actividad ya fue agregada.');
        return;
    }

    actividadesEdicion.push({
        id,
        nombre,
        horas: Number(horas)
    });

    select.value = '';
    horasInput.value = '';

    mostrarActividadesEdicion();
    calcularHorasEdicion();

}

/*
 * Muestra las actividades del paquete en el modal de edición.
 *
 * Ahora las horas son campos numéricos editables directamente
 * en cada fila, en lugar de mostrarse como texto.
 *
 * Cada cambio actualiza el arreglo actividadesEdicion y
 * recalcula automáticamente el resumen de horas.
 */

function mostrarActividadesEdicion() {

    const tabla =
        document.getElementById('editarTablaActividades');

    tabla.innerHTML = '';

    if (!actividadesEdicion.length) {

        tabla.innerHTML = `
            <tr>
                <td colspan="3" class="text-center py-6 text-slate-400">
                    Todavía no has agregado actividades.
                </td>
            </tr>
        `;

        return;
    }

    actividadesEdicion.forEach((actividad, index) => {

        const fila = document.createElement('tr');

        fila.className = 'border-t border-slate-100';

        // Nombre de la actividad.
        const nombre = document.createElement('td');

        nombre.textContent = actividad.nombre;

        // Campo editable para las horas.
        const celdaHoras = document.createElement('td');

        const inputHoras = document.createElement('input');

        inputHoras.type = 'number';
        inputHoras.name = 'actividad_horas[]';
        inputHoras.className = 'campo';
        inputHoras.style.maxWidth = '125px';
        inputHoras.min = '0';
        inputHoras.step = '0.01';
        inputHoras.required = true;
        inputHoras.value = Number(actividad.horas || 0).toFixed(2);

        // Actualizar el arreglo y recalcular al modificar las horas.
        inputHoras.addEventListener('input', () => {

            actividad.horas = inputHoras.value === ''
                ? 0
                : Number(inputHoras.value);

            calcularHorasEdicion();

        });

        celdaHoras.appendChild(inputHoras);

        // Botón para eliminar la actividad.
        const celdaAccion = document.createElement('td');

        const boton = document.createElement('button');

        boton.type = 'button';
        boton.textContent = 'Eliminar';

        boton.className =
            'text-red-600 hover:text-red-800 font-semibold';

        boton.addEventListener(
            'click',
            () => eliminarActividadEdicion(index)
        );

        celdaAccion.appendChild(boton);

        fila.append(nombre, celdaHoras, celdaAccion);

        // ID de la actividad que se enviará al formulario.
        const inputId = document.createElement('input');

        inputId.type = 'hidden';
        inputId.name = 'actividad_id[]';
        inputId.value = actividad.id;

        fila.appendChild(inputId);

        tabla.appendChild(fila);

    });

}

function eliminarActividadEdicion(index) {

    actividadesEdicion.splice(index, 1);

    mostrarActividadesEdicion();
    calcularHorasEdicion();

}

function calcularHorasEdicion() {

    const esfuerzo =
        Number(document.getElementById('editarEsfuerzo').value) || 0;

    const distribuidas = actividadesEdicion.reduce(
        (total, a) => total + a.horas,
        0
    );

    const diferencia = esfuerzo - distribuidas;

    document.getElementById('editarTotalEsfuerzo').textContent =
        formatoNumero(esfuerzo) + ' h';

    document.getElementById('editarTotalDistribuido').textContent =
        formatoNumero(distribuidas) + ' h';

    document.getElementById('editarDiferencia').textContent =
        formatoNumero(diferencia) + ' h';

    const estado =
        document.getElementById('editarEstadoHoras');

    if (Math.abs(diferencia) < 0.01) {

        estado.textContent =
            'Las horas están distribuidas correctamente.';

        estado.className =
            'text-sm mt-3 text-green-600 font-semibold';

    } else if (diferencia > 0) {

        estado.textContent =
            'Quedan ' + formatoNumero(diferencia) +
            ' horas pendientes de distribuir.';

        estado.className =
            'text-sm mt-3 text-amber-600';

    } else {

        estado.textContent =
            'Las horas distribuidas superan el esfuerzo por ' +
            formatoNumero(Math.abs(diferencia)) + ' horas.';

        estado.className =
            'text-sm mt-3 text-red-600 font-semibold';

    }

}

document.getElementById('editarEsfuerzo')
    .addEventListener('input', calcularHorasEdicion);

function cerrarEditar() {
    document.getElementById('modalEditar').close();
}

document.getElementById('modalEditar').addEventListener('click', function(e) {

    if (e.target === this) {
        cerrarEditar();
    }

});

document.getElementById('formEditar').addEventListener('submit', function(e) {

    if (!actividadesEdicion.length) {

        e.preventDefault();

        alert('Debes agregar al menos una actividad.');

        return;
    }

    const esfuerzo =
        Number(document.getElementById('editarEsfuerzo').value);

    const distribuidas = actividadesEdicion.reduce(
        (total, a) => total + a.horas,
        0
    );

    if (
        distribuidas > esfuerzo + 0.000001 &&
        !confirm(
            'Las horas distribuidas superan el esfuerzo del paquete. ¿Deseas guardar los cambios de todas formas?'
        )
    ) {
        e.preventDefault();
    }

});

// ======================================================
// ELIMINACIÓN DE PAQUETE
// ======================================================

function confirmarEliminar(id, codigo) {

    document.getElementById('eliminarIdPaquete').value = id;

    document.getElementById('eliminarCodigo').textContent = codigo;

    document.getElementById('modalEliminar').showModal();

}

function cerrarEliminar() {
    document.getElementById('modalEliminar').close();
}

document.getElementById('modalEliminar').addEventListener('click', function(e) {

    if (e.target === this) {
        cerrarEliminar();
    }

});

</script>

</body>
</html>