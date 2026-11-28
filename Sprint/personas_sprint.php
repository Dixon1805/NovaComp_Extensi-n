<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'conexion.php';

function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirigirPersonas($sprint = ''): void {
    $url = 'personas_sprint.php';

    if ($sprint !== '' && ctype_digit((string)$sprint)) {
        $url .= '?sprint=' . (int)$sprint;
    }

    header('Location: ' . $url);
    exit;
}

$mensaje = $_SESSION['mensaje_personas'] ?? '';
$tipoMensaje = $_SESSION['tipo_mensaje_personas'] ?? 'success';

unset($_SESSION['mensaje_personas'], $_SESSION['tipo_mensaje_personas']);

$filtroSprint = trim((string)($_GET['sprint'] ?? ''));
$errores = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $accion = $_POST['accion'] ?? '';
    $sprintRedireccion = trim((string)($_POST['sprint_filtro'] ?? ''));

    try {

        if ($accion === 'guardar' || $accion === 'actualizar') {

            $idSprint = trim((string)($_POST['IdSprint'] ?? ''));
            $idPersona = trim((string)($_POST['id_Persona'] ?? ''));
            $idSprintArchivo = trim((string)($_POST['IdSprintArchivo'] ?? ''));

            $campos = ['HNormales', 'HExtra', 'Vacaciones', 'Incapacidad', 'Permisos'];
            $horas = [];

            if ($idSprint === '' || !ctype_digit($idSprint)) {
                throw new Exception('Seleccioná un sprint válido.');
            }

            if ($idPersona === '' || !ctype_digit($idPersona)) {
                throw new Exception('Seleccioná una persona válida.');
            }

            foreach ($campos as $campo) {

                $valor = trim((string)($_POST[$campo] ?? '0'));
                $valor = str_replace(',', '.', $valor);

                if ($valor === '' || !is_numeric($valor)) {
                    throw new Exception("El campo $campo debe contener un número válido.");
                }

                $numero = (float)$valor;

                if ($numero < 0 || $numero > 999999.99) {
                    throw new Exception("El campo $campo debe estar entre 0 y 999999.99.");
                }

                $horas[$campo] = number_format($numero, 2, '.', '');
            }

            $totalHoras = (float)$horas['HNormales']
                + (float)$horas['HExtra']
                - (float)$horas['Vacaciones']
                - (float)$horas['Incapacidad']
                - (float)$horas['Permisos'];

            $totalHoras = max(0, $totalHoras);

            // Validar que el sprint exista.
            $stmt = $conexion->prepare("SELECT COUNT(*) FROM Sprints WHERE IdSprint = ?");
            $stmt->execute([(int)$idSprint]);

            if ((int)$stmt->fetchColumn() === 0) {
                throw new Exception('El sprint seleccionado no existe.');
            }

            // Validar que la persona exista.
            $stmt = $conexion->prepare("SELECT COUNT(*) FROM Datos_Personales WHERE id_Persona = ?");
            $stmt->execute([(int)$idPersona]);

            if ((int)$stmt->fetchColumn() === 0) {
                throw new Exception('La persona seleccionada no existe.');
            }

            // Validar el archivo seleccionado.
            // Se permite NULL para registros sin archivo asignado.
            $archivoBD = null;

            if ($idSprintArchivo !== '') {

                if (!ctype_digit($idSprintArchivo)) {
                    throw new Exception('Seleccioná un archivo válido.');
                }

                $stmt = $conexion->prepare("
                    SELECT COUNT(*)
                    FROM SprintArchivos
                    WHERE IdSprintArchivo = ?
                      AND IdSprint = ?
                ");

                $stmt->execute([(int)$idSprintArchivo, (int)$idSprint]);

                if ((int)$stmt->fetchColumn() === 0) {
                    throw new Exception('El archivo seleccionado no pertenece al sprint indicado.');
                }

                $archivoBD = (int)$idSprintArchivo;
            }

            if ($accion === 'guardar') {

                $stmt = $conexion->prepare(
                    "SELECT COUNT(*) FROM SprintPersonas WHERE IdSprint = ? AND id_Persona = ?"
                );

                $stmt->execute([(int)$idSprint, (int)$idPersona]);

                if ((int)$stmt->fetchColumn() > 0) {
                    throw new Exception('Esta persona ya está registrada en ese sprint. Editá el registro existente.');
                }

                // Funciona tanto si IdSprintPersona es IDENTITY como si no lo es.
                $esIdentity = (int)$conexion->query(
                    "SELECT COLUMNPROPERTY(OBJECT_ID('dbo.SprintPersonas'), 'IdSprintPersona', 'IsIdentity')"
                )->fetchColumn() === 1;

                if ($esIdentity) {

                    $sql = "INSERT INTO SprintPersonas
                        (IdSprint, IdSprintArchivo, id_Persona, HNormales, HExtra, Vacaciones, Incapacidad, Permisos, Horas)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";

                    $params = [
                        (int)$idSprint,
                        $archivoBD,
                        (int)$idPersona,
                        $horas['HNormales'],
                        $horas['HExtra'],
                        $horas['Vacaciones'],
                        $horas['Incapacidad'],
                        $horas['Permisos'],
                        $totalHoras
                    ];

                } else {

                    $conexion->beginTransaction();

                    $siguienteId = (int)$conexion->query(
                        "SELECT ISNULL(MAX(IdSprintPersona), 0) + 1 FROM SprintPersonas WITH (UPDLOCK, HOLDLOCK)"
                    )->fetchColumn();

                    $sql = "INSERT INTO SprintPersonas
                        (IdSprintPersona, IdSprint, IdSprintArchivo, id_Persona, HNormales, HExtra, Vacaciones, Incapacidad, Permisos, Horas)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

                    $params = [
                        $siguienteId,
                        (int)$idSprint,
                        $archivoBD,
                        (int)$idPersona,
                        $horas['HNormales'],
                        $horas['HExtra'],
                        $horas['Vacaciones'],
                        $horas['Incapacidad'],
                        $horas['Permisos'],
                        $totalHoras
                    ];
                }

                $stmt = $conexion->prepare($sql);
                $stmt->execute($params);

                if ($conexion->inTransaction()) {
                    $conexion->commit();
                }

                $_SESSION['mensaje_personas'] = 'La persona se registró correctamente en el sprint.';

            } else {

                $idRegistro = trim((string)($_POST['IdSprintPersona'] ?? ''));

                if ($idRegistro === '' || !ctype_digit($idRegistro)) {
                    throw new Exception('El registro que intentás editar no es válido.');
                }

                $stmt = $conexion->prepare(
                    "SELECT COUNT(*) FROM SprintPersonas
                     WHERE IdSprint = ? AND id_Persona = ? AND IdSprintPersona <> ?"
                );

                $stmt->execute([(int)$idSprint, (int)$idPersona, (int)$idRegistro]);

                if ((int)$stmt->fetchColumn() > 0) {
                    throw new Exception('Esta persona ya tiene un registro en ese sprint.');
                }

                $sql = "UPDATE SprintPersonas SET
                    IdSprint = ?, IdSprintArchivo = ?, id_Persona = ?,
                    HNormales = ?, HExtra = ?, Vacaciones = ?,
                    Incapacidad = ?, Permisos = ?, Horas = ?
                    WHERE IdSprintPersona = ?";

                $stmt = $conexion->prepare($sql);

                $stmt->execute([
                    (int)$idSprint,
                    $archivoBD,
                    (int)$idPersona,
                    $horas['HNormales'],
                    $horas['HExtra'],
                    $horas['Vacaciones'],
                    $horas['Incapacidad'],
                    $horas['Permisos'],
                    $totalHoras,
                    (int)$idRegistro
                ]);

                $_SESSION['mensaje_personas'] = 'El registro se actualizó correctamente.';
            }

            $_SESSION['tipo_mensaje_personas'] = 'success';
            redirigirPersonas($idSprint);
        }

        if ($accion === 'eliminar') {

            $idRegistro = trim((string)($_POST['IdSprintPersona'] ?? ''));

            if ($idRegistro === '' || !ctype_digit($idRegistro)) {
                throw new Exception('El registro que intentás eliminar no es válido.');
            }

            $stmt = $conexion->prepare("DELETE FROM SprintPersonas WHERE IdSprintPersona = ?");
            $stmt->execute([(int)$idRegistro]);

            $_SESSION['mensaje_personas'] = 'El registro se eliminó correctamente.';
            $_SESSION['tipo_mensaje_personas'] = 'success';

            redirigirPersonas($sprintRedireccion);
        }

    } catch (Throwable $e) {

        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $_SESSION['mensaje_personas'] = $e instanceof PDOException
            ? 'Ocurrió un error al procesar la operación en la base de datos.'
            : $e->getMessage();

        $_SESSION['tipo_mensaje_personas'] = 'error';

        error_log('Error en personas_sprint.php: ' . $e->getMessage());

        redirigirPersonas($sprintRedireccion);
    }
}


