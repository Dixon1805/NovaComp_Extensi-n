
<?php
session_start();
require_once 'conexion.php';

$mensaje = $_SESSION['mensaje_pases'] ?? null;
unset($_SESSION['mensaje_pases']);

function limpiar($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function redireccionar(): void {
    $buscar = trim($_POST['buscar'] ?? $_GET['buscar'] ?? '');
    $url = 'pases_produccion.php';

    if ($buscar !== '') {
        $url .= '?buscar=' . urlencode($buscar);
    }

    header("Location: $url");
    exit;
}

function validarPersonas($personas, $participaciones, PDO $conexion): array {
    if (
        !is_array($personas) ||
        !is_array($participaciones) ||
        count($personas) !== count($participaciones)
    ) {
        throw new Exception('Los datos de las personas no son válidos.');
    }

    $consulta = $conexion->query(
        "SELECT id_Persona FROM dbo.Datos_Personales"
    );

    $disponibles = array_map(
        'strval',
        array_column($consulta->fetchAll(PDO::FETCH_ASSOC), 'id_Persona')
    );

    $ids = [];
    $resultado = [];

    foreach ($personas as $i => $idPersona) {
        if ($idPersona === '') {
            continue;
        }

        $idPersona = (string)(int)$idPersona;

        if (!in_array($idPersona, $disponibles, true)) {
            throw new Exception('Una de las personas seleccionadas no existe.');
        }

        if (in_array($idPersona, $ids, true)) {
            throw new Exception('No puedes agregar a la misma persona dos veces.');
        }

        if (
            !isset($participaciones[$i]) ||
            !in_array($participaciones[$i], ['Si', 'No'], true)
        ) {
            throw new Exception('La participación de una persona no es válida.');
        }

        $ids[] = $idPersona;

        $resultado[] = [
            'id_Persona' => (int)$idPersona,
            'Participacion' => $participaciones[$i]
        ];
    }

    return $resultado;
}

// ==================================================
// PROCESAR FORMULARIOS
// ==================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    if (in_array($accion, ['registrar', 'editar'], true)) {
        $idPase = (int)($_POST['id_pase'] ?? 0);
        $fecha = trim($_POST['fecha'] ?? '');
        $hora = trim($_POST['hora'] ?? '');
        $descripcion = trim($_POST['descripcion'] ?? '');
        $contacto = trim($_POST['contacto'] ?? '');
        $ejecutor = trim($_POST['ejecutor'] ?? '');
        $observaciones = trim($_POST['observaciones'] ?? '');
        $resultado = trim($_POST['resultado'] ?? '');
        $estado = trim($_POST['estado'] ?? '');

        try {
            if (
                $fecha === '' ||
                $hora === '' ||
                $descripcion === '' ||
                $contacto === '' ||
                $ejecutor === '' ||
                !in_array($estado, ['Realizado', 'Rechazado'], true)
            ) {
                throw new Exception('Completa todos los campos obligatorios.');
            }

            if (
                mb_strlen($descripcion) > 200 ||
                mb_strlen($contacto) > 50 ||
                mb_strlen($ejecutor) > 50 ||
                mb_strlen($observaciones) > 200 ||
                mb_strlen($resultado) > 200
            ) {
                throw new Exception(
                    'Uno o varios campos superan la cantidad máxima de caracteres.'
                );
            }

            $personas = validarPersonas(
                $_POST['personas'] ?? [],
                $_POST['participaciones'] ?? [],
                $conexion
            );

            $conexion->beginTransaction();

            if ($accion === 'registrar') {
                $sql = "INSERT INTO dbo.PasesProduccion
                    (
                        Fecha,
                        Hora,
                        Descripcion,
                        Contacto,
                        Ejecutor,
                        Observaciones,
                        Resultado,
                        Estado
                    )
                    OUTPUT INSERTED.Id_Pase
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)";

                $stmt = $conexion->prepare($sql);

                $stmt->execute([
                    $fecha,
                    $hora,
                    $descripcion,
                    $contacto,
                    $ejecutor,
                    $observaciones !== '' ? $observaciones : null,
                    $resultado !== '' ? $resultado : null,
                    $estado
                ]);

                $idPase = (int)$stmt->fetchColumn();

            } else {
                if ($idPase <= 0) {
                    throw new Exception('El pase seleccionado no es válido.');
                }

                $stmt = $conexion->prepare("
                    UPDATE dbo.PasesProduccion
                    SET
                        Fecha = ?,
                        Hora = ?,
                        Descripcion = ?,
                        Contacto = ?,
                        Ejecutor = ?,
                        Observaciones = ?,
                        Resultado = ?,
                        Estado = ?
                    WHERE Id_Pase = ?
                ");

                $stmt->execute([
                    $fecha,
                    $hora,
                    $descripcion,
                    $contacto,
                    $ejecutor,
                    $observaciones !== '' ? $observaciones : null,
                    $resultado !== '' ? $resultado : null,
                    $estado,
                    $idPase
                ]);

                if ($stmt->rowCount() === 0) {
                    $verificar = $conexion->prepare("
                        SELECT COUNT(*)
                        FROM dbo.PasesProduccion
                        WHERE Id_Pase = ?
                    ");

                    $verificar->execute([$idPase]);

                    if ((int)$verificar->fetchColumn() === 0) {
                        throw new Exception(
                            'No se encontró el pase que intentas editar.'
                        );
                    }
                }

                $stmtEliminar = $conexion->prepare("
                    DELETE FROM dbo.Personas_PasesProduccion
                    WHERE Id_Pase = ?
                ");

                $stmtEliminar->execute([$idPase]);
            }

            if ($personas) {
                $stmtPersona = $conexion->prepare("
                    INSERT INTO dbo.Personas_PasesProduccion
                        (Id_Pase, id_Persona, Participacion)
                    VALUES (?, ?, ?)
                ");

                foreach ($personas as $persona) {
                    $stmtPersona->execute([
                        $idPase,
                        $persona['id_Persona'],
                        $persona['Participacion']
                    ]);
                }
            }

            $conexion->commit();

            $_SESSION['mensaje_pases'] = $accion === 'registrar'
                ? 'Pase a producción registrado correctamente.'
                : 'Pase a producción actualizado correctamente.';

        } catch (Throwable $e) {
            if ($conexion->inTransaction()) {
                $conexion->rollBack();
            }

            $_SESSION['mensaje_pases'] = 'Error: ' . $e->getMessage();
        }

        redireccionar();
    }

    if ($accion === 'eliminar') {
        $idPase = (int)($_POST['id_pase'] ?? 0);

        try {
            $stmt = $conexion->prepare("
                DELETE FROM dbo.PasesProduccion
                WHERE Id_Pase = ?
            ");

            $stmt->execute([$idPase]);

            $_SESSION['mensaje_pases'] = 'Pase eliminado correctamente.';

        } catch (Throwable $e) {
            $_SESSION['mensaje_pases'] =
                'Error al eliminar el pase: ' . $e->getMessage();
        }

        redireccionar();
    }
}

// ==================================================
// CONSULTAR PERSONAS DISPONIBLES
// ==================================================

$stmtPersonas = $conexion->query("
    SELECT id_Persona, Identificacion, Nombre
    FROM dbo.Datos_Personales
    ORDER BY Nombre ASC
");

$personasDisponibles = $stmtPersonas->fetchAll(PDO::FETCH_ASSOC);

// ==================================================
// BÚSQUEDA Y LISTADO PRINCIPAL
// ==================================================

$buscar = trim($_GET['buscar'] ?? '');

$sql = "
    SELECT
        P.Id_Pase,
        P.Fecha,
        P.Hora,
        P.Descripcion,
        P.Contacto,
        P.Ejecutor,
        P.Observaciones,
        P.Resultado,
        P.Estado,
        COUNT(D.Id) AS Cantidad_Personas
    FROM dbo.PasesProduccion P
    LEFT JOIN dbo.Personas_PasesProduccion D
        ON P.Id_Pase = D.Id_Pase
    WHERE 1 = 1
";

$parametros = [];

if ($buscar !== '') {
    $sql .= "
        AND (
            CAST(P.Id_Pase AS VARCHAR(20)) LIKE ?
            OR P.Descripcion LIKE ?
            OR P.Contacto LIKE ?
            OR P.Ejecutor LIKE ?
            OR P.Estado LIKE ?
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
        P.Id_Pase,
        P.Fecha,
        P.Hora,
        P.Descripcion,
        P.Contacto,
        P.Ejecutor,
        P.Observaciones,
        P.Resultado,
        P.Estado
    ORDER BY P.Id_Pase ASC
";

$stmt = $conexion->prepare($sql);
$stmt->execute($parametros);

$pases = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ==================================================
// CARGAR PERSONAS DE LOS PASES
// ==================================================

$detallesPases = [];

if ($pases) {
    $ids = array_map(
        'intval',
        array_column($pases, 'Id_Pase')
    );

    $marcas = implode(',', array_fill(0, count($ids), '?'));

    $stmtDetalle = $conexion->prepare("
        SELECT
            D.Id_Pase,
            D.id_Persona,
            D.Participacion,
            DP.Nombre,
            DP.Identificacion
        FROM dbo.Personas_PasesProduccion D
        INNER JOIN dbo.Datos_Personales DP
            ON DP.id_Persona = D.id_Persona
        WHERE D.Id_Pase IN ($marcas)
        ORDER BY DP.Nombre ASC
    ");

    $stmtDetalle->execute($ids);

    foreach ($stmtDetalle->fetchAll(PDO::FETCH_ASSOC) as $persona) {
        $detallesPases[(int)$persona['Id_Pase']][] = $persona;
    }
}

// ==================================================
// PREPARAR DATOS PARA JAVASCRIPT
// ==================================================

$datosPases = [];

foreach ($pases as $pase) {
    $id = (int)$pase['Id_Pase'];

    $datosPases[$id] = [
        'Id_Pase' => $id,
        'Fecha' => date('Y-m-d', strtotime($pase['Fecha'])),
        'Hora' => substr((string)$pase['Hora'], 0, 5),
        'Descripcion' => $pase['Descripcion'],
        'Contacto' => $pase['Contacto'],
        'Ejecutor' => $pase['Ejecutor'],
        'Observaciones' => $pase['Observaciones'] ?? '',
        'Resultado' => $pase['Resultado'] ?? '',
        'Estado' => $pase['Estado'],

        'Personas' => array_map(static function ($persona) {
            return [
                'id_Persona' => (int)$persona['id_Persona'],
                'Nombre' => $persona['Nombre'],
                'Identificacion' => $persona['Identificacion'],
                'Participacion' => $persona['Participacion']
            ];
        }, $detallesPases[$id] ?? [])
    ];
}
?>

<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Pases a Producción</title>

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
            box-shadow: 0 20px 60px rgba(0, 0, 0, .2);
        }

        dialog::backdrop {
            background: rgba(15, 23, 42, .65);
            backdrop-filter: blur(3px);
        }

        #modalEliminar {
            width: min(450px, 95%);
        }

        /* MODAL DE ALERTA DE PERSONA REPETIDA */
        #modalAlertaPersona {
            width: min(420px, 95%);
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
                Pases a Producción
            </h1>

            <p class="text-sm text-slate-500 mt-1">
                Administración y registro de pases a producción.
            </p>
        </div>

        <button
            type="button"
            onclick="abrirNuevo()"
            class="btn-azul"
        >
            + Nuevo pase
        </button>

    </div>

    <?php if ($mensaje): ?>
        <div class="mb-5 p-4 rounded-lg bg-green-100 text-green-800">
            <?= limpiar($mensaje) ?>
        </div>
    <?php endif; ?>

    <!-- TABLA PRINCIPAL -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200">

        <!-- TÍTULO Y BUSCADOR -->
        <div class="p-5 border-b border-slate-200">

            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">

                <div>
                    <h2 class="font-bold text-lg">
                        Pases registrados
                    </h2>

                    <p class="text-xs text-slate-500 mt-1">
                        <?= count($pases) ?> registros encontrados
                    </p>
                </div>

                <!-- BUSCADOR A LA DERECHA -->
                <form
                    method="GET"
                    class="flex flex-col sm:flex-row gap-2 w-full lg:w-auto"
                >

                    <input
                        type="text"
                        name="buscar"
                        value="<?= limpiar($buscar) ?>"
                        placeholder="Buscar pases..."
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
                            href="pases_produccion.php"
                            class="btn-secundario whitespace-nowrap flex items-center justify-center"
                        >
                            Limpiar filtro
                        </a>

                    </div>

                </form>

            </div>

        </div>

        <!-- CONTENIDO DE LA TABLA -->
        <div class="overflow-x-auto">

            <table class="tabla w-full text-sm">

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Fecha</th>
                        <th>Hora</th>
                        <th>Descripción</th>
                        <th>Contacto</th>
                        <th>Ejecutor</th>
                        <th>Observaciones</th>
                        <th>Resultado</th>
                        <th>Estado</th>
                        <th>Personas</th>
                        <th>Acciones</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if ($pases): ?>

                        <?php foreach ($pases as $pase): ?>

                            <tr class="border-t border-slate-100 hover:bg-slate-50">

                                <td class="font-semibold">
                                    <?= limpiar($pase['Id_Pase']) ?>
                                </td>

                                <td class="whitespace-nowrap">
                                    <?= limpiar(date('d/m/Y', strtotime($pase['Fecha']))) ?>
                                </td>

                                <td class="whitespace-nowrap">
                                    <?= limpiar(substr((string)$pase['Hora'], 0, 5)) ?>
                                </td>

                                <td class="min-w-[180px]">
                                    <?= limpiar($pase['Descripcion']) ?>
                                </td>

                                <td>
                                    <?= limpiar($pase['Contacto']) ?>
                                </td>

                                <td>
                                    <?= limpiar($pase['Ejecutor']) ?>
                                </td>

                                <td class="min-w-[150px]">
                                    <?= limpiar($pase['Observaciones']) ?>
                                </td>

                                <td class="min-w-[150px]">
                                    <?= limpiar($pase['Resultado']) ?>
                                </td>

                                <td>

                                    <?php if ($pase['Estado'] === 'Realizado'): ?>

                                        <span class="px-2 py-1 rounded-full bg-green-100 text-green-700 text-xs font-semibold">
                                            Realizado
                                        </span>

                                    <?php else: ?>

                                        <span class="px-2 py-1 rounded-full bg-red-100 text-red-700 text-xs font-semibold">
                                            Rechazado
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td class="text-center">
                                    <?= limpiar($pase['Cantidad_Personas']) ?>
                                </td>

                                <td class="whitespace-nowrap">

                                    <div class="inline-flex items-center gap-4 whitespace-nowrap">

                                        <button
                                            type="button"
                                            onclick="verDetalle(<?= (int)$pase['Id_Pase'] ?>)"
                                            class="text-blue-600 hover:text-blue-800 font-semibold"
                                        >
                                            Ver
                                        </button>

                                        <button
                                            type="button"
                                            onclick="abrirEditar(<?= (int)$pase['Id_Pase'] ?>)"
                                            class="text-amber-600 hover:text-amber-800 font-semibold"
                                        >
                                            Editar
                                        </button>

                                        <button
                                            type="button"
                                            onclick="confirmarEliminar(<?= (int)$pase['Id_Pase'] ?>)"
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
                            <td colspan="11" class="text-center py-10 text-slate-400">
                                No se encontraron pases a producción.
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

    <form method="POST" id="formPase" class="p-6 sm:p-8">

        <input type="hidden" name="accion" id="accionFormulario" value="registrar">
        <input type="hidden" name="id_pase" id="idPaseFormulario" value="">
        <input type="hidden" name="buscar" value="<?= limpiar($buscar) ?>">

        <div class="flex justify-between items-center mb-7">

            <div>
                <h2 class="text-xl font-bold text-slate-900" id="tituloFormulario">
                    Nuevo pase a producción
                </h2>

                <p class="text-sm text-slate-500 mt-1">
                    Completa la información y agrega las personas relacionadas.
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
                    <label class="etiqueta">Fecha *</label>
                    <input type="date" name="fecha" id="fecha" class="campo" required>
                </div>

                <div>
                    <label class="etiqueta">Hora *</label>
                    <input type="time" name="hora" id="hora" class="campo" required>
                </div>

                <div class="md:col-span-2">

                    <label class="etiqueta">Descripción *</label>

                    <input
                        type="text"
                        name="descripcion"
                        id="descripcion"
                        maxlength="200"
                        class="campo"
                        required
                    >

                </div>

                <div>

                    <label class="etiqueta">Contacto *</label>

                    <input
                        type="text"
                        name="contacto"
                        id="contacto"
                        maxlength="50"
                        class="campo"
                        required
                    >

                </div>

                <div>

                    <label class="etiqueta">Ejecutor *</label>

                    <input
                        type="text"
                        name="ejecutor"
                        id="ejecutor"
                        maxlength="50"
                        class="campo"
                        required
                    >

                </div>

                <div>

                    <label class="etiqueta">Observaciones</label>

                    <input
                        type="text"
                        name="observaciones"
                        id="observaciones"
                        maxlength="200"
                        class="campo"
                    >

                </div>

                <div>

                    <label class="etiqueta">Resultado</label>

                    <input
                        type="text"
                        name="resultado"
                        id="resultado"
                        maxlength="200"
                        class="campo"
                    >

                </div>

                <div class="md:col-span-2">

                    <label class="etiqueta">Estado *</label>

                    <select name="estado" id="estado" class="campo" required>
                        <option value="">Seleccionar estado...</option>
                        <option value="Realizado">Realizado</option>
                        <option value="Rechazado">Rechazado</option>
                    </select>

                </div>

            </div>

        </div>

        <!-- PERSONAS RELACIONADAS -->
        <div class="mb-6">

            <h3 class="font-bold text-slate-700 mb-1">
                02. Personas relacionadas
            </h3>

            <p class="text-sm text-slate-500 mb-4">
                Agrega las personas que participaron o estuvieron relacionadas con el pase.
            </p>

            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4">

                <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-3 mb-4">

                    <div>
                        <p class="font-semibold text-slate-700">
                            Participantes
                        </p>

                        <p class="text-xs text-slate-500 mt-1">
                            Indica si cada persona participó en el pase.
                        </p>
                    </div>

                    <button
                        type="button"
                        onclick="agregarPersona()"
                        class="btn-azul"
                    >
                        + Agregar persona
                    </button>

                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-2 text-xs font-bold uppercase tracking-wide text-slate-500">
                    <div>Persona</div>
                    <div>Participación</div>
                </div>

                <div id="contenedorPersonas" class="space-y-3"></div>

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
                Guardar pase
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
                    Detalle del pase
                </h2>

                <p class="text-sm text-slate-500 mt-1">
                    Información general y personas relacionadas.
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

        <div class="flex flex-col-reverse sm:flex-row justify-end gap-3 border-t border-slate-200 pt-4 mt-5">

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
<!-- MODAL CONFIRMAR ELIMINACIÓN -->
<!-- ================================================== -->

<dialog id="modalEliminar">

    <form method="POST" class="p-6 sm:p-7">

        <input type="hidden" name="accion" value="eliminar">
        <input type="hidden" name="id_pase" id="eliminarId">
        <input type="hidden" name="buscar" value="<?= limpiar($buscar) ?>">

        <div class="mb-6">

            <h2 class="text-lg font-bold text-slate-900">
                Eliminar pase a producción
            </h2>

            <p class="text-sm text-slate-600 mt-2">
                ¿Estás seguro de que deseas eliminar el pase
                <strong id="eliminarTexto"></strong>?

                También se eliminarán las personas relacionadas.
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
<!-- MODAL PERSONA REPETIDA -->
<!-- ================================================== -->

<dialog id="modalAlertaPersona">

    <div class="p-7 text-center">

        <!-- ÍCONO DE ADVERTENCIA -->
        <div class="mx-auto flex items-center justify-center
            w-16 h-16 rounded-full bg-amber-100 mb-5">

            <svg
                xmlns="http://www.w3.org/2000/svg"
                class="w-9 h-9 text-amber-600"
                fill="none"
                viewBox="0 0 24 24"
                stroke="currentColor"
                stroke-width="1.8"
            >
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M12 9v3.5m0 3h.01M10.3 3.9
                    2.7 17.1A2 2 0 004.4 20h15.2
                    a2 2 0 001.7-2.9L13.7 3.9
                    a2 2 0 00-3.4 0z"
                />
            </svg>

        </div>

        <!-- MENSAJE -->
        <h2 class="text-xl font-bold text-slate-900">
            Persona ya agregada
        </h2>

        <p class="text-sm text-slate-500 mt-3 leading-relaxed">
            Esta persona ya se encuentra en la lista.
            No puedes agregarla dos veces al mismo pase de producción.
        </p>

        <!-- BOTÓN -->
        <div class="mt-7">

            <button
                type="button"
                onclick="document.getElementById('modalAlertaPersona').close()"
                class="btn-azul w-full"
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

const personasDisponibles = <?= json_encode(
    $personasDisponibles,
    JSON_UNESCAPED_UNICODE |
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_AMP |
    JSON_HEX_QUOT
) ?>;

const datosPases = <?= json_encode(
    $datosPases,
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

// ==================================================
// AGREGAR PERSONAS
// ==================================================

function agregarPersona(idSeleccionado = '', participacion = 'Si') {
    const contenedor = document.getElementById('contenedorPersonas');
    const fila = document.createElement('div');

    fila.className = `
        grid
        grid-cols-1
        sm:grid-cols-2
        gap-3
        items-center
        persona-fila
    `;

    const opciones = personasDisponibles.map(persona => `
        <option
            value="${escapeHTML(persona.id_Persona)}"
            ${String(persona.id_Persona) === String(idSeleccionado) ? 'selected' : ''}
        >
            ${escapeHTML(persona.Nombre)} - ${escapeHTML(persona.Identificacion)}
        </option>
    `).join('');

    fila.innerHTML = `
        <div>
            <select name="personas[]" class="campo">
                <option value="">Seleccionar persona</option>
                ${opciones}
            </select>
        </div>

        <div class="flex gap-2">

            <select name="participaciones[]" class="campo">
                <option value="Si" ${participacion === 'Si' ? 'selected' : ''}>
                    Si
                </option>

                <option value="No" ${participacion === 'No' ? 'selected' : ''}>
                    No
                </option>
            </select>

            <button
                type="button"
                onclick="this.closest('.persona-fila').remove()"
                class="text-red-600 hover:text-red-800 px-2"
                title="Eliminar persona"
            >
                ✕
            </button>

        </div>
    `;

    contenedor.appendChild(fila);

    // Detectar personas repetidas al seleccionarlas.
    const selectPersona = fila.querySelector('select[name="personas[]"]');

    selectPersona.addEventListener('change', function() {

        const idSeleccionado = this.value;

        if (!idSeleccionado) {
            return;
        }

        const selects = document.querySelectorAll(
            '#contenedorPersonas select[name="personas[]"]'
        );

        let repetida = false;

        selects.forEach(otroSelect => {
            if (
                otroSelect !== this &&
                otroSelect.value === idSeleccionado
            ) {
                repetida = true;
            }
        });

        if (repetida) {
            // Limpiar la selección duplicada.
            this.value = '';

            // Mostrar el modal personalizado.
            document.getElementById('modalAlertaPersona').showModal();
        }

    });
}

// ==================================================
// LIMPIAR FORMULARIO
// ==================================================

function limpiarFormulario() {
    document.getElementById('formPase').reset();

    document.getElementById('accionFormulario').value = 'registrar';
    document.getElementById('idPaseFormulario').value = '';

    document.getElementById('tituloFormulario').textContent =
        'Registrar pase a producción';

    document.getElementById('botonGuardar').textContent =
        'Guardar pase';

    document.getElementById('contenedorPersonas').innerHTML = '';
}

// ==================================================
// ABRIR MODAL NUEVO
// ==================================================

function abrirNuevo() {
    limpiarFormulario();

    agregarPersona();

    document.getElementById('modalFormulario').showModal();
}

// ==================================================
// ABRIR MODAL EDITAR
// ==================================================

function abrirEditar(id) {
    const pase = datosPases[id];

    if (!pase) {
        alert('No se pudo cargar la información de este pase.');
        return;
    }

    limpiarFormulario();

    document.getElementById('accionFormulario').value = 'editar';
    document.getElementById('idPaseFormulario').value = pase.Id_Pase;

    document.getElementById('tituloFormulario').textContent =
        'Editar pase a producción #' + pase.Id_Pase;

    document.getElementById('botonGuardar').textContent =
        'Guardar cambios';

    document.getElementById('fecha').value = pase.Fecha;
    document.getElementById('hora').value = pase.Hora;
    document.getElementById('descripcion').value = pase.Descripcion;
    document.getElementById('contacto').value = pase.Contacto;
    document.getElementById('ejecutor').value = pase.Ejecutor;
    document.getElementById('observaciones').value = pase.Observaciones;
    document.getElementById('resultado').value = pase.Resultado;
    document.getElementById('estado').value = pase.Estado;

    if (pase.Personas.length) {
        pase.Personas.forEach(persona => {
            agregarPersona(
                persona.id_Persona,
                persona.Participacion
            );
        });
    } else {
        agregarPersona();
    }

    document.getElementById('modalFormulario').showModal();
}

// ==================================================
// VER DETALLE DEL PASE
// ==================================================

function verDetalle(id) {
    const pase = datosPases[id];

    if (!pase) {
        alert('No se pudo cargar la información de este pase.');
        return;
    }

    document.getElementById('modalDetalle').dataset.idPase =
        pase.Id_Pase;

    const estado = pase.Estado === 'Realizado'
        ? `
            <span class="inline-block px-2.5 py-1 rounded-full
                bg-green-100 text-green-700 text-xs font-bold
                border border-green-200">
                Realizado
            </span>
        `
        : `
            <span class="inline-block px-2.5 py-1 rounded-full
                bg-red-100 text-red-700 text-xs font-bold
                border border-red-200">
                Rechazado
            </span>
        `;

    // Crear filas de personas.
    let filasPersonas = '';

    if (pase.Personas.length) {
        filasPersonas = pase.Personas.map(persona => `
            <tr class="hover:bg-slate-50 transition-colors">

                <td class="px-3 py-2 border-b border-slate-100
                    text-slate-700 font-medium">
                    ${escapeHTML(persona.Nombre)}
                </td>

                <td class="px-3 py-2 border-b border-slate-100
                    text-slate-600">
                    ${escapeHTML(persona.Identificacion)}
                </td>

                <td class="px-3 py-2 border-b border-slate-100 text-center">
                    ${persona.Participacion === 'Si'
                        ? `
                            <span class="inline-block px-2.5 py-1 rounded-full
                                bg-green-100 text-green-700 text-xs
                                font-semibold border border-green-200">
                                Sí
                            </span>
                        `
                        : `
                            <span class="inline-block px-2.5 py-1 rounded-full
                                bg-slate-100 text-slate-600 text-xs
                                font-semibold border border-slate-200">
                                No
                            </span>
                        `
                    }
                </td>

            </tr>
        `).join('');

    } else {
        filasPersonas = `
            <tr>
                <td
                    colspan="3"
                    class="p-4 text-center text-slate-400
                    border-b border-slate-200"
                >
                    No hay personas asociadas a este pase.
                </td>
            </tr>
        `;
    }

    // Construir contenido del detalle.
    document.getElementById('contenidoDetalle').innerHTML = `

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm mb-5">

            <!-- NÚMERO DE PASE -->
            <div class="bg-white border border-slate-200 rounded-lg p-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Número de pase
                </p>

                <p class="font-bold text-slate-800 mt-0.5 text-sm">
                    #${pase.Id_Pase}
                </p>

            </div>

            <!-- ESTADO -->
            <div class="bg-white border border-slate-200 rounded-lg p-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Estado
                </p>

                <p class="mt-0.5">
                    ${estado}
                </p>

            </div>

            <!-- FECHA -->
            <div class="bg-white border border-slate-200 rounded-lg p-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Fecha
                </p>

                <p class="font-semibold text-slate-800 mt-0.5">
                    ${escapeHTML(pase.Fecha.split('-').reverse().join('/'))}
                </p>

            </div>

            <!-- HORA -->
            <div class="bg-white border border-slate-200 rounded-lg p-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Hora
                </p>

                <p class="font-semibold text-slate-800 mt-0.5">
                    ${escapeHTML(pase.Hora)}
                </p>

            </div>

            <!-- DESCRIPCIÓN -->
            <div class="bg-white border border-slate-200 rounded-lg p-2 sm:col-span-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Descripción
                </p>

                <p class="font-medium text-slate-800 mt-0.5 whitespace-pre-wrap leading-normal">
                    ${escapeHTML(pase.Descripcion)}
                </p>

            </div>

            <!-- CONTACTO -->
            <div class="bg-white border border-slate-200 rounded-lg p-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Contacto
                </p>

                <p class="font-semibold text-slate-800 mt-0.5">
                    ${escapeHTML(pase.Contacto)}
                </p>

            </div>

            <!-- EJECUTOR -->
            <div class="bg-white border border-slate-200 rounded-lg p-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Ejecutor
                </p>

                <p class="font-semibold text-slate-800 mt-0.5">
                    ${escapeHTML(pase.Ejecutor)}
                </p>

            </div>

            <!-- OBSERVACIONES -->
            <div class="bg-white border border-slate-200 rounded-lg p-2 sm:col-span-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Observaciones
                </p>

                <p class="font-medium text-slate-800 mt-0.5 whitespace-pre-wrap leading-normal">
                    ${escapeHTML(pase.Observaciones || '—')}
                </p>

            </div>

            <!-- RESULTADO -->
            <div class="bg-white border border-slate-200 rounded-lg p-2 sm:col-span-2">

                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide">
                    Resultado
                </p>

                <p class="font-medium text-slate-800 mt-0.5 whitespace-pre-wrap leading-normal">
                    ${escapeHTML(pase.Resultado || '—')}
                </p>

            </div>

        </div>

        <!-- PERSONAS RELACIONADAS -->
        <div class="border-t border-slate-200 pt-4">

            <div class="mb-3">

                <h3 class="font-bold text-slate-800 text-sm">
                    Personas relacionadas
                </h3>

                <p class="text-xs text-slate-500 mt-1">
                    Personas registradas para este pase de producción.
                </p>

            </div>

            <div class="overflow-x-auto border border-slate-200 rounded-lg">

                <table class="w-full text-sm border-collapse">

                    <thead class="bg-slate-100">

                        <tr>

                            <th class="px-3 py-2 text-left text-[11px]
                                font-bold uppercase tracking-wide
                                text-slate-600 border-b border-slate-200">
                                Persona
                            </th>

                            <th class="px-3 py-2 text-left text-[11px]
                                font-bold uppercase tracking-wide
                                text-slate-600 border-b border-slate-200">
                                Identificación
                            </th>

                            <th class="px-3 py-2 text-center text-[11px]
                                font-bold uppercase tracking-wide
                                text-slate-600 border-b border-slate-200">
                                Participación
                            </th>

                        </tr>

                    </thead>

                    <tbody class="bg-white divide-y divide-slate-100">
                        ${filasPersonas}
                    </tbody>

                </table>

            </div>

        </div>
    `;

    document.getElementById('modalDetalle').showModal();
}

// ==================================================
// DESCARGAR PDF
// ==================================================

function descargarPDF() {
    const id = document.getElementById('modalDetalle').dataset.idPase;

    if (!id) {
        alert('No se pudo identificar el pase.');
        return;
    }

    window.open(
        'pdf_pase_produccion.php?id=' + encodeURIComponent(id),
        '_blank'
    );
}

// ==================================================
// CONFIRMAR ELIMINACIÓN
// ==================================================

function confirmarEliminar(id) {
    document.getElementById('eliminarId').value = id;

    document.getElementById('eliminarTexto').textContent =
        '#' + id;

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
