<?php
session_start();
require_once __DIR__ . '/conexion.php';

// Este archivo utiliza la conexión PDO existente en conexion.php mediante $conexion.
$error = '';
$mensaje = '';
$registroEditar = null;
$modoVista = isset($_GET['ver']);

function h($valor): string
{
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

function enteroNoNegativo($valor, string $campo): int
{
    if ($valor === '' || filter_var($valor, FILTER_VALIDATE_INT) === false || (int)$valor < 0) {
        throw new InvalidArgumentException("El campo {$campo} debe ser un número entero igual o mayor que cero.");
    }
    return (int)$valor;
}

try {
    // Procesar acciones desde esta misma página.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $accion = $_POST['accion'] ?? '';

        if ($accion === 'guardar' || $accion === 'editar') {
            $colaboradorId = filter_var($_POST['Colaborador_id'] ?? null, FILTER_VALIDATE_INT);
            $clienteC = filter_var($_POST['Cliente_c'] ?? null, FILTER_VALIDATE_INT);
            if (!$colaboradorId || !$clienteC) {
                throw new InvalidArgumentException('Selecciona un colaborador y un cliente válidos.');
            }

            $diasAcumulados = enteroNoNegativo($_POST['Dias_Acumulados'] ?? '', 'Días acumulados');
            $diasFinAnio = enteroNoNegativo($_POST['Dias_Fin_Año'] ?? '', 'Días al final del año');
            $diasRemanentes = $diasAcumulados - $diasFinAnio;
            $propuesta = trim($_POST['Propuesta'] ?? '');
            $observaciones = trim($_POST['Observaciones'] ?? '');

            if (mb_strlen($propuesta) > 150) {
                throw new InvalidArgumentException('La propuesta no puede superar los 150 caracteres.');
            }
            if (mb_strlen($observaciones) > 200) {
                throw new InvalidArgumentException('Las observaciones no pueden superar los 200 caracteres.');
            }

            // Verificar que el colaborador y el cliente seleccionados existan.
            $stmtPersona = $conexion->prepare(
                'SELECT COUNT(*) FROM dbo.Datos_Personales WHERE id_Persona = :id'
            );
            $stmtPersona->execute([':id' => $colaboradorId]);
            if ((int)$stmtPersona->fetchColumn() === 0) {
                throw new InvalidArgumentException('El colaborador seleccionado no existe.');
            }

            $stmtCliente = $conexion->prepare(
                'SELECT COUNT(*) FROM dbo.Item
                 WHERE cod_service = 10
                   AND cod_category = 5
                   AND cod_item = :id
                   AND item_is_active = 1'
            );
            $stmtCliente->execute([':id' => $clienteC]);
            if ((int)$stmtCliente->fetchColumn() === 0) {
                throw new InvalidArgumentException('El cliente seleccionado no existe o está inactivo.');
            }

            if ($accion === 'guardar') {
                $sql = 'INSERT INTO dbo.Vacaciones
                    (Colaborador_id, Cliente_a, Cliente_b, Cliente_c, Dias_Acumulados, Dias_Fin_Año, Propuesta, Dias_Remantes, Observaciones)
                    VALUES (:colaborador, 10, 5, :cliente, :acumulados, :fin_anio, :propuesta, :remanentes, :observaciones)';
                $stmt = $conexion->prepare($sql);
                $stmt->execute([
                    ':colaborador' => $colaboradorId,
                    ':cliente' => $clienteC,
                    ':acumulados' => $diasAcumulados,
                    ':fin_anio' => $diasFinAnio,
                    ':propuesta' => $propuesta !== '' ? $propuesta : null,
                    ':remanentes' => $diasRemanentes,
                    ':observaciones' => $observaciones !== '' ? $observaciones : null,
                ]);
                header('Location: vacaciones.php?guardado=1');
                exit;
            }

            // Colaborador_id identifica el registro: se contempla un registro por colaborador.
            $sql = 'UPDATE dbo.Vacaciones SET
                        Cliente_a = 10,
                        Cliente_b = 5,
                        Cliente_c = :cliente,
                        Dias_Acumulados = :acumulados,
                        Dias_Fin_Año = :fin_anio,
                        Propuesta = :propuesta,
                        Dias_Remantes = :remanentes,
                        Observaciones = :observaciones
                    WHERE Colaborador_id = :colaborador';
            $stmt = $conexion->prepare($sql);
            $stmt->execute([
                ':cliente' => $clienteC,
                ':acumulados' => $diasAcumulados,
                ':fin_anio' => $diasFinAnio,
                ':propuesta' => $propuesta !== '' ? $propuesta : null,
                ':remanentes' => $diasRemanentes,
                ':observaciones' => $observaciones !== '' ? $observaciones : null,
                ':colaborador' => $colaboradorId,
            ]);
            header('Location: vacaciones.php?actualizado=1');
            exit;
        }

        if ($accion === 'eliminar') {
            $colaboradorId = filter_var($_POST['Colaborador_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$colaboradorId) {
                throw new InvalidArgumentException('No se indicó un colaborador válido para eliminar.');
            }
            $stmt = $conexion->prepare('DELETE FROM dbo.Vacaciones WHERE Colaborador_id = :id');
            $stmt->execute([':id' => $colaboradorId]);
            header('Location: vacaciones.php?eliminado=1');
            exit;
        }
    }

    if (isset($_GET['editar']) || isset($_GET['ver'])) {
        $idEditar = filter_var($_GET['editar'] ?? $_GET['ver'], FILTER_VALIDATE_INT);
        if ($idEditar) {
            $stmt = $conexion->prepare(
                'SELECT v.*, dp.Nombre AS ColaboradorNombre, dp.Identificacion,
                        i.item_name AS ClienteNombre
                 FROM dbo.Vacaciones v
                 INNER JOIN dbo.Datos_Personales dp
                    ON dp.id_Persona = v.Colaborador_id
                 LEFT JOIN dbo.Item i
                    ON i.cod_service = v.Cliente_a
                   AND i.cod_category = v.Cliente_b
                   AND i.cod_item = v.Cliente_c
                 WHERE v.Colaborador_id = :id'
            );
            $stmt->execute([':id' => $idEditar]);
            $registroEditar = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }

    $colaboradores = $conexion->query(
        'SELECT id_Persona, Identificacion, Nombre
         FROM dbo.Datos_Personales
         ORDER BY Nombre'
    )->fetchAll(PDO::FETCH_ASSOC);
    $clientes = $conexion->query(
        'SELECT cod_item, item_name
         FROM dbo.Item
         WHERE cod_service = 10
           AND cod_category = 5
           AND item_is_active = 1
         ORDER BY item_name'
    )->fetchAll(PDO::FETCH_ASSOC);

    $sqlLista = "SELECT v.Colaborador_id, dp.Nombre AS Colaborador, dp.Identificacion,
                        i.item_name AS Cliente, v.Dias_Acumulados, v.[Dias_Fin_Año],
                        v.Propuesta, v.Dias_Remantes, v.Observaciones
                 FROM dbo.Vacaciones v
                 INNER JOIN dbo.Datos_Personales dp ON dp.id_Persona = v.Colaborador_id
                 LEFT JOIN dbo.Item i ON i.cod_service = v.Cliente_a
                    AND i.cod_category = v.Cliente_b AND i.cod_item = v.Cliente_c
                 ORDER BY dp.Nombre";
    $registros = $conexion->query($sqlLista)->fetchAll(PDO::FETCH_ASSOC);
} catch (InvalidArgumentException $e) {
    $error = $e->getMessage();
    $colaboradores = $colaboradores ?? [];
    $clientes = $clientes ?? [];
    $registros = $registros ?? [];
} catch (PDOException $e) {
    $error = 'No se pudo procesar la operación. Verifica que exista dbo.Vacaciones y que conexion.php conecte correctamente a NovaComp.';
    $colaboradores = $colaboradores ?? [];
    $clientes = $clientes ?? [];
    $registros = $registros ?? [];
}

if (isset($_GET['guardado'])) {
    $mensaje = 'El registro de vacaciones se guardó correctamente.';
}
if (isset($_GET['actualizado'])) {
    $mensaje = 'El registro de vacaciones se actualizó correctamente.';
}
if (isset($_GET['eliminado'])) {
    $mensaje = 'El registro de vacaciones se eliminó correctamente.';
}

$valor = static function (string $campo, $predeterminado = '') use ($registroEditar) {
    return $registroEditar[$campo] ?? $predeterminado;
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Control de vacaciones | NovaComp</title>
<style>
*{box-sizing:border-box}body{margin:0;padding:28px;background:#f3f6fb;color:#243047;font-family:Arial,sans-serif}.contenedor{max-width:1450px;margin:auto}.cabecera{display:flex;justify-content:space-between;align-items:center;gap:20px;background:linear-gradient(135deg,#172b4d,#24558a);color:#fff;padding:28px 30px;border-radius:17px;margin-bottom:22px;box-shadow:0 10px 28px #172b4d20}.cabecera h1{margin:0 0 8px;font-size:28px}.cabecera p{margin:0;color:#d8e2f0;font-size:14px}.cabecera-icono{font-size:42px;opacity:.9}.panel{background:#fff;border:1px solid #e7edf5;border-radius:15px;padding:23px;margin-bottom:22px;box-shadow:0 6px 22px #172b4d0a}.panel-cabeza{display:flex;justify-content:space-between;align-items:center;gap:15px;flex-wrap:wrap;margin-bottom:17px}.panel h2{margin:0;font-size:19px}.subtitulo{color:#718096;font-size:13px;margin:6px 0 0}.btn{border:0;border-radius:9px;padding:10px 15px;font-weight:700;font-size:13px;text-decoration:none;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:7px;transition:transform .15s,box-shadow .15s}.btn:hover{transform:translateY(-1px);box-shadow:0 4px 10px #172b4d12}.btn-primario{background:#24558a;color:white}.btn-secundario{background:#e8edf4;color:#243047}.btn-ver{background:#edf7f5;color:#14695d}.btn-editar{background:#e6f0ff;color:#174c8a}.btn-eliminar{background:#fee9e7;color:#a12b23}.mensajes{padding:13px 15px;border-radius:9px;margin-bottom:17px;font-size:14px}.exito{background:#e8f7ee;color:#17663a;border:1px solid #c7ebd4}.error{background:#fff0ef;color:#a12b23;border:1px solid #ffd7d2}.resumen{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:15px;margin-bottom:22px}.tarjeta-resumen{background:#fff;border:1px solid #e7edf5;border-radius:13px;padding:17px 19px;box-shadow:0 5px 18px #172b4d08}.tarjeta-resumen span{display:block;font-size:12px;color:#718096;margin-bottom:7px}.tarjeta-resumen strong{font-size:23px;color:#24558a}.tabla-wrap{overflow-x:auto;border:1px solid #e8edf4;border-radius:10px}table{width:100%;border-collapse:collapse;min-width:1050px}th,td{padding:13px 14px;text-align:left;border-bottom:1px solid #e8edf4;font-size:13px;vertical-align:middle}th{background:#f7f9fc;color:#526178;font-size:11px;text-transform:uppercase;letter-spacing:.45px;white-space:nowrap}tbody tr:last-child td{border-bottom:0}tbody tr:hover{background:#fafcff}.nombre{font-weight:700;color:#263a57}.identificacion{color:#718096;font-size:12px;margin-top:4px}.dias{display:inline-flex;align-items:center;justify-content:center;min-width:38px;padding:6px 9px;background:#eef4fb;border-radius:8px;color:#24558a;font-weight:700}.dias-remanentes{background:#e8f7ee;color:#17663a}.acciones-tabla{display:flex;align-items:center;gap:6px;flex-wrap:nowrap;white-space:nowrap}.acciones-tabla .btn{padding:8px 10px;font-size:12px;white-space:nowrap;flex:0 0 auto}.acciones-tabla form{margin:0;display:inline-flex;flex:0 0 auto}.busqueda-vacaciones{display:flex;align-items:center;gap:10px;margin:0 0 16px}.busqueda-vacaciones label{font-size:13px;font-weight:700;color:#42516a;white-space:nowrap}.busqueda-vacaciones input{width:100%;max-width:460px;border:1px solid #cbd5e1;border-radius:9px;padding:11px 13px;font:inherit;font-size:14px;background:#fff;color:#243047}.busqueda-vacaciones input:focus{outline:0;border-color:#3975b9;box-shadow:0 0 0 3px #3975b91c}.resultado-busqueda{font-size:12px;color:#718096;margin-left:auto;white-space:nowrap}.sin-registros{text-align:center;color:#718096;padding:38px}.modal-fondo{position:fixed;inset:0;background:rgba(15,28,48,.58);display:none;align-items:center;justify-content:center;padding:20px;z-index:1000;backdrop-filter:blur(3px)}.modal-fondo.abierto{display:flex}.modal{width:min(760px,100%);max-height:92vh;overflow:auto;background:#fff;border-radius:16px;box-shadow:0 24px 70px #0b193b45;animation:aparecer .18s ease-out}.modal-encabezado{display:flex;justify-content:space-between;align-items:center;gap:18px;padding:20px 24px;border-top:5px solid #24558a;border-bottom:1px solid #e8edf4;position:sticky;top:0;background:#fff;z-index:2}.modal-encabezado h2{margin:0 0 5px;font-size:20px}.modal-encabezado p{margin:0;color:#718096;font-size:13px}.cerrar{border:0;background:#edf1f7;color:#243047;border-radius:10px;width:37px;height:37px;font-size:23px;cursor:pointer;flex-shrink:0}.cerrar:hover{background:#dce3ed}.modal-cuerpo{padding:23px 24px 8px}.seccion-formulario{margin-bottom:17px;padding:17px;background:#fbfcfe;border:1px solid #e6ebf2;border-radius:12px}.seccion-formulario h3{font-size:13px;margin:0 0 15px;padding-bottom:10px;border-bottom:1px solid #e1e7f0;color:#24558a}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 22px}.campo{min-width:0}.campo-completo{grid-column:1/-1}.campo label{display:block;margin-bottom:7px;font-size:12px;font-weight:700;color:#42516a}.campo input,.campo select,.campo textarea{display:block;width:100%;min-width:0;border:1px solid #cbd5e1;border-radius:8px;padding:10px 11px;font:inherit;font-size:14px;background:#fff;color:#243047}.campo textarea{resize:vertical;min-height:78px}.campo input:focus,.campo select:focus,.campo textarea:focus{outline:0;border-color:#3975b9;box-shadow:0 0 0 3px #3975b91c}.campo input:disabled,.campo select:disabled,.campo textarea:disabled,.solo-lectura{background:#f1f5f9!important;color:#526178;cursor:default}.subtexto{font-size:11px;color:#718096;margin-top:6px}.modal-pie{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;padding:17px 24px 22px;border-top:1px solid #e8edf4;background:#fff}.calculado{background:#eef4fb!important;color:#24558a!important;font-weight:700}@keyframes aparecer{from{opacity:0;transform:translateY(8px) scale(.99)}to{opacity:1;transform:translateY(0) scale(1)}}body.modal-abierto{overflow:hidden}@media(max-width:850px){body{padding:15px}.cabecera{padding:22px}.resumen{grid-template-columns:1fr 1fr}}@media(max-width:560px){.cabecera{align-items:flex-start}.cabecera h1{font-size:23px}.cabecera-icono{display:none}.resumen{grid-template-columns:1fr 1fr;gap:10px}.tarjeta-resumen{padding:14px}.tarjeta-resumen strong{font-size:20px}.panel{padding:16px}.form-grid{grid-template-columns:1fr}.campo-completo{grid-column:auto}.modal-fondo{padding:9px}.modal{max-height:96vh}.modal-encabezado,.modal-cuerpo{padding-left:16px;padding-right:16px}.modal-pie{padding:14px 16px}.modal-pie .btn{flex:1}}
</style></head><body>
    <div class="contenedor">
        <header class="cabecera">
            <div>
                <h1>Control de vacaciones</h1>
                <p>Administra los días acumulados, propuestas y saldos por colaborador.</p>
            </div>
            <div class="cabecera-icono" aria-hidden="true">▦</div>
        </header>

        <?php if ($mensaje): ?>
            <div class="mensajes exito">✓ <?= h($mensaje) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="mensajes error">⚠ <?= h($error) ?></div>
        <?php endif; ?>

        <section class="panel">
            <div class="panel-cabeza">
                <div>
                    <h2>Registros de vacaciones</h2>
                    <p class="subtitulo">Consulta, revisa o actualiza la información registrada.</p>
                </div>
                <button class="btn btn-primario" type="button" id="abrirNuevo">
                    ＋ Nuevo registro
                </button>
            </div>

            <div class="busqueda-vacaciones">
                <label for="buscarVacaciones">Buscar vacaciones</label>
                <input
                    type="search"
                    id="buscarVacaciones"
                    placeholder="Buscar por colaborador, identificación, cliente o propuesta..."
                >
                <span class="resultado-busqueda" id="resultadoBusqueda"></span>
            </div>

            <div class="tabla-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Colaborador</th>
                            <th>Cliente</th>
                            <th>Días acumulados</th>
                            <th>Días fin de año</th>
                            <th>Propuesta</th>
                            <th>Días remanentes</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$registros): ?>
                            <tr>
                                <td colspan="7" class="sin-registros">
                                    Todavía no hay registros de vacaciones. Pulsa
                                    <strong>Nuevo registro</strong> para agregar el primero.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($registros as $r): ?>
                                <tr>
                                    <td>
                                        <div class="nombre"><?= h($r['Colaborador']) ?></div>
                                        <div class="identificacion">
                                            ID: <?= h($r['Identificacion']) ?>
                                        </div>
                                    </td>
                                    <td><?= h($r['Cliente'] ?? 'Sin cliente') ?></td>
                                    <td>
                                        <span class="dias">
                                            <?= h($r['Dias_Acumulados']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="dias">
                                            <?= h($r['Dias_Fin_Año']) ?>
                                        </span>
                                    </td>
                                    <td><?= h($r['Propuesta'] ?: '—') ?></td>
                                    <td>
                                        <span class="dias dias-remanentes">
                                            <?= h($r['Dias_Remantes']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="acciones-tabla">
                                            <a
                                                class="btn btn-ver"
                                                href="vacaciones.php?ver=<?= h($r['Colaborador_id']) ?>"
                                            >Ver</a>
                                            <a
                                                class="btn btn-editar"
                                                href="vacaciones.php?editar=<?= h($r['Colaborador_id']) ?>"
                                            >Editar</a>
                                            <form
                                                method="post"
                                                action="vacaciones.php"
                                                onsubmit="return confirm('¿Seguro que deseas eliminar el registro de vacaciones de <?= h($r['Colaborador']) ?>?');"
                                            >
                                                <input type="hidden" name="accion" value="eliminar">
                                                <input
                                                    type="hidden"
                                                    name="Colaborador_id"
                                                    value="<?= h($r['Colaborador_id']) ?>"
                                                >
                                                <button class="btn btn-eliminar" type="submit">
                                                    Eliminar
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <div class="modal-fondo" id="modalVacaciones" aria-hidden="true">
        <section
            class="modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tituloModal"
        >
            <div class="modal-encabezado">
                <div>
                    <h2 id="tituloModal">
                        <?= $modoVista
                            ? 'Detalle de vacaciones'
                            : ($registroEditar ? 'Editar vacaciones' : 'Nuevo registro de vacaciones') ?>
                    </h2>
                    <p>
                        <?= $modoVista
                            ? 'Consulta los datos de este registro.'
                            : 'Completa los campos para mantener la información actualizada.' ?>
                    </p>
                </div>
                <button
                    type="button"
                    class="cerrar"
                    id="cerrarModal"
                    aria-label="Cerrar"
                >×</button>
            </div>

            <?php if ($modoVista && $registroEditar): ?>
                <div class="modal-cuerpo">
                    <div class="seccion-formulario">
                        <h3>Información del colaborador</h3>
                        <div class="form-grid">
                            <div class="campo">
                                <label>Colaborador</label>
                                <input
                                    class="solo-lectura"
                                    readonly
                                    value="<?= h($registroEditar['ColaboradorNombre'] ?? '') ?>"
                                >
                            </div>
                            <div class="campo">
                                <label>Identificación</label>
                                <input
                                    class="solo-lectura"
                                    readonly
                                    value="<?= h($registroEditar['Identificacion'] ?? '') ?>"
                                >
                            </div>
                            <div class="campo campo-completo">
                                <label>Cliente</label>
                                <input
                                    class="solo-lectura"
                                    readonly
                                    value="<?= h($registroEditar['ClienteNombre'] ?? 'Sin cliente') ?>"
                                >
                            </div>
                        </div>
                    </div>

                    <div class="seccion-formulario">
                        <h3>Detalle de vacaciones</h3>
                        <div class="form-grid">
                            <div class="campo">
                                <label>Días acumulados</label>
                                <input
                                    class="solo-lectura"
                                    readonly
                                    value="<?= h($registroEditar['Dias_Acumulados']) ?>"
                                >
                            </div>
                            <div class="campo">
                                <label>Días al final del año</label>
                                <input
                                    class="solo-lectura"
                                    readonly
                                    value="<?= h($registroEditar['Dias_Fin_Año']) ?>"
                                >
                            </div>
                            <div class="campo">
                                <label>Días remanentes</label>
                                <input
                                    class="calculado"
                                    readonly
                                    value="<?= h($registroEditar['Dias_Remantes']) ?>"
                                >
                            </div>
                            <div class="campo campo-completo">
                                <label>Propuesta</label>
                                <input
                                    class="solo-lectura"
                                    readonly
                                    value="<?= h($registroEditar['Propuesta'] ?? '') ?>"
                                >
                            </div>
                            <div class="campo campo-completo">
                                <label>Observaciones</label>
                                <textarea class="solo-lectura" readonly><?= h($registroEditar['Observaciones'] ?? '') ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-pie">
                    <button class="btn btn-secundario" type="button" id="cerrarVista">
                        Cerrar
                    </button>
                    <a
                        class="btn btn-editar"
                        href="vacaciones.php?editar=<?= h($registroEditar['Colaborador_id']) ?>"
                    >Editar registro</a>
                </div>
            <?php else: ?>
                <form method="post" action="vacaciones.php" id="formVacaciones">
                    <input
                        type="hidden"
                        name="accion"
                        value="<?= $registroEditar ? 'editar' : 'guardar' ?>"
                    >
                    <div class="modal-cuerpo">
                        <div class="seccion-formulario">
                            <h3>Información del colaborador</h3>
                            <div class="form-grid">
                                <div class="campo campo-completo">
                                    <label for="Colaborador_busqueda">Buscar colaborador</label>
                                    <input
                                        type="text"
                                        id="Colaborador_busqueda"
                                        list="listaColaboradores"
                                        autocomplete="off"
                                        placeholder="Escribe el nombre o la identificación..."
                                        value="<?= $registroEditar
                                            ? h(($registroEditar['ColaboradorNombre'] ?? '') . ' — ' . ($registroEditar['Identificacion'] ?? ''))
                                            : '' ?>"
                                        <?= $registroEditar ? 'readonly class="solo-lectura"' : '' ?>
                                        required
                                    >
                                    <datalist id="listaColaboradores">
                                        <?php foreach ($colaboradores as $p): ?>
                                            <option
                                                value="<?= h($p['Nombre'] . ' — ' . $p['Identificacion']) ?>"
                                                data-id="<?= h($p['id_Persona']) ?>"
                                            ></option>
                                        <?php endforeach; ?>
                                    </datalist>
                                    <input
                                        type="hidden"
                                        name="Colaborador_id"
                                        id="Colaborador_id"
                                        value="<?= $registroEditar ? h($registroEditar['Colaborador_id']) : '' ?>"
                                    >
                                    <div class="subtexto">
                                        Puedes escribir para filtrar y luego elegir una coincidencia de la lista.
                                    </div>
                                </div>

                                <div class="campo campo-completo">
                                    <label for="Cliente_busqueda">Buscar cliente</label>
                                    <input
                                        type="text"
                                        id="Cliente_busqueda"
                                        list="listaClientes"
                                        autocomplete="off"
                                        placeholder="Escribe el nombre del cliente..."
                                        value="<?= $registroEditar
                                            ? h($registroEditar['ClienteNombre'] ?? '')
                                            : '' ?>"
                                        required
                                    >
                                    <datalist id="listaClientes">
                                        <?php foreach ($clientes as $c): ?>
                                            <option
                                                value="<?= h($c['item_name']) ?>"
                                                data-id="<?= h($c['cod_item']) ?>"
                                            ></option>
                                        <?php endforeach; ?>
                                        
                                    </datalist>
                                    <input
                                        type="hidden"
                                        name="Cliente_c"
                                        id="Cliente_c"
                                        value="<?= $registroEditar ? h($registroEditar['Cliente_c']) : '' ?>"
                                    >
                                    <div class="subtexto">
                                        Empieza a escribir el nombre del cliente para encontrarlo más rápido.
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="seccion-formulario">
                            <h3>Detalle de vacaciones</h3>
                            <div class="form-grid">
                                <div class="campo">
                                    <label for="Dias_Acumulados">Días acumulados</label>
                                    <input
                                        type="number"
                                        min="0"
                                        step="1"
                                        name="Dias_Acumulados"
                                        id="Dias_Acumulados"
                                        value="<?= h($valor('Dias_Acumulados')) ?>"
                                        required
                                    >
                                </div>
                                <div class="campo">
                                    <label for="Dias_Fin_Año">Días al final del año</label>
                                    <input
                                        type="number"
                                        min="0"
                                        step="1"
                                        name="Dias_Fin_Año"
                                        id="Dias_Fin_Año"
                                        value="<?= h($valor('Dias_Fin_Año')) ?>"
                                        required
                                    >
                                </div>
                                <div class="campo">
                                    <label for="Dias_Remantes">Días remanentes (automático)</label>
                                    <input
                                        class="calculado"
                                        type="number"
                                        id="Dias_Remantes"
                                        value="<?= h($valor('Dias_Remantes')) ?>"
                                        readonly
                                    >
                                    <div class="subtexto">
                                        Acumulados menos días al final del año.
                                    </div>
                                </div>
                                <div class="campo campo-completo">
                                    <label for="Propuesta">Propuesta</label>
                                    <input
                                        type="text"
                                        maxlength="150"
                                        name="Propuesta"
                                        id="Propuesta"
                                        value="<?= h($valor('Propuesta')) ?>"
                                        placeholder="Propuesta de vacaciones"
                                    >
                                </div>
                                <div class="campo campo-completo">
                                    <label for="Observaciones">Observaciones</label>
                                    <textarea
                                        name="Observaciones"
                                        id="Observaciones"
                                        maxlength="200"
                                        placeholder="Observaciones opcionales"
                                    ><?= h($valor('Observaciones')) ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-pie">
                        <button type="button" class="btn btn-secundario" id="cancelarModal">
                            Cancelar
                        </button>
                        <button type="submit" class="btn btn-primario">
                            <?= $registroEditar ? 'Guardar cambios' : 'Guardar registro' ?>
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    </div>
<script>
    const modal = document.getElementById('modalVacaciones');

    function abrirModal() {
        if (!modal) return;

        modal.classList.add('abierto');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-abierto');

        const first = modal.querySelector('select:not(:disabled), input:not([readonly])');
        if (first) first.focus();
    }

    function cerrarModal() {
        if (!modal) return;

        modal.classList.remove('abierto');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-abierto');
    }

    document.getElementById('abrirNuevo')?.addEventListener('click', abrirModal);
    document.getElementById('cerrarModal')?.addEventListener('click', () => {
        cerrarModal();
        if (<?= $registroEditar || $modoVista ? 'true' : 'false' ?>) {
            window.location.href = 'vacaciones.php';
        }
    });
    document.getElementById('cancelarModal')?.addEventListener('click', cerrarModal);
    document.getElementById('cerrarVista')?.addEventListener('click', () => {
        window.location.href = 'vacaciones.php';
    });
    modal?.addEventListener('click', (event) => {
        if (event.target === modal) {
            cerrarModal();
            if (<?= $registroEditar || $modoVista ? 'true' : 'false' ?>) {
                window.location.href = 'vacaciones.php';
            }
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && modal?.classList.contains('abierto')) {
            cerrarModal();
            if (<?= $registroEditar || $modoVista ? 'true' : 'false' ?>) {
                window.location.href = 'vacaciones.php';
            }
        }
    });

    const buscarVacaciones = document.getElementById('buscarVacaciones');
    const resultadoBusqueda = document.getElementById('resultadoBusqueda');

    function filtrarVacaciones() {
        if (!buscarVacaciones) return;

        const termino = buscarVacaciones.value.trim().toLocaleLowerCase('es');
        const filas = Array.from(document.querySelectorAll('.tabla-wrap tbody tr'))
            .filter((fila) => !fila.querySelector('.sin-registros'));
        let visibles = 0;

        filas.forEach((fila) => {
            const coincide = fila.textContent.toLocaleLowerCase('es').includes(termino);
            fila.style.display = coincide ? '' : 'none';
            if (coincide) visibles++;
        });

        if (resultadoBusqueda) {
            resultadoBusqueda.textContent = termino ? `${visibles} resultado(s)` : '';
        }
    }

    buscarVacaciones?.addEventListener('input', filtrarVacaciones);

    function vincularBuscador(inputId, listId, hiddenId) {
        const input = document.getElementById(inputId);
        const list = document.getElementById(listId);
        const hidden = document.getElementById(hiddenId);
        if (!input || !list || !hidden) return;

        function sincronizar() {
            const texto = input.value.trim().toLocaleLowerCase('es');
            let coincidencia = null;

            if (texto) {
                coincidencia = Array.from(list.options)
                    .find((opcion) => opcion.value.trim().toLocaleLowerCase('es') === texto) || null;
            }

            hidden.value = coincidencia ? (coincidencia.dataset.id || '') : '';
            input.setCustomValidity(
                texto && !coincidencia
                    ? 'Selecciona una opción válida de la lista de sugerencias.'
                    : ''
            );
        }

        input.addEventListener('input', sincronizar);
        input.addEventListener('change', sincronizar);
        input.addEventListener('blur', sincronizar);
        if (input.value.trim()) sincronizar();
    }

    vincularBuscador('Colaborador_busqueda', 'listaColaboradores', 'Colaborador_id');
    vincularBuscador('Cliente_busqueda', 'listaClientes', 'Cliente_c');

    const acumulados = document.getElementById('Dias_Acumulados');
    const finAnio = document.getElementById('Dias_Fin_Año');
    const remanentes = document.getElementById('Dias_Remantes');

    function calcularRemanentes() {
        if (!remanentes) return;

        const acumulado = parseInt(acumulados?.value || '0', 10);
        const finDeAnio = parseInt(finAnio?.value || '0', 10);
        remanentes.value = (Number.isFinite(acumulado) ? acumulado : 0)
            - (Number.isFinite(finDeAnio) ? finDeAnio : 0);
    }

    acumulados?.addEventListener('input', calcularRemanentes);
    finAnio?.addEventListener('input', calcularRemanentes);
    calcularRemanentes();

    <?php if ($registroEditar || $modoVista): ?>
        abrirModal();
    <?php endif; ?>
</script>
</body>
</html>