// Obtener sprints.
$stmt = $conexion->query("
    SELECT IdSprint, CodigoSprint, FechaInicio, FechaFin
    FROM Sprints
    ORDER BY CodigoSprint ASC
");

$sprints = $stmt->fetchAll(PDO::FETCH_ASSOC);

$sprintsPorId = [];

foreach ($sprints as $s) {
    $sprintsPorId[(int)$s['IdSprint']] = $s;
}

if ($filtroSprint !== '' && (!ctype_digit($filtroSprint) || !isset($sprintsPorId[(int)$filtroSprint]))) {
    $filtroSprint = '';
}


// Obtener personas.
$stmt = $conexion->query("
    SELECT id_Persona, Identificacion, Nombre
    FROM Datos_Personales
    ORDER BY Nombre ASC
");

$personas = $stmt->fetchAll(PDO::FETCH_ASSOC);


// Obtener archivos de los sprints.
$stmt = $conexion->query("
    SELECT IdSprintArchivo, IdSprint, Archivo
    FROM SprintArchivos
    ORDER BY Archivo ASC
");

$archivos = $stmt->fetchAll(PDO::FETCH_ASSOC);


// Organizar archivos por sprint para utilizarlos en JavaScript.
$archivosPorSprint = [];

foreach ($archivos as $a) {

    $idSprintArchivo = (int)$a['IdSprint'];

    if (!isset($archivosPorSprint[$idSprintArchivo])) {
        $archivosPorSprint[$idSprintArchivo] = [];
    }

    $archivosPorSprint[$idSprintArchivo][] = [
        'id' => (int)$a['IdSprintArchivo'],
        'nombre' => $a['Archivo']
    ];
}


// Obtener registros.
$sql = "
    SELECT
        SP.IdSprintPersona,
        SP.IdSprint,
        SP.IdSprintArchivo,
        SP.id_Persona,
        SP.HNormales,
        SP.HExtra,
        SP.Vacaciones,
        SP.Incapacidad,
        SP.Permisos,
        SP.Horas,
        DP.Identificacion,
        DP.Nombre,
        S.CodigoSprint,
        S.FechaInicio,
        S.FechaFin,
        SA.Archivo
    FROM SprintPersonas SP
    INNER JOIN Datos_Personales DP ON DP.id_Persona = SP.id_Persona
    INNER JOIN Sprints S ON S.IdSprint = SP.IdSprint
    LEFT JOIN SprintArchivos SA
        ON SA.IdSprintArchivo = SP.IdSprintArchivo
        AND SA.IdSprint = SP.IdSprint
";

if ($filtroSprint !== '') {
    $sql .= " WHERE SP.IdSprint = :IdSprint";
}

$sql .= " ORDER BY SP.IdSprintPersona ASC";

$stmt = $conexion->prepare($sql);

if ($filtroSprint !== '') {
    $stmt->bindValue(':IdSprint', (int)$filtroSprint, PDO::PARAM_INT);
}

$stmt->execute();

$registros = $stmt->fetchAll(PDO::FETCH_ASSOC);


function fechaCorta($fecha): string {
    if (!$fecha) return '';

    try {
        return (new DateTime((string)$fecha))->format('d/m/Y');
    } catch (Throwable $e) {
        return (string)$fecha;
    }
}

?>

<!DOCTYPE html>
<html lang="es">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Personas por sprint</title>

<style>

*{box-sizing:border-box}

body{margin:0;padding:30px;font-family:Arial,Helvetica,sans-serif;background:#f4f6f9;color:#263238}

.contenedor{max-width:1250px;margin:0 auto}

h1{margin:0 0 8px;color:#1f2937;font-size:28px}

.subtitulo{margin:0 0 25px;color:#64748b;font-size:14px}

.panel{background:#fff;border-radius:12px;padding:25px;margin-bottom:25px;box-shadow:0 3px 12px rgba(0,0,0,.06)}

.encabezado-panel{display:flex;align-items:center;justify-content:space-between;gap:15px;flex-wrap:wrap}

.encabezado-panel h2{margin:0 0 8px;font-size:20px;color:#263238}

.subtitulo-panel{margin:0;color:#64748b;font-size:14px}

.barra{display:flex;align-items:end;gap:12px;flex-wrap:wrap}

.campo{display:flex;flex-direction:column;gap:7px;min-width:0}

.barra .campo{flex:1;min-width:220px}

label{font-size:14px;font-weight:bold;color:#374151}

input,select{width:100%;min-width:0;padding:11px 12px;border:1px solid #cbd5e1;border-radius:7px;background:#fff;color:#263238;font-size:14px}

input:focus,select:focus{outline:none;border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.12)}

.boton{display:inline-block;border:0;border-radius:7px;padding:10px 15px;font-size:14px;font-weight:bold;text-decoration:none;cursor:pointer;text-align:center;white-space:nowrap}

.azul{background:#2563eb;color:#fff}.azul:hover{background:#1d4ed8}

.gris{background:#e5e7eb;color:#374151}.amarillo{background:#e0ecff;color:#1d4ed8}.rojo{background:#fee2e2;color:#b91c1c}

.aviso{padding:13px 16px;margin-bottom:20px;border-radius:8px}

.success{color:#166534;background:#dcfce7;border:1px solid #bbf7d0}.error{color:#991b1b;background:#fee2e2;border:1px solid #fecaca}

.titulo-tabla{display:flex;justify-content:space-between;align-items:center;gap:15px;flex-wrap:wrap;margin-bottom:16px}

.titulo-tabla h2{margin:0;font-size:20px;color:#263238}.contador{font-size:14px;color:#64748b}

.busqueda{display:flex;align-items:center;gap:12px;flex-wrap:wrap}.busqueda input{max-width:300px}

.tabla-contenedor{width:100%;overflow-x:auto}

table{width:100%;border-collapse:collapse;min-width:1200px;font-size:14px}

th,td{padding:13px 12px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:middle;white-space:nowrap}

th{background:#f8fafc;color:#475569;font-weight:bold}

tbody tr:hover{background:#f8fafc}td small{color:#64748b}

.acciones{display:flex;gap:7px;align-items:center}.boton-mini{padding:8px 11px;font-size:13px}.acciones form{margin:0}

.vacio{padding:25px;text-align:center;color:#64748b}

.modal{display:none;position:fixed;inset:0;z-index:1000;padding:18px;background:rgba(15,23,42,.60);align-items:center;justify-content:center}

.modal.abierto{display:flex}

.modal-contenido{background:#fff;width:min(800px,calc(100% - 10px));max-width:800px;max-height:90vh;overflow-y:auto;border-radius:14px;box-shadow:0 15px 45px rgba(0,0,0,.25);color:#263238}

.modal-cabeza{display:flex;align-items:center;justify-content:space-between;gap:15px;padding:22px 25px;border-bottom:1px solid #e5e7eb;position:sticky;top:0;background:#fff;z-index:2}

.modal-cabeza h2{margin:0;font-size:20px}.cerrar{display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;border:0;border-radius:7px;background:#f1f5f9;color:#334155;font-size:24px;cursor:pointer}

.modal-cuerpo{padding:22px 25px}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.form-grid .completo{grid-column:1/-1}

.total{background:#eff6ff;font-weight:bold}.ayuda{font-size:12px;color:#64748b;margin-top:0;line-height:1.4}

.modal-pie{display:flex;justify-content:flex-end;gap:10px;padding:16px 25px;border-top:1px solid #e5e7eb;position:sticky;bottom:0;background:#fff}

body.modal-abierto{overflow:hidden}

@media(max-width:800px){body{padding:15px}.panel{padding:18px}.form-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}

@media(max-width:520px){h1{font-size:24px}.encabezado-panel{align-items:flex-start;flex-direction:column}.form-grid{grid-template-columns:1fr}.form-grid .completo{grid-column:auto}.modal{padding:8px}.modal-cabeza,.modal-cuerpo{padding:18px}.modal-pie{padding:14px;flex-direction:column-reverse}.modal-pie .boton{width:100%}.busqueda input{max-width:none}}

</style>
</head>

<body>

<div class="contenedor">

    <h1>Administración de personas por sprint</h1>
    <p class="subtitulo">Registra, consulta y administra las horas de cada persona asignada a un sprint.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="aviso <?= $tipoMensaje === 'error' ? 'error' : 'success' ?>"><?= h($mensaje) ?></div>
    <?php endif; ?>

    <section class="panel">

        <div class="encabezado-panel" style="margin-bottom:20px">

            <div>
                <h2>Personas registradas</h2>
                <p class="subtitulo-panel">Consulta y administra las asignaciones de cada sprint.</p>
            </div>

            <button type="button" class="boton azul" id="abrirNuevo">+ Agregar persona al sprint</button>

        </div>

        <form method="get" class="barra">

            <div class="campo">
                <label for="sprintFiltro">Filtrar por sprint</label>

                <select name="sprint" id="sprintFiltro">

                    <option value="">Todos los sprints</option>

                    <?php foreach ($sprints as $s): ?>

                        <option value="<?= (int)$s['IdSprint'] ?>" <?= $filtroSprint === (string)$s['IdSprint'] ? 'selected' : '' ?>>
                            <?= h($s['CodigoSprint']) ?> (<?= h(fechaCorta($s['FechaInicio'])) ?> - <?= h(fechaCorta($s['FechaFin'])) ?>)
                        </option>

                    <?php endforeach; ?>

                </select>
            </div>

            <button class="boton azul" type="submit">Filtrar</button>
            <a class="boton gris" href="personas_sprint.php">Limpiar filtro</a>

        </form>

    </section>


    <section class="panel">

        <div class="titulo-tabla">

            <h2>Detalle de asignaciones</h2>

            <div class="busqueda">
                <span class="contador"><?= count($registros) ?> registro(s)</span>
                <input type="search" id="buscar" placeholder="Buscar persona, sprint o archivo...">
            </div>

        </div>

        <div class="tabla-contenedor">

            <table id="tablaPersonas">

                <thead>
                    <tr>
                        <th>Sprint</th>
                        <th>Archivo</th>
                        <th>Identificación</th>
                        <th>Nombre</th>
                        <th>Horas normales</th>
                        <th>Horas extra</th>
                        <th>Vacaciones</th>
                        <th>Incapacidad</th>
                        <th>Permisos</th>
                        <th>Total horas invertidas</th>
                        <th>Acciones</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$registros): ?>

                    <tr>
                        <td colspan="11" class="vacio">No hay personas registradas para este filtro.</td>
                    </tr>

                <?php else: foreach ($registros as $r): ?>

                    <tr>

                        <td>
                            <?= h($r['CodigoSprint']) ?><br>
                            <small><?= h(fechaCorta($r['FechaInicio'])) ?> - <?= h(fechaCorta($r['FechaFin'])) ?></small>
                        </td>

                        <td><?= h($r['Archivo'] ?? 'Sin asignar') ?></td>

                        <td><?= h($r['Identificacion']) ?></td>

                        <td><?= h($r['Nombre']) ?></td>

                        <td><?= number_format((float)$r['HNormales'], 2, ',', '.') ?></td>

                        <td><?= number_format((float)$r['HExtra'], 2, ',', '.') ?></td>

                        <td><?= number_format((float)$r['Vacaciones'], 2, ',', '.') ?></td>

                        <td><?= number_format((float)$r['Incapacidad'], 2, ',', '.') ?></td>

                        <td><?= number_format((float)$r['Permisos'], 2, ',', '.') ?></td>

                        <td><strong><?= number_format((float)$r['Horas'], 2, ',', '.') ?></strong></td>

                        <td>
                            <div class="acciones">

                                <button type="button" class="boton boton-mini amarillo editar"
                                    data-id="<?= (int)$r['IdSprintPersona'] ?>"
                                    data-sprint="<?= (int)$r['IdSprint'] ?>"
                                    data-archivo="<?= h($r['IdSprintArchivo'] ?? '') ?>"
                                    data-persona="<?= (int)$r['id_Persona'] ?>"
                                    data-normales="<?= h($r['HNormales']) ?>"
                                    data-extra="<?= h($r['HExtra']) ?>"
                                    data-vacaciones="<?= h($r['Vacaciones']) ?>"
                                    data-incapacidad="<?= h($r['Incapacidad']) ?>"
                                    data-permisos="<?= h($r['Permisos']) ?>">Editar</button>

                                <form method="post" onsubmit="return confirm('¿Eliminar este registro de persona del sprint?');">

                                    <input type="hidden" name="accion" value="eliminar">
                                    <input type="hidden" name="IdSprintPersona" value="<?= (int)$r['IdSprintPersona'] ?>">
                                    <input type="hidden" name="sprint_filtro" value="<?= h($filtroSprint) ?>">

                                    <button type="submit" class="boton boton-mini rojo">Eliminar</button>

                                </form>

                            </div>
                        </td>

                    </tr>

                <?php endforeach; endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</div>


<div class="modal" id="modalPersona" aria-hidden="true">

    <div class="modal-contenido">

        <div class="modal-cabeza">
            <h2 id="tituloModal">Agregar persona al sprint</h2>
            <button type="button" class="cerrar" id="cerrarModal" aria-label="Cerrar">&times;</button>
        </div>

        <form method="post" id="formPersona">

            <div class="modal-cuerpo">

                <input type="hidden" name="accion" id="accion" value="guardar">
                <input type="hidden" name="IdSprintPersona" id="IdSprintPersona">
                <input type="hidden" name="sprint_filtro" value="<?= h($filtroSprint) ?>">

                <div class="form-grid">

                    <div class="campo completo">

                        <label for="IdSprint">Sprint *</label>

                        <select name="IdSprint" id="IdSprint" required>

                            <option value="">Seleccioná un sprint</option>

                            <?php foreach ($sprints as $s): ?>

                                <option value="<?= (int)$s['IdSprint'] ?>">
                                    <?= h($s['CodigoSprint']) ?> (<?= h(fechaCorta($s['FechaInicio'])) ?> - <?= h(fechaCorta($s['FechaFin'])) ?>)
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <!-- Selector de archivo debajo del sprint -->
                    <div class="campo completo">

                        <label for="IdSprintArchivo">Archivo</label>

                        <select name="IdSprintArchivo" id="IdSprintArchivo" disabled>

                            <option value="">Primero seleccioná un sprint</option>

                        </select>

                        <p class="ayuda">
                            Seleccioná el archivo en el que trabajó esta persona. Podés dejarlo sin asignar y completarlo después.
                        </p>

                    </div>


                    <div class="campo completo">

                        <label for="id_Persona">Persona *</label>

                        <select name="id_Persona" id="id_Persona" required>

                            <option value="">Seleccioná una persona</option>

                            <?php foreach ($personas as $p): ?>

                                <option value="<?= (int)$p['id_Persona'] ?>">
                                    <?= h($p['Nombre']) ?> — <?= h($p['Identificacion']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="campo">
                        <label for="HNormales">Horas normales *</label>
                        <input type="number" min="0" max="999999.99" step="0.01" name="HNormales" id="HNormales" value="0.00" required>
                    </div>

                    <div class="campo">
                        <label for="HExtra">Horas extra *</label>
                        <input type="number" min="0" max="999999.99" step="0.01" name="HExtra" id="HExtra" value="0.00" required>
                    </div>

                    <div class="campo">
                        <label for="Vacaciones">Vacaciones *</label>
                        <input type="number" min="0" max="999999.99" step="0.01" name="Vacaciones" id="Vacaciones" value="0.00" required>
                    </div>

                    <div class="campo">
                        <label for="Incapacidad">Incapacidad *</label>
                        <input type="number" min="0" max="999999.99" step="0.01" name="Incapacidad" id="Incapacidad" value="0.00" required>
                    </div>

                    <div class="campo">
                        <label for="Permisos">Permisos *</label>
                        <input type="number" min="0" max="999999.99" step="0.01" name="Permisos" id="Permisos" value="0.00" required>
                    </div>

                    <div class="campo">

                        <label for="HorasVista">Total de horas invertidas</label>

                        <input class="total" type="number" id="HorasVista" value="0.00" readonly>

                        <div class="ayuda">
                            Se calcula automáticamente sumando horas normales y extra, y restando vacaciones, incapacidades y permisos.
                        </div>

                    </div>

                </div>

            </div>

            <div class="modal-pie">

                <button type="button" class="boton gris" id="cancelarModal">Cancelar</button>
                <button type="submit" class="boton azul" id="guardarBoton">Guardar registro</button>

            </div>

        </form>

    </div>

</div>


<script>

const modal = document.getElementById('modalPersona');
const form = document.getElementById('formPersona');

const camposHoras = ['HNormales', 'HExtra', 'Vacaciones', 'Incapacidad', 'Permisos'];

const selectorSprint = document.getElementById('IdSprint');
const selectorArchivo = document.getElementById('IdSprintArchivo');

// Archivos organizados por sprint desde PHP.
const archivosPorSprint = <?= json_encode(
    $archivosPorSprint,
    JSON_UNESCAPED_UNICODE |
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_QUOT |
    JSON_HEX_AMP
) ?>;


// Actualizar los archivos disponibles según el sprint seleccionado.
function actualizarArchivos(idSprint, archivoSeleccionado = '') {

    selectorArchivo.innerHTML = '';

    const opcionInicial = document.createElement('option');
    opcionInicial.value = '';
    opcionInicial.textContent = 'Sin archivo asignado';

    selectorArchivo.appendChild(opcionInicial);

    if (!idSprint) {

        selectorArchivo.disabled = true;
        opcionInicial.textContent = 'Primero seleccioná un sprint';

        return;
    }

    const archivos = archivosPorSprint[idSprint] || [];

    if (archivos.length === 0) {

        selectorArchivo.disabled = true;
        opcionInicial.textContent = 'Este sprint no tiene archivos registrados';

        return;
    }

    selectorArchivo.disabled = false;

    archivos.forEach(archivo => {

        const opcion = document.createElement('option');

        opcion.value = archivo.id;
        opcion.textContent = archivo.nombre;

        selectorArchivo.appendChild(opcion);

    });

    if (archivoSeleccionado !== '' && archivoSeleccionado !== null) {
        selectorArchivo.value = String(archivoSeleccionado);
    } else {
        selectorArchivo.value = '';
    }
}


// Cuando se cambia el sprint, actualizar los archivos.
selectorSprint.addEventListener('change', function() {
    actualizarArchivos(this.value);
});


function actualizarTotal() {

    const normales = Number(document.getElementById('HNormales').value || 0);
    const extra = Number(document.getElementById('HExtra').value || 0);
    const vacaciones = Number(document.getElementById('Vacaciones').value || 0);
    const incapacidad = Number(document.getElementById('Incapacidad').value || 0);
    const permisos = Number(document.getElementById('Permisos').value || 0);

    const total = Math.max(0, normales + extra - vacaciones - incapacidad - permisos);

    document.getElementById('HorasVista').value = total.toFixed(2);
}


function abrirModal() {

    modal.classList.add('abierto');
    modal.setAttribute('aria-hidden', 'false');

    document.body.classList.add('modal-abierto');
}


function cerrarModal() {

    modal.classList.remove('abierto');
    modal.setAttribute('aria-hidden', 'true');

    document.body.classList.remove('modal-abierto');
}


function nuevoRegistro() {

    form.reset();

    document.getElementById('accion').value = 'guardar';
    document.getElementById('IdSprintPersona').value = '';

    document.getElementById('tituloModal').textContent = 'Agregar persona al sprint';
    document.getElementById('guardarBoton').textContent = 'Guardar registro';

    camposHoras.forEach(id => {
        document.getElementById(id).value = '0.00';
    });

    const filtro = document.getElementById('sprintFiltro').value;

    if (filtro) {
        selectorSprint.value = filtro;
    }

    actualizarArchivos(selectorSprint.value);

    actualizarTotal();

    abrirModal();
}


document.getElementById('abrirNuevo').addEventListener('click', nuevoRegistro);

document.getElementById('cerrarModal').addEventListener('click', cerrarModal);

document.getElementById('cancelarModal').addEventListener('click', cerrarModal);

modal.addEventListener('click', e => {
    if (e.target === modal) cerrarModal();
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') cerrarModal();
});

camposHoras.forEach(id => {
    document.getElementById(id).addEventListener('input', actualizarTotal);
});


// Editar registros.
document.querySelectorAll('.editar').forEach(btn => {

    btn.addEventListener('click', () => {

        form.reset();

        document.getElementById('accion').value = 'actualizar';
        document.getElementById('IdSprintPersona').value = btn.dataset.id;

        selectorSprint.value = btn.dataset.sprint;

        // Cargar los archivos del sprint y seleccionar el que tenía asignado.
        actualizarArchivos(btn.dataset.sprint, btn.dataset.archivo);

        document.getElementById('id_Persona').value = btn.dataset.persona;

        document.getElementById('HNormales').value = btn.dataset.normales;
        document.getElementById('HExtra').value = btn.dataset.extra;
        document.getElementById('Vacaciones').value = btn.dataset.vacaciones;
        document.getElementById('Incapacidad').value = btn.dataset.incapacidad;
        document.getElementById('Permisos').value = btn.dataset.permisos;

        document.getElementById('tituloModal').textContent = 'Editar registro de persona';
        document.getElementById('guardarBoton').textContent = 'Guardar cambios';

        actualizarTotal();

        abrirModal();

    });

});


// Buscar registros.
document.getElementById('buscar').addEventListener('input', function() {

    const termino = this.value.toLocaleLowerCase('es');

    document.querySelectorAll('#tablaPersonas tbody tr').forEach(fila => {

        fila.style.display = fila.textContent.toLocaleLowerCase('es').includes(termino) ? '' : 'none';

    });

});

</script>

</body>
</html>