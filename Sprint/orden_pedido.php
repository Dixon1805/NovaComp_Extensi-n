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

$estados = ['Abierta', 'Pagada', 'No utilizada'];

/* =========================================
   PROCESAR FORMULARIOS POST
========================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $estadoExito = null;
    $mensajeError = '';

    $datosFormulario = [
        'OP' => trim($_POST['OP'] ?? ''),
        'CantidadHoras' => trim($_POST['CantidadHoras'] ?? ''),
        'Reservadas' => trim($_POST['Reservadas'] ?? ''),
        'Contacto' => trim($_POST['Contacto'] ?? ''),
        'Equipo' => trim($_POST['Equipo'] ?? ''),
        'FechaInicio' => $_POST['FechaInicio'] ?? '',
        'FechaFin' => $_POST['FechaFin'] ?? '',
        'Estado' => $_POST['Estado'] ?? 'Abierta',
        'Observaciones' => trim($_POST['Observaciones'] ?? '')
    ];

    try {
        /* =====================================
           REGISTRAR O ACTUALIZAR
        ===================================== */
        if ($accion === 'guardar' || $accion === 'actualizar') {
            $op = $datosFormulario['OP'];
            $cantidadTexto = $datosFormulario['CantidadHoras'];
            $reservadasTexto = $datosFormulario['Reservadas'];
            $contacto = $datosFormulario['Contacto'];
            $equipo = $datosFormulario['Equipo'];
            $fechaInicio = $datosFormulario['FechaInicio'];
            $fechaFin = $datosFormulario['FechaFin'];
            $estado = $datosFormulario['Estado'];
            $observaciones = $datosFormulario['Observaciones'];

            if (
                $op === '' || strlen($op) > 10 ||
                $cantidadTexto === '' || $reservadasTexto === '' ||
                !is_numeric($cantidadTexto) || !is_numeric($reservadasTexto) ||
                !in_array($estado, $estados, true) ||
                strlen($contacto) > 100 ||
                strlen($equipo) > 100 ||
                strlen($observaciones) > 100
            ) {
                throw new Exception('Completa correctamente los campos. Revisa también los límites de caracteres.');
            }

            $cantidadHoras = (float)$cantidadTexto;
            $reservadas = (float)$reservadasTexto;

            if ($cantidadHoras < 0 || $reservadas < 0) {
                throw new Exception('La cantidad de horas y las horas reservadas no pueden ser negativas.');
            }

            if ($fechaInicio !== '') {
                $inicio = DateTime::createFromFormat('!Y-m-d', $fechaInicio);
                if (!$inicio || $inicio->format('Y-m-d') !== $fechaInicio) {
                    throw new Exception('La fecha de inicio no es válida.');
                }
            }

            if ($fechaFin !== '') {
                $fin = DateTime::createFromFormat('!Y-m-d', $fechaFin);
                if (!$fin || $fin->format('Y-m-d') !== $fechaFin) {
                    throw new Exception('La fecha final no es válida.');
                }
            }

            if ($fechaInicio !== '' && $fechaFin !== '' && $fechaFin < $fechaInicio) {
                throw new Exception('La fecha final no puede ser anterior a la fecha de inicio.');
            }

            // SQL Server almacena NULL cuando las fechas opcionales vienen vacías.
            $fechaInicio = $fechaInicio !== '' ? $fechaInicio : null;
            $fechaFin = $fechaFin !== '' ? $fechaFin : null;

            if ($accion === 'guardar') {
                $sql = "
                    INSERT INTO dbo.OrdenesPedidoSprint (
                        OP, CantidadHoras, Reservadas, Contacto, Equipo,
                        FechaInicio, FechaFin, Estado, Observaciones
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ";
                $stmt = $conexion->prepare($sql);
                $stmt->execute([
                    $op, $cantidadHoras, $reservadas, $contacto !== '' ? $contacto : null,
                    $equipo !== '' ? $equipo : null, $fechaInicio, $fechaFin,
                    $estado, $observaciones !== '' ? $observaciones : null
                ]);
                $estadoExito = 'creado';
            } else {
                $opOriginal = trim($_POST['OPOriginal'] ?? '');
                if ($opOriginal === '' || strlen($opOriginal) > 10) {
                    throw new Exception('La OP seleccionada para editar no es válida.');
                }

                $sql = "
                    UPDATE dbo.OrdenesPedidoSprint
                    SET OP = ?, CantidadHoras = ?, Reservadas = ?, Contacto = ?,
                        Equipo = ?, FechaInicio = ?, FechaFin = ?, Estado = ?, Observaciones = ?
                    WHERE OP = ?
                ";
                $stmt = $conexion->prepare($sql);
                $stmt->execute([
                    $op, $cantidadHoras, $reservadas, $contacto !== '' ? $contacto : null,
                    $equipo !== '' ? $equipo : null, $fechaInicio, $fechaFin,
                    $estado, $observaciones !== '' ? $observaciones : null, $opOriginal
                ]);
                $estadoExito = 'actualizado';
            }

        /* =====================================
           ELIMINAR
        ===================================== */
        } elseif ($accion === 'eliminar') {
            $op = trim($_POST['OP'] ?? '');
            if ($op === '' || strlen($op) > 10) {
                throw new Exception('La OP seleccionada no es válida.');
            }

            $stmt = $conexion->prepare('DELETE FROM dbo.OrdenesPedidoSprint WHERE OP = ?');
            $stmt->execute([$op]);
            $estadoExito = 'eliminado';
        }

    } catch (PDOException $e) {
        error_log($e->getMessage());
        if ($e->getCode() === '23000' || $e->getCode() === '23505' || strpos($e->getMessage(), '2627') !== false || strpos($e->getMessage(), '2601') !== false) {
            $mensajeError = 'No se pudo completar la operación. La OP puede estar repetida o existir un registro relacionado.';
        } else {
            $mensajeError = 'Ocurrió un error al comunicarse con la base de datos.';
        }
    } catch (Exception $e) {
        $mensajeError = $e->getMessage();
    }

    /* =========================================
       REDIRECCIÓN DESPUÉS DEL ÉXITO
    ========================================= */
    if ($estadoExito !== null) {
        $mensajesExito = [
            'creado' => 'Orden de pedido registrada correctamente.',
            'actualizado' => 'Orden de pedido actualizada correctamente.',
            'eliminado' => 'Orden de pedido eliminada correctamente.'
        ];
        $_SESSION['mensaje_orden_pedido'] = $mensajesExito[$estadoExito];
        $_SESSION['tipo_mensaje_orden_pedido'] = 'exito';
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    /* =========================================
       REDIRECCIÓN SI HAY UN ERROR
       Se conservan los datos en la sesión.
    ========================================= */
    if ($mensajeError !== '') {
        $_SESSION['mensaje_orden_pedido'] = $mensajeError;
        $_SESSION['tipo_mensaje_orden_pedido'] = 'error';
        $_SESSION['formulario_orden_pedido_error'] = [
            'accion' => $accion,
            'datos' => $datosFormulario,
            'opOriginal' => $_POST['OPOriginal'] ?? ''
        ];
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

/* =========================================
   RECUPERAR MENSAJE DESPUÉS DE REDIRECCIÓN
========================================= */
if (isset($_SESSION['mensaje_orden_pedido'])) {
    $mensaje = $_SESSION['mensaje_orden_pedido'];
    $tipoMensaje = $_SESSION['tipo_mensaje_orden_pedido'] ?? 'exito';
    unset($_SESSION['mensaje_orden_pedido'], $_SESSION['tipo_mensaje_orden_pedido']);
}

/* =========================================
   RECUPERAR FORMULARIO SI HUBO UN ERROR
========================================= */
if (isset($_SESSION['formulario_orden_pedido_error'])) {
    $errorFormulario = $_SESSION['formulario_orden_pedido_error'];
    unset($_SESSION['formulario_orden_pedido_error']);

    $datosRecuperados = $errorFormulario['datos'] ?? [];
    if (($errorFormulario['accion'] ?? '') === 'guardar') {
        $datosNuevo = $datosRecuperados;
        $abrirModalNuevoConError = true;
    }
    if (($errorFormulario['accion'] ?? '') === 'actualizar') {
        $datosEditar = $datosRecuperados;
        $datosEditar['OPOriginal'] = $errorFormulario['opOriginal'] ?? '';
        $abrirModalConError = true;
    }
}

/* =========================================
   CONSULTAR ÓRDENES DE PEDIDO
========================================= */
$stmt = $conexion->query("SELECT OP, CantidadHoras, Reservadas, Saldo, Contacto, Equipo, FechaInicio, FechaFin, Estado, Observaciones FROM dbo.OrdenesPedidoSprint ORDER BY OP ASC");
$ordenesPedido = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================================
   FUNCIÓN PARA ESCAPAR TEXTO
========================================= */
function h($valor) {
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

function fechaMostrar($fecha) {
    if (empty($fecha)) return '—';
    $marcaTiempo = strtotime((string)$fecha);
    return $marcaTiempo ? date('d/m/Y', $marcaTiempo) : '—';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrar órdenes de pedido</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 30px;
            font-family: Arial, Helvetica, sans-serif;
            background: #f4f6f9;
            color: #263238;
        }
        .contenedor { max-width: 1250px; margin: 0 auto; }
        h1 { margin: 0 0 8px; color: #1f2937; }
        .subtitulo { margin: 0 0 25px; color: #64748b; }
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
        .encabezado-panel h2 { margin: 0 0 8px; font-size: 20px; }
        .subtitulo-panel { margin: 0; color: #64748b; font-size: 14px; }
        .form-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 18px; }
        .campo { display: flex; flex-direction: column; gap: 7px; }
        .campo label { font-size: 14px; font-weight: bold; color: #374151; }
        .campo input, .campo select {
            width: 100%; min-width: 0; padding: 11px 12px;
            border: 1px solid #cbd5e1; border-radius: 7px;
            background: #fff; font-size: 14px;
        }
        .campo input:focus, .campo select:focus {
            outline: none; border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .12);
        }
        .total {
            background: #eff6ff !important;
            font-weight: bold;
            color: #1d4ed8;
        }
        .ayuda-campo {
            font-size: 12px;
            color: #64748b;
            line-height: 1.4;
        }
        .acciones-formulario { margin-top: 22px; display: flex; gap: 10px; flex-wrap: wrap; }
        .boton {
            display: inline-block; border: none; border-radius: 7px;
            padding: 10px 15px; font-size: 14px; font-weight: bold;
            text-decoration: none; cursor: pointer; text-align: center;
        }
        .boton-primario { background: #2563eb; color: white; }
        .boton-primario:hover { background: #1d4ed8; }
        .boton-editar { background: #e0ecff; color: #1d4ed8; }
        .boton-cancelar { background: #e5e7eb; color: #374151; }
        .boton-eliminar { background: #fee2e2; color: #b91c1c; }
        .mensaje { padding: 13px 16px; margin-bottom: 20px; border-radius: 8px; }
        .mensaje.exito { color: #166534; background: #dcfce7; border: 1px solid #bbf7d0; }
        .mensaje.error { color: #991b1b; background: #fee2e2; border: 1px solid #fecaca; }
        .tabla-contenedor { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { padding: 13px 12px; border-bottom: 1px solid #e5e7eb; text-align: left; white-space: nowrap; }
        th { background: #f8fafc; color: #475569; }
        tbody tr:hover { background: #f8fafc; }
        .acciones-tabla { display: flex; align-items: center; gap: 7px; }
        .form-eliminar { margin: 0; }
        .sin-datos { padding: 25px; text-align: center; color: #64748b; }
        .buscador-ordenes { margin-bottom: 20px; display: flex; flex-direction: column; align-items: flex-end; }
        .buscador-ordenes input {
            width: 100%; max-width: 400px; padding: 11px 12px;
            border: 1px solid #cbd5e1; border-radius: 7px; font-size: 14px;
        }
        .resultado-busqueda { margin-top: 8px; color: #64748b; font-size: 13px; text-align: right; width: 100%; max-width: 400px; }
        dialog {
            width: min(850px, calc(100% - 30px)); max-width: 850px; max-height: 90vh;
            padding: 25px; border: none; border-radius: 14px; background: white;
            color: #263238; box-shadow: 0 15px 45px rgba(0, 0, 0, .25); overflow-y: auto;
        }
        dialog::backdrop { background: rgba(15, 23, 42, .60); }
        .modal-cabecera { display: flex; align-items: center; justify-content: space-between; gap: 15px; margin-bottom: 22px; }
        .modal-cabecera h2 { margin: 0; }
        .cerrar-modal {
            display: inline-flex; align-items: center; justify-content: center;
            width: 36px; height: 36px; border: none; border-radius: 7px;
            background: #f1f5f9; color: #334155; font-size: 24px; cursor: pointer;
        }
        .ayuda-saldo { margin: 14px 0 0; color: #64748b; font-size: 13px; }
        @media (max-width: 800px) {
            body { padding: 15px; }
            .form-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .panel { padding: 18px; }
        }
        @media (max-width: 520px) {
            .form-grid { grid-template-columns: 1fr; }
            .encabezado-panel { align-items: flex-start; flex-direction: column; }
            dialog { padding: 18px; }
        }
    </style>
</head>
<body>
<div class="contenedor">
    <h1>Administración de órdenes de pedido</h1>
    <p class="subtitulo">Registra, consulta y administra las órdenes de pedido de los sprints.</p>

    <?php if ($mensaje !== ''): ?>
        <div class="mensaje <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
    <?php endif; ?>

    <section class="panel">
        <div class="encabezado-panel">
            <div>
                <h2>Órdenes de pedido registradas</h2>
                <p class="subtitulo-panel">Consulta y administra las órdenes de pedido.</p>
            </div>
            <button type="button" class="boton boton-primario" id="abrirModalNuevo">+ Nueva OP</button>
        </div>
    </section>

    <section class="panel">
        <div class="buscador-ordenes">
            <input type="text" id="buscarOrden" placeholder="Buscar por OP, contacto, equipo, estado o fecha..." autocomplete="off">
            <div class="resultado-busqueda" id="resultadoBusqueda">Mostrando <?= count($ordenesPedido) ?> órdenes de pedido.</div>
        </div>
        <div class="tabla-contenedor">
            <table>
                <thead>
                    <tr>
                        <th>OP</th>
                        <th>Cantidad de horas</th>
                        <th>Reservadas</th>
                        <th>Saldo</th>
                        <th>Contacto</th>
                        <th>Equipo</th>
                        <th>Fecha de inicio</th>
                        <th>Fecha fin</th>
                        <th>Estado</th>
                        <th>Observaciones</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (count($ordenesPedido) > 0): ?>
                    <?php foreach ($ordenesPedido as $orden): ?>
                        <tr>
                            <td><?= h($orden['OP']) ?></td>
                            <td><?= h(number_format((float)$orden['CantidadHoras'], 2, '.', ',')) ?></td>
                            <td><?= h(number_format((float)$orden['Reservadas'], 2, '.', ',')) ?></td>
                            <td><strong><?= h(number_format((float)$orden['Saldo'], 2, '.', ',')) ?></strong></td>
                            <td><?= h($orden['Contacto'] ?? '—') ?></td>
                            <td><?= h($orden['Equipo'] ?? '—') ?></td>
                            <td><?= h(fechaMostrar($orden['FechaInicio'])) ?></td>
                            <td><?= h(fechaMostrar($orden['FechaFin'])) ?></td>
                            <td><?= h($orden['Estado']) ?></td>
                            <td><?= h($orden['Observaciones'] ?? '—') ?></td>
                            <td>
                                <div class="acciones-tabla">
                                    <button type="button" class="boton boton-editar btn-abrir-edicion"
                                        data-op="<?= h($orden['OP']) ?>"
                                        data-cantidad="<?= h($orden['CantidadHoras']) ?>"
                                        data-reservadas="<?= h($orden['Reservadas']) ?>"
                                        data-contacto="<?= h($orden['Contacto']) ?>"
                                        data-equipo="<?= h($orden['Equipo']) ?>"
                                        data-inicio="<?= h($orden['FechaInicio'] ? substr((string)$orden['FechaInicio'], 0, 10) : '') ?>"
                                        data-fin="<?= h($orden['FechaFin'] ? substr((string)$orden['FechaFin'], 0, 10) : '') ?>"
                                        data-estado="<?= h($orden['Estado']) ?>"
                                        data-observaciones="<?= h($orden['Observaciones']) ?>">Editar</button>
                                    <form class="form-eliminar" method="POST" onsubmit="return confirm('¿Seguro que deseas eliminar esta orden de pedido?');">
                                        <input type="hidden" name="accion" value="eliminar">
                                        <input type="hidden" name="OP" value="<?= h($orden['OP']) ?>">
                                        <button type="submit" class="boton boton-eliminar">Eliminar</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="11" class="sin-datos">Todavía no hay órdenes de pedido registradas.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<!-- MODAL PARA REGISTRAR -->
<dialog id="modalNuevo">
    <div class="modal-cabecera">
        <h2>Registrar orden de pedido</h2>
        <button type="button" class="cerrar-modal" id="cerrarModalNuevo" aria-label="Cerrar modal">&times;</button>
    </div>
    <form method="POST">
        <input type="hidden" name="accion" value="guardar">
        <div class="form-grid">
            <div class="campo">
                <label for="NuevoOP">OP *</label>
                <input type="text" id="NuevoOP" name="OP" maxlength="10" required placeholder="Número de OP" value="<?= h($datosNuevo['OP'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="NuevoCantidadHoras">Cantidad de horas *</label>
                <input type="number" id="NuevoCantidadHoras" name="CantidadHoras" min="0" step="0.01" required value="<?= h($datosNuevo['CantidadHoras'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="NuevoReservadas">Reservadas *</label>
                <input type="number" id="NuevoReservadas" name="Reservadas" min="0" step="0.01" required value="<?= h($datosNuevo['Reservadas'] ?? '0') ?>">
            </div>

            <!-- SALDO AUTOMÁTICO -->
            <div class="campo">
                <label for="NuevoSaldo">Saldo disponible</label>
                <input type="number" id="NuevoSaldo" class="total" value="0.00" readonly>
                <small class="ayuda-campo">Cantidad de horas menos horas reservadas.</small>
            </div>

            <div class="campo">
                <label for="NuevoContacto">Contacto</label>
                <input type="text" id="NuevoContacto" name="Contacto" maxlength="100" value="<?= h($datosNuevo['Contacto'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="NuevoEquipo">Equipo</label>
                <input type="text" id="NuevoEquipo" name="Equipo" maxlength="100" value="<?= h($datosNuevo['Equipo'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="NuevoFechaInicio">Fecha de inicio</label>
                <input type="date" id="NuevoFechaInicio" name="FechaInicio" value="<?= h($datosNuevo['FechaInicio'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="NuevoFechaFin">Fecha fin</label>
                <input type="date" id="NuevoFechaFin" name="FechaFin" value="<?= h($datosNuevo['FechaFin'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="NuevoEstado">Estado *</label>
                <select id="NuevoEstado" name="Estado" required>
                    <?php foreach ($estados as $estado): ?>
                        <option value="<?= h($estado) ?>" <?= (($datosNuevo['Estado'] ?? 'Abierta') === $estado) ? 'selected' : '' ?>><?= h($estado) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="campo">
                <label for="NuevoObservaciones">Observaciones</label>
                <input type="text" id="NuevoObservaciones" name="Observaciones" maxlength="100" value="<?= h($datosNuevo['Observaciones'] ?? '') ?>">
            </div>
        </div>

        <div class="acciones-formulario">
            <button type="submit" class="boton boton-primario">Registrar OP</button>
            <button type="button" class="boton boton-cancelar" id="cancelarModalNuevo">Cancelar</button>
        </div>
    </form>
</dialog>

<!-- MODAL PARA EDITAR -->
<dialog id="modalEditar">
    <div class="modal-cabecera">
        <h2>Editar orden de pedido</h2>
        <button type="button" class="cerrar-modal" id="cerrarModal" aria-label="Cerrar modal">&times;</button>
    </div>
    <form method="POST">
        <input type="hidden" name="accion" value="actualizar">
        <input type="hidden" name="OPOriginal" id="EditarOPOriginal" value="<?= h($datosEditar['OPOriginal'] ?? '') ?>">
        <div class="form-grid">
            <div class="campo">
                <label for="EditarOP">OP *</label>
                <input type="text" id="EditarOP" name="OP" maxlength="10" required value="<?= h($datosEditar['OP'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="EditarCantidadHoras">Cantidad de horas *</label>
                <input type="number" id="EditarCantidadHoras" name="CantidadHoras" min="0" step="0.01" required value="<?= h($datosEditar['CantidadHoras'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="EditarReservadas">Reservadas *</label>
                <input type="number" id="EditarReservadas" name="Reservadas" min="0" step="0.01" required value="<?= h($datosEditar['Reservadas'] ?? '') ?>">
            </div>

            <!-- SALDO AUTOMÁTICO -->
            <div class="campo">
                <label for="EditarSaldo">Saldo disponible</label>
                <input type="number" id="EditarSaldo" class="total" value="0.00" readonly>
                <small class="ayuda-campo">Cantidad de horas menos horas reservadas.</small>
            </div>

            <div class="campo">
                <label for="EditarContacto">Contacto</label>
                <input type="text" id="EditarContacto" name="Contacto" maxlength="100" value="<?= h($datosEditar['Contacto'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="EditarEquipo">Equipo</label>
                <input type="text" id="EditarEquipo" name="Equipo" maxlength="100" value="<?= h($datosEditar['Equipo'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="EditarFechaInicio">Fecha de inicio</label>
                <input type="date" id="EditarFechaInicio" name="FechaInicio" value="<?= h($datosEditar['FechaInicio'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="EditarFechaFin">Fecha fin</label>
                <input type="date" id="EditarFechaFin" name="FechaFin" value="<?= h($datosEditar['FechaFin'] ?? '') ?>">
            </div>
            <div class="campo">
                <label for="EditarEstado">Estado *</label>
                <select id="EditarEstado" name="Estado" required>
                    <?php foreach ($estados as $estado): ?>
                        <option value="<?= h($estado) ?>" <?= (($datosEditar['Estado'] ?? 'Abierta') === $estado) ? 'selected' : '' ?>><?= h($estado) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="campo">
                <label for="EditarObservaciones">Observaciones</label>
                <input type="text" id="EditarObservaciones" name="Observaciones" maxlength="100" value="<?= h($datosEditar['Observaciones'] ?? '') ?>">
            </div>
        </div>

        <div class="acciones-formulario">
            <button type="submit" class="boton boton-primario">Guardar cambios</button>
            <button type="button" class="boton boton-cancelar" id="cancelarModal">Cancelar</button>
        </div>
    </form>
</dialog>

<script>
    /* =========================================
       CÁLCULO AUTOMÁTICO DEL SALDO
    ========================================= */

    function actualizarSaldoNuevo() {
        const cantidad = Number(document.getElementById('NuevoCantidadHoras').value || 0);
        const reservadas = Number(document.getElementById('NuevoReservadas').value || 0);

        const saldo = cantidad - reservadas;

        document.getElementById('NuevoSaldo').value = saldo.toFixed(2);
    }

    function actualizarSaldoEditar() {
        const cantidad = Number(document.getElementById('EditarCantidadHoras').value || 0);
        const reservadas = Number(document.getElementById('EditarReservadas').value || 0);

        const saldo = cantidad - reservadas;

        document.getElementById('EditarSaldo').value = saldo.toFixed(2);
    }

    // Actualizar al modificar los campos del nuevo registro.
    document.getElementById('NuevoCantidadHoras').addEventListener('input', actualizarSaldoNuevo);
    document.getElementById('NuevoReservadas').addEventListener('input', actualizarSaldoNuevo);

    // Actualizar al modificar los campos de edición.
    document.getElementById('EditarCantidadHoras').addEventListener('input', actualizarSaldoEditar);
    document.getElementById('EditarReservadas').addEventListener('input', actualizarSaldoEditar);

    // Calcular los saldos iniciales.
    actualizarSaldoNuevo();
    actualizarSaldoEditar();

    /* MODAL PARA REGISTRAR */
    const modalNuevo = document.getElementById('modalNuevo');
    document.getElementById('abrirModalNuevo').addEventListener('click', () => {
        actualizarSaldoNuevo();
        modalNuevo.showModal();
    });
    document.getElementById('cerrarModalNuevo').addEventListener('click', () => modalNuevo.close());
    document.getElementById('cancelarModalNuevo').addEventListener('click', () => modalNuevo.close());
    modalNuevo.addEventListener('click', event => {
        if (event.target === modalNuevo) modalNuevo.close();
    });

    /* MODAL PARA EDITAR */
    const modalEditar = document.getElementById('modalEditar');
    const campoEditar = {
        opOriginal: document.getElementById('EditarOPOriginal'),
        op: document.getElementById('EditarOP'),
        cantidad: document.getElementById('EditarCantidadHoras'),
        reservadas: document.getElementById('EditarReservadas'),
        contacto: document.getElementById('EditarContacto'),
        equipo: document.getElementById('EditarEquipo'),
        inicio: document.getElementById('EditarFechaInicio'),
        fin: document.getElementById('EditarFechaFin'),
        estado: document.getElementById('EditarEstado'),
        observaciones: document.getElementById('EditarObservaciones')
    };

    document.querySelectorAll('.btn-abrir-edicion').forEach(boton => {
        boton.addEventListener('click', () => {
            campoEditar.opOriginal.value = boton.dataset.op;
            campoEditar.op.value = boton.dataset.op;
            campoEditar.cantidad.value = boton.dataset.cantidad;
            campoEditar.reservadas.value = boton.dataset.reservadas;
            campoEditar.contacto.value = boton.dataset.contacto;
            campoEditar.equipo.value = boton.dataset.equipo;
            campoEditar.inicio.value = boton.dataset.inicio;
            campoEditar.fin.value = boton.dataset.fin;
            campoEditar.estado.value = boton.dataset.estado;
            campoEditar.observaciones.value = boton.dataset.observaciones;

            actualizarSaldoEditar();
            modalEditar.showModal();
        });
    });
    document.getElementById('cerrarModal').addEventListener('click', () => modalEditar.close());
    document.getElementById('cancelarModal').addEventListener('click', () => modalEditar.close());
    modalEditar.addEventListener('click', event => {
        if (event.target === modalEditar) modalEditar.close();
    });

    /* BUSCADOR DE ÓRDENES DE PEDIDO */
    const buscarOrden = document.getElementById('buscarOrden');
    const resultadoBusqueda = document.getElementById('resultadoBusqueda');
    buscarOrden.addEventListener('input', () => {
        const busqueda = buscarOrden.value.toLowerCase().trim();
        const filas = document.querySelectorAll('tbody tr');
        let encontrados = 0;
        let total = 0;
        filas.forEach(fila => {
            if (fila.querySelector('.sin-datos')) return;
            total++;
            const coincide = fila.textContent.toLowerCase().includes(busqueda);
            fila.style.display = coincide ? '' : 'none';
            if (coincide) encontrados++;
        });
        if (busqueda === '') {
            resultadoBusqueda.textContent = `Mostrando ${total} órdenes de pedido.`;
        } else if (encontrados === 0) {
            resultadoBusqueda.textContent = 'No se encontraron órdenes de pedido con esa búsqueda.';
        } else {
            resultadoBusqueda.textContent = `Se encontraron ${encontrados} de ${total} órdenes de pedido.`;
        }
    });

    /* REABRIR MODAL SI HUBO UN ERROR */
    <?php if ($abrirModalNuevoConError): ?>
        actualizarSaldoNuevo();
        modalNuevo.showModal();
    <?php endif; ?>

    <?php if ($abrirModalConError): ?>
        actualizarSaldoEditar();
        modalEditar.showModal();
    <?php endif; ?>
</script>
</body>
</html>