<?php
// Usar siempre la fecha y hora local de Costa Rica para vencimientos y alertas.
date_default_timezone_set('America/Costa_Rica');

require_once 'conexion.php';

/* =========================================================
   GUARDAR CONTRATO
   ========================================================= */

$mensaje = "";
$error = "";
$personasAbiertas = isset($_GET["persona_guardada"]) || isset($_GET["persona_editada"]) || isset($_GET["persona_eliminada"]) || isset($_GET["persona_error"]) || isset($_GET["personas"]);

/* =========================================================
   HISTORIAL DE NOTIFICACIONES FUERA DE SQL SERVER
   Se guardan las alertas y su estado de lectura en un JSON
   privado; no se modifica ninguna tabla de la base de datos.
   ========================================================= */
$raizWeb = !empty($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], "\\/") : '';
$directorioPrivadoAlertas = $raizWeb !== ''
    ? dirname($raizWeb) . DIRECTORY_SEPARATOR . 'contratos_alertas'
    : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'contratos_alertas';
$archivoPrivadoAlertas = $directorioPrivadoAlertas . DIRECTORY_SEPARATOR . 'datos_alertas.json';
$rutaConfiguracionCorreo = __DIR__ . DIRECTORY_SEPARATOR . 'gmail_config.php';
$rutaLogCorreo = $directorioPrivadoAlertas . DIRECTORY_SEPARATOR . 'correo_gmail.log';
$rutaAutoloadMailer = __DIR__ . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
$configuracionCorreoAlertas = cargarConfiguracionCorreoAlertas($rutaConfiguracionCorreo);
$correoGmailConfigurado = correoAlertasEstaConfigurado($configuracionCorreoAlertas, $rutaAutoloadMailer);

function cargarDatosAlertasArchivo($ruta) {
    $datosPorDefecto = ['notificaciones' => []];
    if (!is_file($ruta)) return $datosPorDefecto;

    $contenido = @file_get_contents($ruta);
    if ($contenido === false || trim($contenido) === '') return $datosPorDefecto;

    $datos = json_decode($contenido, true);
    if (!is_array($datos)) return $datosPorDefecto;
    if (!isset($datos['notificaciones']) || !is_array($datos['notificaciones'])) $datos['notificaciones'] = [];
    return $datos;
}

function guardarDatosAlertasArchivo($ruta, $datos) {
    $directorio = dirname($ruta);
    if (!is_dir($directorio) && !@mkdir($directorio, 0775, true) && !is_dir($directorio)) {
        return false;
    }
    $json = json_encode($datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    return @file_put_contents($ruta, $json, LOCK_EX) !== false;
}


/* =========================================================
   ENVÍO DE ALERTAS POR GMAIL
   Configuración privada protegida: gmail_config.php en la misma carpeta que contratos.php
   PHPMailer se instala desde Composer dentro de la carpeta del proyecto.
   ========================================================= */
function cargarConfiguracionCorreoAlertas($ruta) {
    if (!is_file($ruta)) return null;
    $configuracion = @include $ruta;
    if (!is_array($configuracion)) return null;
    return $configuracion;
}

function correoAlertasEstaConfigurado($configuracion, $rutaAutoload) {
    if (!is_array($configuracion) || empty($configuracion['habilitado'])) return false;
    $usuario = trim((string)($configuracion['usuario'] ?? ''));
    $destinatario = trim((string)($configuracion['destinatario'] ?? ''));
    $contrasena = preg_replace('/\s+/', '', (string)($configuracion['contrasena_aplicacion'] ?? ''));
    if ($usuario !== 'contratosp2026@gmail.com' || $destinatario !== 'contratosp2026@gmail.com') return false;
    if ($contrasena === '' || stripos($contrasena, 'PEGA_AQUI') !== false || stripos($contrasena, 'REEMPLAZAR') !== false) return false;
    return is_file($rutaAutoload);
}

function registrarErrorCorreoAlertas($rutaLog, $mensaje) {
    $linea = '[' . date('Y-m-d H:i:s') . '] ' . preg_replace('/[\r\n]+/', ' ', (string)$mensaje) . PHP_EOL;
    @file_put_contents($rutaLog, $linea, FILE_APPEND | LOCK_EX);
}

function enviarCorreoAlertaGmail($aviso, $configuracion, $rutaAutoload, $rutaLog, &$errorEnvio = null) {
    $errorEnvio = null;
    if (!is_array($configuracion)) {
        $errorEnvio = 'No existe el archivo de configuración privada de Gmail.';
        registrarErrorCorreoAlertas($rutaLog, $errorEnvio);
        return false;
    }
    if (!correoAlertasEstaConfigurado($configuracion, $rutaAutoload)) {
        $errorEnvio = 'Gmail no está habilitado, falta la contraseña de aplicación o no está instalado PHPMailer.';
        return false;
    }

    require_once $rutaAutoload;
    if (!class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
        $errorEnvio = 'No se encontró la clase PHPMailer después de cargar Composer.';
        registrarErrorCorreoAlertas($rutaLog, $errorEnvio);
        return false;
    }

    try {
        $correo = new \PHPMailer\PHPMailer\PHPMailer(true);
        $correo->isSMTP();
        $correo->Host = 'smtp.gmail.com';
        $correo->SMTPAuth = true;
        $correo->Username = 'contratosp2026@gmail.com';
        $correo->Password = preg_replace('/\s+/', '', (string)$configuracion['contrasena_aplicacion']);
        $correo->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $correo->Port = 587;
        $correo->CharSet = 'UTF-8';
        $correo->Timeout = 20;
        $correo->SMTPDebug = 0;
        $correo->setFrom('contratosp2026@gmail.com', 'Gestión de Contratos');
        $correo->addAddress('contratosp2026@gmail.com');
        $correo->isHTML(true);

        $idContrato = (int)($aviso['Id_Contratos'] ?? 0);
        $mensaje = trim((string)($aviso['Mensaje'] ?? 'Se generó una alerta de vencimiento.'));
        $tipo = (string)($aviso['Tipo_Notificacion'] ?? 'vencimiento');
        $etiquetas = [
            '30_dias' => 'Próximo a vencer',
            '15_dias' => 'Aviso de 15 días',
            '5_dias' => 'Aviso de 5 días',
            '1_dia' => 'Aviso de 1 día',
            'vence_hoy' => 'Vence hoy',
            'vencido' => 'Contrato vencido'
        ];
        $etiqueta = $etiquetas[$tipo] ?? 'Alerta de contrato';
        $asunto = $etiqueta . ' | Contrato #' . $idContrato;
        $mensajeHtml = htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8');
        $fechaRenovacion = htmlspecialchars((string)($aviso['Fecha_Renovacion'] ?? ''), ENT_QUOTES, 'UTF-8');

        $correo->Subject = $asunto;
        $correo->Body = '<div style="font-family:Arial,sans-serif;max-width:640px;margin:auto;color:#172033">'
            . '<h2 style="margin-bottom:8px">' . htmlspecialchars($etiqueta, ENT_QUOTES, 'UTF-8') . '</h2>'
            . '<p>' . $mensajeHtml . '</p>'
            . '<p><strong>Contrato:</strong> #' . $idContrato . '<br>'
            . '<strong>Fecha de renovación:</strong> ' . $fechaRenovacion . '</p>'
            . '<p style="color:#64748b;font-size:12px">Mensaje automático de Gestión de Contratos.</p></div>';
        $correo->AltBody = $etiqueta . "\n" . $mensaje . "\nContrato: #" . $idContrato . "\nFecha de renovación: " . $fechaRenovacion;
        $correo->send();
        return true;
    } catch (\Throwable $e) {
        // El detalle se registra localmente; nunca se muestra ni se almacena la contraseña.
        $errorEnvio = 'Error al enviar el correo: ' . (isset($correo) ? $correo->ErrorInfo : $e->getMessage());
        registrarErrorCorreoAlertas($rutaLog, $errorEnvio);
        return false;
    }
}

$datosAlertas = cargarDatosAlertasArchivo($archivoPrivadoAlertas);
// Limpia del JSON los correos por contrato que se hubieran guardado en una versión anterior.
if (array_key_exists('correos', $datosAlertas)) {
    unset($datosAlertas['correos']);
    guardarDatosAlertasArchivo($archivoPrivadoAlertas, $datosAlertas);
}

/* Petición AJAX: marcar las alertas no leídas como leídas. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'marcar_notificaciones_leidas') {
    header('Content-Type: application/json; charset=utf-8');
    $cambioLectura = false;

    $clavesSolicitadas = json_decode($_POST['claves'] ?? '[]', true);
    if (!is_array($clavesSolicitadas)) $clavesSolicitadas = [];

    foreach ($clavesSolicitadas as $claveLectura) {
        $claveLectura = (string)$claveLectura;
        if (isset($datosAlertas['notificaciones'][$claveLectura]) && empty($datosAlertas['notificaciones'][$claveLectura]['Leida'])) {
            $datosAlertas['notificaciones'][$claveLectura]['Leida'] = true;
            $cambioLectura = true;
        }
    }

    if (!$cambioLectura || guardarDatosAlertasArchivo($archivoPrivadoAlertas, $datosAlertas)) {
        echo json_encode(['ok' => true]);
    } else {
        http_response_code(500);
        echo json_encode(['ok' => false, 'mensaje' => 'No se pudo guardar el estado de lectura.']);
    }
    exit;
}


/* =========================================================
   CONFIGURACIÓN DE CATEGORÍAS DE LA TABLA Item
   A = cod_service (10)
   B = cod_category
   C = cod_item seleccionado por el usuario
   ========================================================= */
$itemService = 10;
$itemCategorias = [
    "Sociedad"     => 4,
    "Tipo_Persona" => 1,
    "Unidad"       => 2,
    "Cliente"      => 5,
    "Dm"           => 3,
    "Feriados"     => 9,
    "Estado"       => 7,
    "Impuesto"     => 8
];

if (isset($_GET["guardado"])) $mensaje = "Contrato guardado correctamente.";
if (isset($_GET["editado"])) $mensaje = "Contrato actualizado correctamente.";
if (isset($_GET["eliminado"])) $mensaje = "Contrato eliminado correctamente.";
if (isset($_GET["persona_guardada"])) $mensaje = "Persona registrada correctamente.";
if (isset($_GET["persona_editada"])) $mensaje = "Persona actualizada correctamente.";
if (isset($_GET["persona_eliminada"])) $mensaje = "Persona eliminada correctamente.";
if (isset($_GET["persona_error"])) $error = urldecode($_GET["persona_error"]);
if (isset($_GET["alertas_storage_error"])) $error = "El cambio principal se guardó, pero no se pudo actualizar el archivo local de notificaciones. Revise los permisos de escritura de la carpeta privada contratos_alertas.";

/**
 * Reemplaza la selección de cursos o certificaciones de una persona.
 * Debe ejecutarse dentro de una transacción.
 */
function guardarSeleccionPersona(PDO $conexion, int $idPersona, array $seleccion, string $tabla, int $categoria): void {
    $tablasPermitidas = [
        1 => 'Cursos_Persona',
        2 => 'Certificaciones_Persona'
    ];
    if (!isset($tablasPermitidas[$categoria]) || $tablasPermitidas[$categoria] !== $tabla) {
        throw new RuntimeException('La categoría de formación no es válida.');
    }

    $stmtEliminar = $conexion->prepare("DELETE FROM dbo.{$tabla} WHERE Id_Persona = :idPersona");
    $stmtEliminar->execute([':idPersona' => $idPersona]);

    $codigos = array_values(array_unique(array_filter(array_map('intval', $seleccion), static function ($codigo) {
        return $codigo > 0;
    })));

    if (!$codigos) return;

    $stmtValidar = $conexion->prepare("SELECT COUNT(*) FROM dbo.Item WHERE cod_service = 16 AND cod_category = :categoria AND cod_item = :codigo AND item_is_active = 1");
    $stmtInsertar = $conexion->prepare("INSERT INTO dbo.{$tabla} (Id_Persona, cod_service, cod_category, cod_item) VALUES (:idPersona, 16, :categoria, :codigo)");

    foreach ($codigos as $codigo) {
        $stmtValidar->execute([':categoria' => $categoria, ':codigo' => $codigo]);
        if ((int)$stmtValidar->fetchColumn() !== 1) {
            throw new RuntimeException('Uno de los cursos o certificaciones seleccionados ya no está disponible.');
        }
        $stmtInsertar->execute([
            ':idPersona' => $idPersona,
            ':categoria' => $categoria,
            ':codigo' => $codigo
        ]);
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["accion"])) {

    /* =========================================================
       MANTENIMIENTO DE PERSONAS
       ========================================================= */

    if ($_POST["accion"] === "guardar_persona") {
        try {
            $conexion->beginTransaction();

            $sqlPersona = "INSERT INTO Datos_Personales
                (Identificacion, Nombre, Nac_a, Nac_b, Nac_c,
                 Numero_Contacto, Correo_NovaComp, Correo_Banco, Correo_Personal,
                 Transcrip, Fecha_Ingreso, Apostillado)
                VALUES
                (:Identificacion, :Nombre, :Nac_a, :Nac_b, :Nac_c,
                 :Numero_Contacto, :Correo_NovaComp, :Correo_Banco, :Correo_Personal,
                 :Transcrip, :Fecha_Ingreso, :Apostillado)";

            $stmtPersona = $conexion->prepare($sqlPersona);
            $stmtPersona->execute([
                ":Identificacion" => trim($_POST["Identificacion"] ?? ""),
                ":Nombre" => trim($_POST["Nombre"] ?? ""),
                ":Nac_a" => !empty($_POST["Nac_c"]) ? $itemService : null,
                ":Nac_b" => !empty($_POST["Nac_c"]) ? 6 : null,
                ":Nac_c" => !empty($_POST["Nac_c"]) ? (int)$_POST["Nac_c"] : null,
                ":Numero_Contacto" => trim($_POST["Numero_Contacto"] ?? ""),
                ":Correo_NovaComp" => trim($_POST["Correo_NovaComp"] ?? "") ?: null,
                ":Correo_Banco" => trim($_POST["Correo_Banco"] ?? "") ?: null,
                ":Correo_Personal" => trim($_POST["Correo_Personal"] ?? "") ?: null,
                ":Transcrip" => trim($_POST["Transcrip"] ?? "") ?: null,
                ":Fecha_Ingreso" => trim($_POST["Fecha_Ingreso"] ?? "") ?: null,
                ":Apostillado" => trim($_POST["Apostillado"] ?? "") ?: null
            ]);

            $idPersonaNueva = (int)$conexion->query("SELECT CAST(SCOPE_IDENTITY() AS INT)")->fetchColumn();
            if ($idPersonaNueva <= 0) throw new RuntimeException('No se pudo obtener el identificador de la persona registrada.');

            guardarSeleccionPersona($conexion, $idPersonaNueva, $_POST['cursos'] ?? [], 'Cursos_Persona', 1);
            guardarSeleccionPersona($conexion, $idPersonaNueva, $_POST['certificaciones'] ?? [], 'Certificaciones_Persona', 2);

            $conexion->commit();
            header("Location: contratos.php?persona_guardada=1&personas=abierto");
            exit;
        } catch (Throwable $e) {
            if ($conexion->inTransaction()) $conexion->rollBack();
            header("Location: contratos.php?persona_error=" . urlencode("Error al guardar la persona: " . $e->getMessage()) . "&personas=abierto");
            exit;
        }
    }

    if ($_POST["accion"] === "editar_persona") {
        try {
            $conexion->beginTransaction();
            $idPersonaEditar = (int)($_POST["id_Persona_mantenimiento"] ?? 0);
            $sqlPersona = "UPDATE Datos_Personales SET
                Identificacion = :Identificacion,
                Nombre = :Nombre,
                Nac_a = :Nac_a,
                Nac_b = :Nac_b,
                Nac_c = :Nac_c,
                Numero_Contacto = :Numero_Contacto,
                Correo_NovaComp = :Correo_NovaComp,
                Correo_Banco = :Correo_Banco,
                Correo_Personal = :Correo_Personal,
                Transcrip = :Transcrip,
                Fecha_Ingreso = :Fecha_Ingreso,
                Apostillado = :Apostillado
                WHERE id_Persona = :id_Persona";

            $stmtPersona = $conexion->prepare($sqlPersona);
            $stmtPersona->execute([
                ":Identificacion" => trim($_POST["Identificacion"] ?? ""),
                ":Nombre" => trim($_POST["Nombre"] ?? ""),
                ":Nac_a" => !empty($_POST["Nac_c"]) ? $itemService : null,
                ":Nac_b" => !empty($_POST["Nac_c"]) ? 6 : null,
                ":Nac_c" => !empty($_POST["Nac_c"]) ? (int)$_POST["Nac_c"] : null,
                ":Numero_Contacto" => trim($_POST["Numero_Contacto"] ?? ""),
                ":Correo_NovaComp" => trim($_POST["Correo_NovaComp"] ?? "") ?: null,
                ":Correo_Banco" => trim($_POST["Correo_Banco"] ?? "") ?: null,
                ":Correo_Personal" => trim($_POST["Correo_Personal"] ?? "") ?: null,
                ":Transcrip" => trim($_POST["Transcrip"] ?? "") ?: null,
                ":Fecha_Ingreso" => trim($_POST["Fecha_Ingreso"] ?? "") ?: null,
                ":Apostillado" => trim($_POST["Apostillado"] ?? "") ?: null,
                ":id_Persona" => $idPersonaEditar
            ]);

            if ($idPersonaEditar <= 0 || $stmtPersona->rowCount() === 0) {
                // SQL Server puede devolver 0 si no hubo cambios; se verifica la existencia.
                $stmtExiste = $conexion->prepare("SELECT COUNT(*) FROM dbo.Datos_Personales WHERE id_Persona = :id");
                $stmtExiste->execute([':id' => $idPersonaEditar]);
                if ((int)$stmtExiste->fetchColumn() !== 1) throw new RuntimeException('No se encontró la persona que desea editar.');
            }

            guardarSeleccionPersona($conexion, $idPersonaEditar, $_POST['cursos'] ?? [], 'Cursos_Persona', 1);
            guardarSeleccionPersona($conexion, $idPersonaEditar, $_POST['certificaciones'] ?? [], 'Certificaciones_Persona', 2);

            $conexion->commit();
            header("Location: contratos.php?persona_editada=1&personas=abierto");
            exit;
        } catch (Throwable $e) {
            if ($conexion->inTransaction()) $conexion->rollBack();
            header("Location: contratos.php?persona_error=" . urlencode("Error al actualizar la persona: " . $e->getMessage()) . "&personas=abierto");
            exit;
        }
    }

    if ($_POST["accion"] === "eliminar_persona") {
        try {
            $idPersonaEliminar = (int)($_POST["id_Persona_mantenimiento"] ?? 0);

            $stmtUso = $conexion->prepare("SELECT COUNT(*) FROM contratos WHERE id_Persona = :id");
            $stmtUso->execute([":id" => $idPersonaEliminar]);
            $cantidadContratos = (int)$stmtUso->fetchColumn();

            if ($cantidadContratos > 0) {
                header("Location: contratos.php?persona_error=" . urlencode("No se puede eliminar la persona porque tiene " . $cantidadContratos . " contrato(s) asociado(s).") . "&personas=abierto");
                exit;
            }

            $conexion->beginTransaction();
            $stmtEliminarCursos = $conexion->prepare("DELETE FROM dbo.Cursos_Persona WHERE Id_Persona = :id");
            $stmtEliminarCursos->execute([":id" => $idPersonaEliminar]);
            $stmtEliminarCertificaciones = $conexion->prepare("DELETE FROM dbo.Certificaciones_Persona WHERE Id_Persona = :id");
            $stmtEliminarCertificaciones->execute([":id" => $idPersonaEliminar]);

            $stmtPersona = $conexion->prepare("DELETE FROM Datos_Personales WHERE id_Persona = :id");
            $stmtPersona->execute([":id" => $idPersonaEliminar]);
            $conexion->commit();

            header("Location: contratos.php?persona_eliminada=1&personas=abierto");
            exit;
        } catch (Throwable $e) {
            if ($conexion->inTransaction()) $conexion->rollBack();
            header("Location: contratos.php?persona_error=" . urlencode("Error al eliminar la persona: " . $e->getMessage()) . "&personas=abierto");
            exit;
        }
    }

    if (isset($_POST["accion"]) && $_POST["accion"] === "guardar") {

        try {

            $sql = "INSERT INTO contratos (
                id_Persona,
                Sociedad_a,
                Sociedad_b,
                Sociedad_c,
                Tipo_Persona_a,
                Tipo_Persona_b,
                Tipo_Persona_c,
                Unidad_a,
                Unidad_b,
                Unidad_c,
                Cliente_a,
                Cliente_b,
                Cliente_c,
                Dm_a,
                Dm_b,
                Dm_c,
                Salario,
                Fecha_Inicial,
                Vigencia,
                Prox_Renovacion,
                Detalles,
                Dias_libres,
                Feriados_a,
                Feriados_b,
                Feriados_c,
                Bono_Aguinaldo,
                Bono_Wellness,
                Alquiler,
                Estado_a,
                Estado_b,
                Estado_c,
                Impuesto_a,
                Impuesto_b,
                Impuesto_c
            )
            OUTPUT INSERTED.Id_Contratos
            VALUES (
                :id_Persona,
                :Sociedad_a,
                :Sociedad_b,
                :Sociedad_c,
                :Tipo_Persona_a,
                :Tipo_Persona_b,
                :Tipo_Persona_c,
                :Unidad_a,
                :Unidad_b,
                :Unidad_c,
                :Cliente_a,
                :Cliente_b,
                :Cliente_c,
                :Dm_a,
                :Dm_b,
                :Dm_c,
                :Salario,
                :Fecha_Inicial,
                :Vigencia,
                :Prox_Renovacion,
                :Detalles,
                :Dias_libres,
                :Feriados_a,
                :Feriados_b,
                :Feriados_c,
                :Bono_Aguinaldo,
                :Bono_Wellness,
                :Alquiler,
                :Estado_a,
                :Estado_b,
                :Estado_c,
                :Impuesto_a,
                :Impuesto_b,
                :Impuesto_c
            )";

            $stmt = $conexion->prepare($sql);

            $fechaInicial = $_POST["Fecha_Inicial"];
            $vigencia = !empty($_POST["Vigencia"]) ? (int)$_POST["Vigencia"] : null;

            /*
             * Calculamos nuevamente la renovación en PHP
             * para no depender únicamente del JavaScript.
             */
            $proxRenovacion = null;

            if (!empty($fechaInicial) && !empty($vigencia)) {

                $fecha = new DateTime($fechaInicial);

                $fecha->modify("+".$vigencia." months");
                $fecha->modify("-1 day");

                $proxRenovacion = $fecha->format("Y-m-d");
            }

            $stmt->execute([
                ":id_Persona" => (int)$_POST["id_Persona"],
                ":Sociedad_a" => $itemService,
                ":Sociedad_b" => $itemCategorias["Sociedad"],
                ":Sociedad_c" => (int)$_POST["Sociedad_c"],

                ":Tipo_Persona_a" => $itemService,
                ":Tipo_Persona_b" => $itemCategorias["Tipo_Persona"],
                ":Tipo_Persona_c" => (int)$_POST["Tipo_Persona_c"],

                ":Unidad_a" => $itemService,
                ":Unidad_b" => $itemCategorias["Unidad"],
                ":Unidad_c" => (int)$_POST["Unidad_c"],

                ":Cliente_a" => $itemService,
                ":Cliente_b" => $itemCategorias["Cliente"],
                ":Cliente_c" => (int)$_POST["Cliente_c"],

                ":Dm_a" => $itemService,
                ":Dm_b" => $itemCategorias["Dm"],
                ":Dm_c" => (int)$_POST["Dm_c"],

                ":Salario" => $_POST["Salario"],
                ":Fecha_Inicial" => $fechaInicial,
                ":Vigencia" => $vigencia,
                ":Prox_Renovacion" => $proxRenovacion,

                ":Detalles" => !empty($_POST["Detalles"])
                    ? $_POST["Detalles"]
                    : null,

                ":Dias_libres" => $_POST["Dias_libres"],

                ":Feriados_a" => $itemService,
                ":Feriados_b" => $itemCategorias["Feriados"],
                ":Feriados_c" => (int)$_POST["Feriados_c"],

                ":Bono_Aguinaldo" => isset($_POST["Bono_Aguinaldo"]) ? 1 : 0,
                ":Bono_Wellness" => isset($_POST["Bono_Wellness"]) ? 1 : 0,
                ":Alquiler" => isset($_POST["Alquiler"]) ? 1 : 0,

                ":Estado_a" => $itemService,
                ":Estado_b" => $itemCategorias["Estado"],
                ":Estado_c" => (int)$_POST["Estado_c"],

                ":Impuesto_a" => !empty($_POST["Impuesto_c"]) ? $itemService : null,
                ":Impuesto_b" => !empty($_POST["Impuesto_c"]) ? $itemCategorias["Impuesto"] : null,
                ":Impuesto_c" => !empty($_POST["Impuesto_c"]) ? (int)$_POST["Impuesto_c"] : null
            ]);

            $stmt->fetchColumn();

            header("Location: contratos.php?guardado=1");
    exit;

        } catch (PDOException $e) {

            $error = "Error al guardar el contrato: " . $e->getMessage();
        }
    }
}


    if (isset($_POST["accion"]) && $_POST["accion"] === "editar") {
        try {
            $id = (int)$_POST["Id_Contratos"];
            $fechaInicial = $_POST["Fecha_Inicial"];
            $vigencia = !empty($_POST["Vigencia"]) ? (int)$_POST["Vigencia"] : null;
            $proxRenovacion = null;

            if (!empty($fechaInicial) && !empty($vigencia)) {
                $fecha = new DateTime($fechaInicial);
                $fecha->modify("+".$vigencia." months");
                $fecha->modify("-1 day");
                $proxRenovacion = $fecha->format("Y-m-d");
            }

            $sql = "UPDATE contratos SET
                id_Persona=:id_Persona,
                Sociedad_a=:Sociedad_a, Sociedad_b=:Sociedad_b, Sociedad_c=:Sociedad_c,
                Tipo_Persona_a=:Tipo_Persona_a, Tipo_Persona_b=:Tipo_Persona_b, Tipo_Persona_c=:Tipo_Persona_c,
                Unidad_a=:Unidad_a, Unidad_b=:Unidad_b, Unidad_c=:Unidad_c,
                Cliente_a=:Cliente_a, Cliente_b=:Cliente_b, Cliente_c=:Cliente_c,
                Dm_a=:Dm_a, Dm_b=:Dm_b, Dm_c=:Dm_c,
                Salario=:Salario, Fecha_Inicial=:Fecha_Inicial, Vigencia=:Vigencia,
                Prox_Renovacion=:Prox_Renovacion, Detalles=:Detalles,
                Dias_libres=:Dias_libres, Feriados_a=:Feriados_a, Feriados_b=:Feriados_b, Feriados_c=:Feriados_c,
                Bono_Aguinaldo=:Bono_Aguinaldo, Bono_Wellness=:Bono_Wellness, Alquiler=:Alquiler,
                Estado_a=:Estado_a, Estado_b=:Estado_b, Estado_c=:Estado_c,
                Impuesto_a=:Impuesto_a, Impuesto_b=:Impuesto_b, Impuesto_c=:Impuesto_c
                WHERE Id_Contratos=:Id_Contratos";

            $stmt = $conexion->prepare($sql);
            $stmt->execute([
                ":id_Persona" => (int)$_POST["id_Persona"],
                ":Sociedad_a" => $itemService, ":Sociedad_b" => $itemCategorias["Sociedad"], ":Sociedad_c" => (int)$_POST["Sociedad_c"],
                ":Tipo_Persona_a" => $itemService, ":Tipo_Persona_b" => $itemCategorias["Tipo_Persona"], ":Tipo_Persona_c" => (int)$_POST["Tipo_Persona_c"],
                ":Unidad_a" => $itemService, ":Unidad_b" => $itemCategorias["Unidad"], ":Unidad_c" => (int)$_POST["Unidad_c"],
                ":Cliente_a" => $itemService, ":Cliente_b" => $itemCategorias["Cliente"], ":Cliente_c" => (int)$_POST["Cliente_c"],
                ":Dm_a" => $itemService, ":Dm_b" => $itemCategorias["Dm"], ":Dm_c" => (int)$_POST["Dm_c"],
                ":Salario" => $_POST["Salario"], ":Fecha_Inicial" => $fechaInicial, ":Vigencia" => $vigencia,
                ":Prox_Renovacion" => $proxRenovacion,
                ":Detalles" => !empty($_POST["Detalles"]) ? $_POST["Detalles"] : null,
                ":Dias_libres" => $_POST["Dias_libres"],
                ":Feriados_a" => $itemService, ":Feriados_b" => $itemCategorias["Feriados"], ":Feriados_c" => (int)$_POST["Feriados_c"],
                ":Bono_Aguinaldo" => isset($_POST["Bono_Aguinaldo"]) ? 1 : 0,
                ":Bono_Wellness" => isset($_POST["Bono_Wellness"]) ? 1 : 0,
                ":Alquiler" => isset($_POST["Alquiler"]) ? 1 : 0,
                ":Estado_a" => $itemService, ":Estado_b" => $itemCategorias["Estado"], ":Estado_c" => (int)$_POST["Estado_c"],
                ":Impuesto_a" => !empty($_POST["Impuesto_c"]) ? $itemService : null,
                ":Impuesto_b" => !empty($_POST["Impuesto_c"]) ? $itemCategorias["Impuesto"] : null,
                ":Impuesto_c" => !empty($_POST["Impuesto_c"]) ? (int)$_POST["Impuesto_c"] : null,
                ":Id_Contratos" => $id
            ]);

            header("Location: contratos.php?editado=1");
            exit;
        } catch (PDOException $e) {
            $error = "Error al editar el contrato: " . $e->getMessage();
        }
    }

    if (isset($_POST["accion"]) && $_POST["accion"] === "eliminar") {
        try {
            $id = (int)$_POST["Id_Contratos"];
            $stmt = $conexion->prepare("DELETE FROM contratos WHERE Id_Contratos = :id");
            $stmt->execute([":id" => $id]);
            foreach ($datosAlertas['notificaciones'] as $claveAviso => $avisoGuardado) {
                if ((int)($avisoGuardado['Id_Contratos'] ?? 0) === $id) {
                    unset($datosAlertas['notificaciones'][$claveAviso]);
                }
            }
            if (!guardarDatosAlertasArchivo($archivoPrivadoAlertas, $datosAlertas)) {
                header("Location: contratos.php?alertas_storage_error=1");
                exit;
            }
            header("Location: contratos.php?eliminado=1");
            exit;
        } catch (PDOException $e) {
            $error = "Error al eliminar el contrato: " . $e->getMessage();
        }
    }


/* =========================================================
   OBTENER CONTRATOS
   ========================================================= */

try {

    $consulta = $conexion->query("
        SELECT c.*,
               p.Nombre AS Persona_Nombre,
               p.Identificacion AS Persona_Identificacion
        FROM contratos c
        LEFT JOIN Datos_Personales p ON p.id_Persona = c.id_Persona
        ORDER BY c.Id_Contratos ASC
    ");

    $contratos = $consulta->fetchAll(PDO::FETCH_ASSOC);

    // Resumen visual de contratos
    $totalContratos = count($contratos);
    $vigentes = 0;
    $porVencer = 0;
    $vencidos = 0;

    $hoy = new DateTime('today');
    $limitePorVencer = (clone $hoy)->modify('+30 days');

    foreach ($contratos as $c) {
        if (empty($c['Prox_Renovacion'])) {
            $vigentes++;
            continue;
        }

        $fechaVencimiento = new DateTime($c['Prox_Renovacion']);

        if ($fechaVencimiento < $hoy) {
            $vencidos++;
        } elseif ($fechaVencimiento <= $limitePorVencer) {
            $porVencer++;
        } else {
            $vigentes++;
        }
    }

} catch (PDOException $e) {

    $contratos = [];
    $error = "Error al consultar los contratos: " . $e->getMessage();
}

/* =========================================================
   OBTENER PERSONAS
   ========================================================= */

try {

    $consultaPersonas = $conexion->query("
        SELECT
            id_Persona,
            Identificacion,
            Nombre,
            Nac_a,
            Nac_b,
            Nac_c,
            Numero_Contacto,
            Correo_NovaComp,
            Correo_Banco,
            Correo_Personal,
            Transcrip,
            Fecha_Ingreso,
            Apostillado
        FROM Datos_Personales
        ORDER BY id_Persona ASC
    ");

    $personas = $consultaPersonas->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    $personas = [];
    $error = "Error al consultar las personas: " . $e->getMessage();
}

/* =========================================================
   OBTENER ITEMS DEL SERVICIO 10
   ========================================================= */

try {

    $consultaItems = $conexion->query("
        SELECT cod_service, cod_category, cod_item, item_name
        FROM Item
        WHERE cod_service = 10
        ORDER BY cod_category ASC, cod_item ASC
    ");

    $items = $consultaItems->fetchAll(PDO::FETCH_ASSOC);

    $nacionalidades = [];
    foreach ($items as $item) {
        if ((int)$item["cod_category"] === 6) {
            $nacionalidades[(int)$item["cod_item"]] = $item["item_name"];
        }
    }

} catch (PDOException $e) {

    $items = [];
    $error = "Error al consultar la tabla Item: " . $e->getMessage();
}

/* =========================================================
   OBTENER CATÁLOGO Y SELECCIONES DE CURSOS / CERTIFICACIONES
   ========================================================= */
$cursosCatalogo = [];
$certificacionesCatalogo = [];
$cursosPorPersona = [];
$certificacionesPorPersona = [];
try {
    $stmtCursos = $conexion->query("SELECT cod_item, item_name, item_is_active FROM dbo.Item WHERE cod_service = 16 AND cod_category = 1 ORDER BY item_name");
    $cursosCatalogo = $stmtCursos->fetchAll(PDO::FETCH_ASSOC);

    $stmtCertificaciones = $conexion->query("SELECT cod_item, item_name, item_is_active FROM dbo.Item WHERE cod_service = 16 AND cod_category = 2 ORDER BY item_name");
    $certificacionesCatalogo = $stmtCertificaciones->fetchAll(PDO::FETCH_ASSOC);

    $stmtCursosPersona = $conexion->query("SELECT Id_Persona, cod_item FROM dbo.Cursos_Persona ORDER BY Id_Persona, cod_item");
    foreach ($stmtCursosPersona->fetchAll(PDO::FETCH_ASSOC) as $fila) {
        $cursosPorPersona[(string)$fila['Id_Persona']][] = (int)$fila['cod_item'];
    }

    $stmtCertificacionesPersona = $conexion->query("SELECT Id_Persona, cod_item FROM dbo.Certificaciones_Persona ORDER BY Id_Persona, cod_item");
    foreach ($stmtCertificacionesPersona->fetchAll(PDO::FETCH_ASSOC) as $fila) {
        $certificacionesPorPersona[(string)$fila['Id_Persona']][] = (int)$fila['cod_item'];
    }
} catch (PDOException $e) {
    $error = "Error al consultar los cursos y certificaciones: " . $e->getMessage();
}

/* =========================================================
   CENTRO DE NOTIFICACIONES Y ALERTAS POR GMAIL
   El historial permanece en JSON privado; no se altera SQL Server.
   Los correos nuevos se envían al Gmail fijo cuando está configurado.
   ========================================================= */
$notificaciones = [];
$hoyNotificaciones = new DateTime('today');
$fechasRenovacionActuales = [];
$huboCambioNotificaciones = false;

// Alertas existentes de versiones anteriores se consideran nuevas si no tenían estado de lectura.
foreach ($datosAlertas['notificaciones'] as &$avisoExistente) {
    if (!array_key_exists('Leida', $avisoExistente)) {
        $avisoExistente['Leida'] = false;
        $huboCambioNotificaciones = true;
    }
}
unset($avisoExistente);

foreach ($contratos as $contratoAviso) {
    $idAviso = (int)($contratoAviso['Id_Contratos'] ?? 0);
    if ($idAviso <= 0 || empty($contratoAviso['Prox_Renovacion'])) continue;

    $fechaAviso = new DateTime($contratoAviso['Prox_Renovacion']);
    $fechaClaveAviso = $fechaAviso->format('Y-m-d');
    $fechasRenovacionActuales[(string)$idAviso] = $fechaClaveAviso;
    $diasAviso = (int)$hoyNotificaciones->diff($fechaAviso)->format('%r%a');
    $tipoAviso = null;

    if ($diasAviso < 0) {
        $tipoAviso = 'vencido';
        $mensajeAviso = 'El contrato #' . $idAviso . ' de ' . ($contratoAviso['Persona_Nombre'] ?: 'persona sin nombre') . ' se venció el ' . $fechaAviso->format('d/m/Y') . '.';
    } elseif ($diasAviso === 0) {
        $tipoAviso = 'vence_hoy';
        $mensajeAviso = 'El contrato #' . $idAviso . ' de ' . ($contratoAviso['Persona_Nombre'] ?: 'persona sin nombre') . ' vence hoy (' . $fechaAviso->format('d/m/Y') . ').';
    } elseif ($diasAviso === 1) {
        $tipoAviso = '1_dia';
        $mensajeAviso = 'El contrato #' . $idAviso . ' de ' . ($contratoAviso['Persona_Nombre'] ?: 'persona sin nombre') . ' está a 1 día de vencer (' . $fechaAviso->format('d/m/Y') . ').';
    } elseif ($diasAviso <= 5) {
        $tipoAviso = '5_dias';
        $mensajeAviso = 'El contrato #' . $idAviso . ' de ' . ($contratoAviso['Persona_Nombre'] ?: 'persona sin nombre') . ' está a ' . $diasAviso . ' días de vencer (' . $fechaAviso->format('d/m/Y') . ').';
    } elseif ($diasAviso <= 15) {
        $tipoAviso = '15_dias';
        $mensajeAviso = 'El contrato #' . $idAviso . ' de ' . ($contratoAviso['Persona_Nombre'] ?: 'persona sin nombre') . ' está a ' . $diasAviso . ' días de vencer (' . $fechaAviso->format('d/m/Y') . ').';
    } elseif ($diasAviso <= 30) {
        $tipoAviso = '30_dias';
        $mensajeAviso = 'El contrato #' . $idAviso . ' de ' . ($contratoAviso['Persona_Nombre'] ?: 'persona sin nombre') . ' está próximo a vencer: faltan ' . $diasAviso . ' días (' . $fechaAviso->format('d/m/Y') . ').';
    }

    if ($tipoAviso === null) continue;

    $claveAviso = $idAviso . '|' . $fechaClaveAviso . '|' . $tipoAviso;
    if (!isset($datosAlertas['notificaciones'][$claveAviso])) {
        $datosAlertas['notificaciones'][$claveAviso] = [
            'Id_Contratos' => $idAviso,
            'Fecha_Renovacion' => $fechaClaveAviso,
            'Tipo_Notificacion' => $tipoAviso,
            'Mensaje' => $mensajeAviso,
            'Leida' => false,
            'Fecha_Creacion' => date('Y-m-d H:i:s'),
            'Correo_Pendiente_Envio' => true,
            'Correo_Enviado' => false
        ];
        $huboCambioNotificaciones = true;
    }
}

$historialAlertasGuardado = true;
if ($huboCambioNotificaciones && !guardarDatosAlertasArchivo($archivoPrivadoAlertas, $datosAlertas)) {
    $historialAlertasGuardado = false;
    $error = 'No se pudo guardar el historial de alertas en la carpeta privada contratos_alertas. Revise los permisos de escritura.';
}

/* Enviar solo alertas nuevas generadas desde esta versión. Las históricas no se reenvían. */
if ($historialAlertasGuardado && $correoGmailConfigurado) {
    foreach ($datosAlertas['notificaciones'] as $claveEnvio => $avisoParaEnviar) {
        if (empty($avisoParaEnviar['Correo_Pendiente_Envio']) || !empty($avisoParaEnviar['Correo_Enviado'])) {
            continue;
        }

        $errorEnvioCorreo = null;
        if (enviarCorreoAlertaGmail($avisoParaEnviar, $configuracionCorreoAlertas, $rutaAutoloadMailer, $rutaLogCorreo, $errorEnvioCorreo)) {
            $datosAlertas['notificaciones'][$claveEnvio]['Correo_Pendiente_Envio'] = false;
            $datosAlertas['notificaciones'][$claveEnvio]['Correo_Enviado'] = true;
            if (!guardarDatosAlertasArchivo($archivoPrivadoAlertas, $datosAlertas)) {
                registrarErrorCorreoAlertas($rutaLogCorreo, 'El correo se envió, pero no se pudo actualizar el estado de envío en el JSON para la alerta ' . $claveEnvio . '.');
            }
        }
        // Si el envío falla, permanece pendiente y se volverá a intentar en una visita posterior.
    }
}

/* Mostrar solo alertas de contratos existentes y de su fecha de renovación actual. */
foreach ($datosAlertas['notificaciones'] as $claveGuardado => $avisoGuardado) {
    $idGuardado = (string)($avisoGuardado['Id_Contratos'] ?? '');
    $fechaGuardada = (string)($avisoGuardado['Fecha_Renovacion'] ?? '');
    if (isset($fechasRenovacionActuales[$idGuardado]) && $fechasRenovacionActuales[$idGuardado] === $fechaGuardada) {
        $avisoGuardado['Clave_Notificacion'] = (string)$claveGuardado;
        $notificaciones[] = $avisoGuardado;
    }
}
usort($notificaciones, function ($a, $b) {
    return strcmp((string)($b['Fecha_Creacion'] ?? ''), (string)($a['Fecha_Creacion'] ?? ''));
});
$notificaciones = array_slice($notificaciones, 0, 50);
$cantidadNotificacionesNoLeidas = count(array_filter($notificaciones, function ($n) { return empty($n['Leida']); }));

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Gestión de Contratos</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif;
            background: #f5f8fc;
            color: #172033;
        }

        .contenedor {
            width: min(96%, 1500px);
            margin: 28px auto 45px;
        }

        .encabezado {
            background: white;
            min-height: 86px;
            padding: 17px 22px;
            border: 1px solid #e5ebf3;
            border-radius: 14px;
            margin-bottom: 16px;
            box-shadow: 0 4px 16px rgba(15, 43, 78, .05);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .encabezado-izq {
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .logo-sistema {
            width: 44px;
            height: 44px;
            border-radius: 11px;
            display: grid;
            place-items: center;
            background: #eaf2ff;
            color: #1769e0;
        }

        .logo-sistema svg { width: 23px; height: 23px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

        .encabezado h1 {
            margin: 0 0 4px;
            font-size: 22px;
            letter-spacing: -.3px;
            color: #172033;
        }

        .encabezado p {
            margin: 0;
            color: #7a8799;
            font-size: 13px;
        }

        .barra {
            background: white;
            padding: 17px 19px;
            border: 1px solid #e5ebf3;
            border-radius: 14px;
            margin-bottom: 12px;
            display: flex;
            gap: 18px;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 4px 16px rgba(15, 43, 78, .045);
        }

        .barra-titulo h2 { margin: 0 0 3px; font-size: 17px; color: #1c2940; }
        .barra-titulo span { color: #8793a5; font-size: 11px; }
        .barra-controles { display: flex; align-items: center; gap: 10px; }

        .buscador-wrap {
            position: relative;
            width: 340px;
        }

        .buscador-wrap svg {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            width: 17px;
            height: 17px;
            fill: none;
            stroke: #8b98aa;
            stroke-width: 1.8;
            stroke-linecap: round;
        }

        .buscador {
            width: 100%;
            max-width: 100%;
            padding: 10px 13px 10px 38px;
            border: 1px solid #d8e0eb;
            border-radius: 9px;
            font-size: 14px;
            outline: none;
            background: #fbfcfe;
            transition: .2s;
        }

        .buscador:focus {
            border-color: #2563eb;
            background: white;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
        }

        .btn {
            border: none;
            border-radius: 9px;
            padding: 11px 18px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 700;
            transition: .2s;
        }

        .btn-nuevo {
            background: #1769e0;
            color: white;
            box-shadow: 0 3px 9px rgba(23, 105, 224, .16);
            display: inline-flex;
            align-items: center;
            gap: 7px;
            white-space: nowrap;
        }

        .btn-nuevo svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; }

        .btn-nuevo:hover {
            background: #1258bf;
            transform: translateY(-1px);
        }

        .resumen {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 14px;
            margin-bottom: 18px;
        }

        .tarjeta-resumen {
            background: white;
            border: 1px solid #e7edf5;
            border-radius: 14px;
            padding: 18px 20px;
            box-shadow: 0 4px 16px rgba(30, 64, 175, .05);
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .icono-resumen {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
        }

        .icono-resumen svg {
            width: 20px;
            height: 20px;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.8;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .icono-total { background: #e8f1ff; color: #1769e0; }
        .icono-vigente { background: #e9f9ef; color: #16a34a; }
        .icono-proximo { background: #fff6df; color: #d97706; }
        .icono-vencido { background: #ffe9eb; color: #dc2626; }

        .resumen-label {
            color: #748094;
            font-size: 12px;
            margin-bottom: 4px;
        }

        .resumen-numero {
            font-size: 25px;
            line-height: 1;
            font-weight: 800;
            color: #162033;
        }

        .renovacion-tabla {
            display: flex;
            flex-direction: column;
            gap: 3px;
        }

        .renovacion-tabla strong {
            color: #1f2937;
        }

        .renovacion-tabla span {
            font-size: 12px;
            color: #64748b;
        }

        .tabla-contenedor {
            background: white;
            border: 1px solid #e5ebf3;
            border-radius: 14px;
            overflow-x: auto;
            padding: 0 14px;
            box-shadow: 0 5px 18px rgba(15, 43, 78, .05);
        }

        table {
            width: 100%;
            table-layout: fixed;
            border-collapse: separate;
            border-spacing: 0;
            min-width: 0;
        }

        th:nth-child(1), td:nth-child(1) { width: 7%; }
        th:nth-child(2), td:nth-child(2) { width: 19%; }
        th:nth-child(3), td:nth-child(3) { width: 12%; }
        th:nth-child(4), td:nth-child(4) { width: 12%; }
        th:nth-child(5), td:nth-child(5) { width: 9%; }
        th:nth-child(6), td:nth-child(6) { width: 20%; }
        th:nth-child(7), td:nth-child(7) { width: 11%; }
        th:nth-child(8), td:nth-child(8) { width: 10%; }

        th:last-child, td:last-child {
            text-align: right;
        }

        .acciones {
            justify-content: flex-end;
        }

        th {
            background: #f8fafc;
            padding: 12px 14px;
            text-align: left;
            font-size: 11px;
            color: #64748b;
            font-weight: 700;
            white-space: nowrap;
            border-bottom: 1px solid #e7edf5;
        }

        td {
            padding: 12px 14px;
            border-bottom: 1px solid #eef2f7;
            font-size: 13px;
            color: #334155;
            white-space: nowrap;
        }

        tbody tr:hover {
            background: #f8fbff;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .estado {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
        }

        .estado-vigente {
            background: #dcfce7;
            color: #15803d;
        }

        .estado-proximo {
            background: #fef3c7;
            color: #b45309;
        }

        .estado-vencido {
            background: #fee2e2;
            color: #b91c1c;
        }

        .acciones {
            display: inline-flex;
            gap: 6px;
            white-space: nowrap;
        }

        .btn-accion {
            border: 1px solid #e2e8f0;
            width: 31px;
            height: 31px;
            border-radius: 7px;
            cursor: pointer;
            background: white;
            transition: .15s;
            display: grid;
            place-items: center;
            color: #64748b;
        }

        .btn-accion svg {
            width: 15px;
            height: 15px;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.8;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .btn-ver { color: #2563eb; }
        .btn-pdf { color: #b91c1c; }
        .btn-editar { color: #b77908; }
        .btn-eliminar { color: #dc3545; }

        .btn-accion:hover {
            transform: translateY(-1px);
            box-shadow: 0 3px 8px rgba(15, 23, 42, .10);
        }

        .btn-ver:hover { background: #eff6ff; border-color: #bfdbfe; }
        .btn-editar:hover { background: #fffbeb; border-color: #fde68a; }
        .btn-eliminar:hover { background: #fff1f2; border-color: #fecdd3; }


        .mensaje {
            padding: 12px 15px;
            margin-bottom: 18px;
            border-radius: 9px;
            background: #ecfdf3;
            border: 1px solid #bbf7d0;
            color: #166534;
            font-size: 14px;
        }

        .error {
            padding: 12px 15px;
            margin-bottom: 18px;
            border-radius: 9px;
            background: #fff1f2;
            border: 1px solid #fecdd3;
            color: #991b1b;
            font-size: 14px;
        }

        /* =====================================================
           MODAL NUEVO CONTRATO - DISEÑO MODERNO
           ===================================================== */

        .modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, .58);
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            z-index: 1000;
            overflow-y: auto;
            padding: 28px 18px;
        }

        .modal.activo {
            display: flex;
            align-items: flex-start;
            justify-content: center;
        }

        .modal-contenido {
            background: #f8fafc;
            width: 100%;
            max-width: 880px;
            margin: 0 auto;
            border-radius: 18px;
            overflow: hidden;
            box-shadow: 0 25px 70px rgba(15, 23, 42, .28);
            border: 1px solid rgba(255,255,255,.7);
        }

        .modal-header {
            padding: 21px 26px;
            background: linear-gradient(135deg, #1769e0 0%, #1557bd 100%);
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
        }

        .modal-titulo {
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .modal-titulo-icono {
            width: 42px;
            height: 42px;
            border-radius: 11px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255,255,255,.15);
            border: 1px solid rgba(255,255,255,.18);
        }

        .modal-titulo-icono svg {
            width: 21px;
            height: 21px;
        }

        .modal-header h2 {
            margin: 0;
            font-size: 20px;
            font-weight: 700;
            letter-spacing: -.2px;
        }

        .modal-subtitulo {
            margin: 3px 0 0;
            color: rgba(255,255,255,.78);
            font-size: 12px;
        }

        .cerrar {
            width: 36px;
            height: 36px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255,255,255,.10);
            border: 1px solid rgba(255,255,255,.15);
            border-radius: 9px;
            color: white;
            font-size: 24px;
            line-height: 1;
            cursor: pointer;
            transition: .2s ease;
        }

        .cerrar:hover {
            background: rgba(255,255,255,.20);
            transform: translateY(-1px);
        }

        .modal-body {
            padding: 22px;
            max-height: calc(100vh - 205px);
            overflow-y: auto;
        }

        .modal-body::-webkit-scrollbar { width: 8px; }
        .modal-body::-webkit-scrollbar-track { background: transparent; }
        .modal-body::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 10px;
        }

        .seccion {
            background: white;
            border: 1px solid #e5eaf1;
            border-radius: 13px;
            padding: 19px;
            margin-bottom: 16px;
            box-shadow: 0 2px 8px rgba(15,23,42,.035);
        }

        .seccion:last-child { margin-bottom: 0; }

        /* Subtítulos dentro de secciones blancas: texto oscuro y legible. */
        .seccion .modal-subtitulo {
            color: #64748b;
            font-size: 12px;
            line-height: 1.5;
            margin: -7px 0 10px;
        }

        .seccion h3 {
            display: flex;
            align-items: center;
            gap: 9px;
            margin: 0 0 17px;
            padding-bottom: 12px;
            border-bottom: 1px solid #edf0f4;
            color: #172033;
            font-size: 14px;
            font-weight: 700;
        }

        .seccion h3::before {
            content: '';
            width: 4px;
            height: 17px;
            border-radius: 4px;
            background: #1769e0;
            flex: 0 0 auto;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 14px;
        }

        .grid-dos {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }

        /* Si una sección de dos columnas tiene un solo campo,
           el campo ocupa todo el ancho disponible. */
        .grid-dos > .campo:only-child {
            grid-column: 1 / -1;
        }

        .campo-ultimo-centrado {
            grid-column: 1 / -1;
            width: 100%;
            justify-self: stretch;
        }

        .campo {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .campo label {
            font-size: 12px;
            font-weight: 600;
            color: #475569;
        }

        .campo input,
        .campo select,
        .campo textarea {
            padding: 10px 11px;
            border: 1px solid #d8dee8;
            background: #fff;
            color: #172033;
            border-radius: 8px;
            font-size: 13px;
            width: 100%;
            outline: none;
            transition: border-color .18s ease, box-shadow .18s ease;
        }

        .campo input { height: 40px; }

        .campo input:hover,
        .campo textarea:hover {
            border-color: #b8c4d4;
        }

        .campo input:focus,
        .campo textarea:focus {
            border-color: #1769e0;
            box-shadow: 0 0 0 3px rgba(23,105,224,.10);
        }

        .campo select {
            background: white;
        }

        .persona-autocomplete {
            position: relative;
        }

        .persona-autocomplete input {
            width: 100%;
        }

        .lista-personas {
            display: none;
            position: absolute;
            top: calc(100% + 5px);
            left: 0;
            right: 0;
            max-height: 240px;
            overflow-y: auto;
            background: #fff;
            border: 1px solid #d8dee8;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(15, 43, 78, .12);
            z-index: 50;
        }

        .lista-personas.activa {
            display: block;
        }

        .persona-opcion {
            width: 100%;
            border: none;
            background: #fff;
            padding: 10px 12px;
            text-align: left;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            gap: 2px;
            font: inherit;
        }

        .persona-opcion:hover,
        .persona-opcion:focus {
            background: #f1f5f9;
            outline: none;
        }

        .persona-opcion strong {
            color: #172033;
            font-size: 13px;
        }

        .persona-opcion span {
            color: #64748b;
            font-size: 11px;
        }

        .item-autocomplete {
            position: relative;
        }

        .item-autocomplete input {
            width: 100%;
        }

        .lista-items {
            display: none;
            position: absolute;
            top: calc(100% + 5px);
            left: 0;
            right: 0;
            max-height: 240px;
            overflow-y: auto;
            background: #fff;
            border: 1px solid #d8dee8;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(15, 43, 78, .12);
            z-index: 60;
        }

        .lista-items.activa {
            display: block;
        }

        .item-opcion {
            width: 100%;
            border: none;
            background: #fff;
            padding: 10px 12px;
            text-align: left;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            gap: 2px;
            font: inherit;
        }

        .item-opcion:hover,
        .item-opcion:focus {
            background: #f1f5f9;
            outline: none;
        }

        .item-opcion strong {
            color: #172033;
            font-size: 13px;
        }

        .item-opcion span {
            color: #64748b;
            font-size: 11px;
        }

        .items-sin-resultados {
            padding: 12px;
            color: #64748b;
            font-size: 12px;
        }

        .items-contador {
            padding: 8px 12px;
            border-top: 1px solid #eef2f7;
            color: #94a3b8;
            font-size: 11px;
            background: #f8fafc;
        }

        .personas-sin-resultados {
            padding: 12px;
            color: #64748b;
            font-size: 12px;
        }

        .personas-contador {
            padding: 8px 12px;
            border-top: 1px solid #eef2f7;
            color: #94a3b8;
            font-size: 11px;
            background: #f8fafc;
        }

        .campo-persona {
            grid-column: 1 / -1;
        }

        .campo textarea {
            resize: vertical;
            min-height: 82px;
            line-height: 1.5;
        }

        .renovacion {
            background: linear-gradient(135deg, #eff6ff 0%, #f5f9ff 100%);
            border: 1px solid #cfe0fb;
            padding: 15px;
            border-radius: 10px;
            position: relative;
        }

        .renovacion::before {
            content: 'FECHA CALCULADA AUTOMÁTICAMENTE';
            display: block;
            color: #1769e0;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .5px;
            margin-bottom: 9px;
        }

        .renovacion input {
            background: #f8fbff;
            color: #1557bd;
            font-weight: 700;
            border-color: #b9d2f7;
        }

        .checkboxes {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
        }

        .checkbox {
            display: flex;
            gap: 9px;
            align-items: center;
            padding: 11px 13px;
            background: #f8fafc;
            border: 1px solid #e3e8ef;
            border-radius: 9px;
            color: #334155;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: .18s ease;
        }

        .checkbox:hover {
            border-color: #c5d4e8;
            background: #f5f9ff;
        }

        .checkbox input {
            width: 17px;
            height: 17px;
            accent-color: #1769e0;
            margin: 0;
        }

        .modal-footer {
            padding: 15px 22px;
            background: white;
            border-top: 1px solid #e5eaf1;
            display: flex;
            justify-content: flex-end;
            gap: 9px;
            position: relative;
        }

        .modal-footer .btn {
            min-width: 125px;
            height: 40px;
        }

        .btn-cancelar {
            background: white;
            color: #475569;
            border: 1px solid #d8dee8;
        }

        .btn-cancelar:hover {
            background: #f8fafc;
        }

        .btn-guardar {
            background: #1769e0;
            color: white;
            box-shadow: 0 4px 10px rgba(23,105,224,.18);
        }

        .btn-guardar:hover {
            background: #1557bd;
            transform: translateY(-1px);
        }

        .btn-cancelar {
            background: #e5e7eb;
            color: #374151;
        }

        .btn-guardar {
            background: #16a34a;
            color: white;
        }


        .modal-ver-contenido { max-width: 880px; }

        /* El modal de consulta de personas conserva la misma distribución
           visual que los formularios de nueva persona y edición. */
        #modalVerPersona.activo {
            align-items: center;
        }

        #modalVerPersona .modal-contenido {
            max-width: 650px;
        }

        #modalVerPersona .modal-body {
            max-height: calc(100vh - 205px);
        }

        #modalVerPersona .persona-valor {
            display: flex;
            align-items: center;
            min-height: 40px;
            width: 100%;
            padding: 10px 11px;
            border: 1px solid #d8dee8;
            background: #fff;
            color: #172033;
            border-radius: 8px;
            font-size: 13px;
            line-height: 1.4;
            overflow-wrap: anywhere;
        }

        #modalVerPersona .persona-valor a {
            color: #1769e0;
            font-weight: 600;
            text-decoration: none;
        }

        #modalVerPersona .persona-valor a:hover {
            text-decoration: underline;
        }

        .modal-eliminar {
            align-items: center !important;
            padding: 18px;
        }

        .modal-confirmacion {
            width: 100%;
            max-width: 430px;
            background: white;
            border-radius: 16px;
            padding: 30px;
            text-align: center;
            box-shadow: 0 25px 70px rgba(15, 23, 42, .30);
            border: 1px solid #e5eaf1;
        }

        .confirmacion-icono {
            width: 58px;
            height: 58px;
            margin: 0 auto 16px;
            border-radius: 50%;
            display: grid;
            place-items: center;
            background: #fff1f2;
            color: #dc2626;
        }

        .confirmacion-icono svg {
            width: 28px;
            height: 28px;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.8;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .modal-confirmacion h2 {
            margin: 0 0 8px;
            color: #172033;
            font-size: 20px;
        }

        .modal-confirmacion p {
            margin: 0;
            color: #64748b;
            font-size: 14px;
            line-height: 1.5;
        }

        .contrato-a-eliminar {
            margin: 17px 0 9px;
            padding: 10px 13px;
            background: #f8fafc;
            border: 1px solid #e5eaf1;
            border-radius: 9px;
            color: #334155;
            font-size: 13px;
            font-weight: 700;
        }

        .confirmacion-aviso {
            display: block;
            color: #991b1b;
            font-size: 11px;
            margin-bottom: 22px;
        }

        .confirmacion-botones {
            display: flex;
            justify-content: center;
            gap: 9px;
        }

        .confirmacion-botones .btn {
            min-width: 135px;
            height: 40px;
        }

        .btn-eliminar-confirmar {
            background: #dc2626;
            color: white;
            box-shadow: 0 4px 10px rgba(220,38,38,.16);
        }

        .btn-eliminar-confirmar:hover {
            background: #b91c1c;
            transform: translateY(-1px);
        }

        .detalle-grid {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .detalle-fila {
            display: grid;
            gap: 10px;
        }

        .detalle-fila-1 {
            grid-template-columns: 1fr;
        }

        .detalle-fila-2 {
            grid-template-columns: repeat(2, 1fr);
        }

        .detalle-fila-3 {
            grid-template-columns: repeat(3, 1fr);
        }

        .detalle-item {
            background: white;
            border: 1px solid #e5eaf1;
            border-radius: 10px;
            padding: 12px 13px;
            min-height: 62px;
        }

        .detalle-item span {
            display: block;
            color: #7a8799;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .35px;
            margin-bottom: 5px;
        }

        .detalle-item strong {
            color: #172033;
            font-size: 13px;
            font-weight: 650;
            word-break: break-word;
        }

        /* =====================================================
           MANTENIMIENTO DE PERSONAS
           ===================================================== */

        .btn-personas {
            background: white;
            color: #1769e0;
            border: 1px solid #cfd8e6;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            white-space: nowrap;
        }

        .btn-personas:hover {
            background: #f4f8ff;
            border-color: #b8cae6;
            transform: translateY(-1px);
        }

        .btn-personas svg {
            width: 16px;
            height: 16px;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.8;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .modal-personas-contenido {
            max-width: 980px;
        }

        .mantenimiento-barra {
            display: flex;
            gap: 10px;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 14px;
        }

        .mantenimiento-buscador {
            flex: 1;
            max-width: 420px;
            padding: 10px 12px;
            border: 1px solid #d8dee8;
            border-radius: 8px;
            font-size: 13px;
            outline: none;
        }

        .mantenimiento-buscador:focus {
            border-color: #1769e0;
            box-shadow: 0 0 0 3px rgba(23,105,224,.10);
        }

        .tabla-personas-contenedor {
            background: white;
            border: 1px solid #e5eaf1;
            border-radius: 11px;
            overflow-x: auto;
        }

        .tabla-personas {
            width: 100%;
            min-width: 760px;
            border-collapse: collapse;
        }

        .tabla-personas th {
            background: #f8fafc;
            padding: 11px 12px;
            text-align: left;
            font-size: 11px;
            color: #64748b;
            border-bottom: 1px solid #e7edf5;
        }

        .tabla-personas td {
            padding: 11px 12px;
            font-size: 12px;
            color: #334155;
            border-bottom: 1px solid #eef2f7;
        }

        .tabla-personas tr:last-child td {
            border-bottom: none;
        }

        .acciones-persona {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            width: 100%;
        }

        .tabla-personas th:last-child,
        .tabla-personas td:last-child {
            text-align: center;
        }

        .modal-persona-form {
            z-index: 1100;
        }

        /* Centra verticalmente el formulario de personas */
        .modal-persona-form.activo {
            align-items: center;
        }

        /* El formulario mantiene el encabezado y los botones visibles.
           Solo el contenido interno se desplaza cuando hay muchos campos. */
        .modal-persona-form .modal-contenido {
            display: flex;
            flex-direction: column;
            max-height: calc(100vh - 56px);
            overflow: hidden;
            border-radius: 18px;
        }

        .modal-persona-form #formPersona {
            display: flex;
            flex-direction: column;
            flex: 1 1 auto;
            min-height: 0;
            overflow: hidden;
        }

        .modal-persona-form .modal-header,
        .modal-persona-form .modal-footer {
            flex: 0 0 auto;
        }

        .modal-persona-form .modal-header {
            border-radius: 18px 18px 0 0;
        }

        .modal-persona-form .modal-footer {
            border-radius: 0 0 18px 18px;
        }

        .modal-persona-form .modal-body {
            flex: 1 1 auto;
            min-height: 0;
            max-height: none;
            overflow-y: auto;
            overscroll-behavior: contain;
        }

        .modal-persona-form #listaNacionalidades {
            top: calc(100% + 5px);
            bottom: auto;
            max-height: min(200px, 30vh);
        }

        @media (max-height: 620px) {
            .modal-persona-form.activo {
                align-items: flex-start;
            }
        }

        .persona-form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 14px;
        }

        .persona-form-grid .campo-completo {
            grid-column: 1 / -1;
        }

        .persona-items-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
            margin-top: 12px;
        }

        .persona-item-opcion {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            padding: 10px 12px;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            background: #fff;
            color: #334155;
            font-size: 13px;
            line-height: 1.4;
            cursor: pointer;
        }

        .persona-item-opcion:hover {
            border-color: #bca66a;
            background: #faf8f2;
        }

        .persona-item-opcion input {
            width: 16px;
            height: 16px;
            margin: 1px 0 0;
            flex: 0 0 auto;
            accent-color: #bca66a;
        }

        .persona-items-vacio {
            grid-column: 1 / -1;
            color: #64748b;
            font-size: 13px;
            padding: 10px 0;
        }

        .persona-lista-detalle {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
            min-height: 24px;
        }

        .persona-lista-detalle span {
            display: inline-flex;
            padding: 6px 10px;
            border-radius: 8px;
            background: #f1f5f9;
            color: #334155;
            font-size: 13px;
        }

        /* =====================================================
           MANTENIMIENTO DE PERSONAS EN LA PÁGINA PRINCIPAL
           ===================================================== */

        .personas-panel {
            background: white;
            border: 1px solid #e5ebf3;
            border-radius: 14px;
            margin-bottom: 18px;
            padding: 0 14px 14px;
            box-shadow: 0 5px 18px rgba(15, 43, 78, .05);
        }

        .personas-panel .mantenimiento-barra {
            padding: 15px 0 13px;
            margin-bottom: 0;
        }

        .personas-panel .mantenimiento-buscador {
            width: 340px;
            max-width: 100%;
            background: #fbfcfe;
        }

        .personas-panel .tabla-personas-contenedor {
            border-radius: 10px;
        }

        .personas-panel .tabla-personas {
            min-width: 0;
        }

        .personas-panel .tabla-personas th:nth-child(1),
        .personas-panel .tabla-personas td:nth-child(1) { width: 9%; }

        .personas-panel .tabla-personas th:nth-child(2),
        .personas-panel .tabla-personas td:nth-child(2) { width: 22%; }

        .personas-panel .tabla-personas th:nth-child(3),
        .personas-panel .tabla-personas td:nth-child(3) { width: 34%; }

        .personas-panel .tabla-personas th:nth-child(4),
        .personas-panel .tabla-personas td:nth-child(4) { width: 20%; }

        .personas-panel .tabla-personas th:nth-child(5),
        .personas-panel .tabla-personas td:nth-child(5) { width: 15%; }

        .personas-toggle {
            width: 100%;
            border: none;
            background: transparent;
            padding: 15px 0 13px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            cursor: pointer;
            text-align: left;
            color: inherit;
        }

        .personas-toggle:hover {
            background: #fbfdff;
        }

        .personas-toggle-izq {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .personas-toggle-icono {
            width: 30px;
            height: 30px;
            border-radius: 8px;
            display: grid;
            place-items: center;
            background: #eef5ff;
            color: #1769e0;
            flex-shrink: 0;
        }

        .personas-toggle-icono svg {
            width: 16px;
            height: 16px;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.8;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .personas-toggle-flecha {
            width: 30px;
            height: 30px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            display: grid;
            place-items: center;
            color: #64748b;
            transition: transform .2s ease, background .2s ease;
            flex-shrink: 0;
        }

        .personas-toggle-flecha svg {
            width: 15px;
            height: 15px;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.8;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .personas-panel.personas-cerrado .personas-toggle-flecha {
            transform: rotate(-90deg);
        }

        .personas-contenido {
            transition: max-height .25s ease, opacity .2s ease;
            overflow: hidden;
            max-height: 900px;
            opacity: 1;
        }

        .personas-panel.personas-cerrado .personas-contenido {
            max-height: 0;
            opacity: 0;
        }

        .personas-vacio {
            text-align: center;
            padding: 38px 20px;
            color: #64748b;
        }

        /* Centro de notificaciones */
        .centro-notificaciones {
            background: #fff;
            border: 1px solid #e5ebf3;
            border-radius: 14px;
            padding: 18px;
            margin: 0 0 22px;
            box-shadow: 0 5px 18px rgba(15, 43, 78, .05);
        }
        .centro-notificaciones-cabecera {
            display: block;
            margin-bottom: 14px;
        }
        .centro-notificaciones-toggle {
            appearance: none;
            border: 0;
            background: transparent;
            color: inherit;
            font: inherit;
            width: 100%;
            margin: 0;
            padding: 0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            text-align: left;
            cursor: pointer;
        }
        .centro-notificaciones-toggle:focus-visible {
            outline: 3px solid rgba(23, 105, 224, .35);
            outline-offset: 5px;
            border-radius: 8px;
        }
        .centro-notificaciones-lado-derecho {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
            flex: 0 0 auto;
        }
        .centro-notificaciones-flecha {
            display: grid;
            place-items: center;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: #f1f5f9;
            color: #475569;
            flex: 0 0 auto;
        }
        .centro-notificaciones-flecha svg {
            display: block;
            width: 16px;
            height: 16px;
            fill: none;
            stroke: currentColor;
            stroke-width: 2.2;
            stroke-linecap: round;
            stroke-linejoin: round;
            transition: transform .2s ease;
        }
        .centro-notificaciones-titulo { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .centro-notificaciones-icono {
            width: 42px; height: 42px; border-radius: 11px; display: grid; place-items: center;
            flex: 0 0 auto; color: #1769e0; background: #e8f1ff;
        }
        .centro-notificaciones-icono svg { width: 21px; height: 21px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
        .centro-notificaciones h2 { margin: 0; color: #172033; font-size: 17px; }
        .centro-notificaciones-cabecera p { margin: 4px 0 0; color: #748094; font-size: 12px; }
        .centro-notificaciones-h2 {
            display: block;
            margin: 0;
            color: #172033;
            font-size: 17px;
            font-weight: 700;
        }
        .centro-notificaciones-subtitulo {
            display: block;
            margin: 4px 0 0;
            color: #748094;
            font-size: 12px;
            font-weight: 400;
        }
        .centro-notificaciones-total { background: #edf4ff; color: #1759b5; border-radius: 999px; padding: 7px 11px; font-size: 11px; font-weight: 800; white-space: nowrap; }
        .centro-notificaciones-contenido { display: block; }
        .centro-notificaciones.centro-notificaciones-cerrado .centro-notificaciones-contenido { display: none; }
        .centro-notificaciones.centro-notificaciones-cerrado .centro-notificaciones-cabecera { margin-bottom: 0; }
        .centro-notificaciones.centro-notificaciones-cerrado .centro-notificaciones-flecha svg { transform: rotate(-90deg); }
        .lista-notificaciones { display: flex; flex-direction: column; gap: 10px; }
        .notificacion-item { display: flex; gap: 12px; padding: 13px 14px; border: 1px solid #e5ebf3; border-left: 4px solid #d39a25; border-radius: 10px; background: #fffdf7; }
        .notificacion-proxima { border-left-color: #d39a25; background: #fffdf7; }
        .notificacion-cercana { border-left-color: #ed8b23; background: #fffaf4; }
        .notificacion-critica { border-left-color: #df6b32; background: #fff8f3; }
        .notificacion-vencida { border-left-color: #dc2626; background: #fff7f7; }
        .notificacion-marca { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; background: rgba(255,255,255,.8); border: 1px solid rgba(100,116,139,.18); color: #9a6700; font-size: 15px; font-weight: 900; flex: 0 0 auto; }
        .notificacion-vencida .notificacion-marca { color: #dc2626; }
        .notificacion-critica .notificacion-marca { color: #c2410c; }
        .notificacion-contenido { flex: 1; min-width: 0; }
        .notificacion-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 4px; }
        .notificacion-estado { display: inline-flex; align-items: center; border-radius: 999px; padding: 3px 7px; font-size: 9px; font-weight: 800; letter-spacing: .2px; }
        .notificacion-estado-nueva { background: #dbeafe; color: #1d4ed8; }
        .notificacion-estado-leida { background: #eef2f7; color: #64748b; }
        .notificacion-leida-item { border-left-color: #cbd5e1; }
        .notificacion-etiqueta { font-size: 10px; text-transform: uppercase; letter-spacing: .35px; font-weight: 800; color: #7c5b16; }
        .notificacion-vencida .notificacion-etiqueta { color: #b91c1c; }
        .notificacion-critica .notificacion-etiqueta { color: #c2410c; }
        .notificacion-id { color: #64748b; font-size: 11px; font-weight: 700; }
        .notificacion-contenido p { margin: 0; color: #263449; font-size: 13px; line-height: 1.5; }
        .notificacion-pie { display: flex; flex-wrap: wrap; gap: 5px 18px; margin-top: 7px; color: #748094; font-size: 10px; }
        .notificaciones-vacias { display: flex; align-items: flex-start; gap: 12px; padding: 18px; border: 1px dashed #d7e0eb; border-radius: 10px; background: #f8fafc; }
        .notificaciones-vacias > span { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 50%; background: #e8f8ee; color: #15803d; font-weight: 900; flex: 0 0 auto; }
        .notificaciones-vacias strong { color: #263449; font-size: 13px; }
        .notificaciones-vacias p { margin: 4px 0 0; color: #748094; font-size: 12px; line-height: 1.5; }

        @media (max-width: 1000px) {
            .resumen {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 800px) {

            .campo-ultimo-centrado {
                width: 100%;
                justify-self: stretch;
            }

            .encabezado { align-items: flex-start; }
            .barra-controles { width: 100%; }
            .buscador-wrap { flex: 1; width: auto; }

            .grid {
                grid-template-columns: 1fr;
            }

            .detalle-fila-2,
            .detalle-fila-3 {
                grid-template-columns: 1fr;
            }

            .checkboxes {
                grid-template-columns: 1fr;
            }

            .modal {
                padding: 12px 8px;
            }

            .modal-body {
                padding: 13px;
                max-height: calc(100vh - 170px);
            }

            .modal-header {
                padding: 16px;
            }

            .modal-titulo-icono {
                width: 38px;
                height: 38px;
            }

            .seccion {
                padding: 15px;
            }

            .modal-footer {
                padding: 12px 13px;
            }

            .modal-footer .btn {
                min-width: 110px;
            }

            .barra {
                flex-direction: column;
                align-items: stretch;
            }

            .barra-controles {
                flex-direction: column;
                align-items: stretch;
            }

            .barra-controles .btn-nuevo { justify-content: center; }

            .resumen {
                grid-template-columns: 1fr;
            }

            .centro-notificaciones { padding: 13px; }
            .centro-notificaciones-cabecera { align-items: flex-start; }
            .centro-notificaciones-total { margin-left: auto; }
            .notificacion-item { padding: 11px; }
            .notificacion-pie { flex-direction: column; gap: 4px; }

            .buscador {
                width: 100%;
            }

            .mantenimiento-barra {
                flex-direction: column;
                align-items: stretch;
            }

            .personas-panel .mantenimiento-barra {
                gap: 10px;
            }

            .personas-panel .barra-controles {
                width: 100%;
                flex-direction: column;
                align-items: stretch;
            }

            .personas-panel .mantenimiento-buscador {
                width: 100%;
                max-width: none;
            }

            .personas-panel .barra-controles .btn-nuevo {
                justify-content: center;
            }

            .mantenimiento-buscador {
                max-width: none;
            }

            .persona-form-grid {
                grid-template-columns: 1fr;
            }

            .persona-form-grid .campo-completo {
                grid-column: auto;
            }

            .persona-items-grid {
                grid-template-columns: 1fr;
            }

        }

    </style>

</head>

<body>

<div class="contenedor">

    <div class="encabezado">
        <div class="encabezado-izq">
            <div class="logo-sistema">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3.5h8.5L19 8v12.5H6z"/><path d="M14 3.5V8h5M9 12h6M9 15.5h6M9 9h2"/></svg>
            </div>
            <div>
                <h1>Gestión de Contratos</h1>
                <p>Administración y seguimiento de contratos</p>
            </div>
        </div>
    </div>

    <!-- =====================================================
         MANTENIMIENTO DE PERSONAS - VISTA PRINCIPAL
         ===================================================== -->
    <div class="personas-panel <?= $personasAbiertas ? "" : "personas-cerrado" ?>" id="panelPersonasPagina">
        <button type="button" class="personas-toggle" id="togglePersonasPagina" aria-expanded="<?= $personasAbiertas ? "true" : "false" ?>" aria-controls="contenidoPersonasPagina">
            <span class="personas-toggle-izq">
                <span class="personas-toggle-icono" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3.8 19c.8-3.1 2.6-4.7 5.2-4.7s4.4 1.6 5.2 4.7M16 8h5M18.5 5.5v5"/></svg>
                </span>
                <span class="barra-titulo">
                    <span style="display:block; font-size:17px; font-weight:700; color:#1c2940;">Personas</span>
                    <span style="display:block; margin-top:3px; color:#8793a5; font-size:11px;">Administración de las personas de la empresa</span>
                </span>
            </span>
            <span class="personas-toggle-flecha" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg>
            </span>
        </button>

        <div class="personas-contenido" id="contenidoPersonasPagina">
            <div class="mantenimiento-barra">
                <div></div>
                <div class="barra-controles">
                    <input
                        type="text"
                        id="buscadorPersonasPagina"
                        class="mantenimiento-buscador"
                        placeholder="Buscar por nombre o identificación..."
                        autocomplete="off"
                    >

                    <button type="button" class="btn btn-nuevo" onclick="nuevaPersona()">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                        Nueva persona
                    </button>
                </div>
            </div>

            <div class="tabla-personas-contenedor">
            <table class="tabla-personas" id="tablaPersonasPagina">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Identificación</th>
                        <th>Nombre</th>
                        <th>Nacionalidad</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody id="cuerpoTablaPersonasPagina"></tbody>
            </table>
            </div>
        </div>
    </div>

    <div class="resumen">

        <div class="tarjeta-resumen">
            <div class="icono-resumen icono-total"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3.5h8.5L19 8v12.5H6z"/><path d="M14 3.5V8h5M9 12h6M9 15.5h6"/></svg></div>
            <div>
                <div class="resumen-label">Total de contratos</div>
                <div class="resumen-numero"><?= $totalContratos ?></div>
            </div>
        </div>

        <div class="tarjeta-resumen">
            <div class="icono-resumen icono-vigente"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="m8.5 12 2.3 2.3 4.8-5"/></svg></div>
            <div>
                <div class="resumen-label">Vigentes</div>
                <div class="resumen-numero"><?= $vigentes ?></div>
            </div>
        </div>

        <div class="tarjeta-resumen">
            <div class="icono-resumen icono-proximo"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/></svg></div>
            <div>
                <div class="resumen-label">Por vencer</div>
                <div class="resumen-numero"><?= $porVencer ?></div>
            </div>
        </div>

        <div class="tarjeta-resumen">
            <div class="icono-resumen icono-vencido"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5v5M12 16.2v.2"/></svg></div>
            <div>
                <div class="resumen-label">Vencidos</div>
                <div class="resumen-numero"><?= $vencidos ?></div>
            </div>
        </div>

    </div>

    <!-- CENTRO DE NOTIFICACIONES: se puede contraer; no envía correos todavía -->
    <section class="centro-notificaciones" aria-labelledby="tituloCentroNotificaciones" id="centroNotificaciones">
        <div class="centro-notificaciones-cabecera">
            <button type="button"
                    class="centro-notificaciones-toggle"
                    id="toggleCentroNotificaciones"
                    aria-expanded="true"
                    aria-controls="contenidoCentroNotificaciones">
                <span class="centro-notificaciones-titulo">
                    <span class="centro-notificaciones-icono" aria-hidden="true">
                        <svg viewBox="0 0 24 24"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
                    </span>
                    <span>
                        <span class="centro-notificaciones-h2" id="tituloCentroNotificaciones">Centro de notificaciones</span>
                        <span class="centro-notificaciones-subtitulo">Alertas desde 30 días antes · <?= $correoGmailConfigurado ? 'Gmail configurado' : 'Gmail pendiente de configurar' ?> · destino: contratosp2026@gmail.com</span>
                    </span>
                </span>
                <span class="centro-notificaciones-lado-derecho">
                    <span class="centro-notificaciones-total" id="contadorCentroNotificaciones" data-total="<?= $cantidadNotificacionesNoLeidas ?>"><?= $cantidadNotificacionesNoLeidas > 0 ? $cantidadNotificacionesNoLeidas . ' reciente' . ($cantidadNotificacionesNoLeidas === 1 ? '' : 's') : 'Sin recientes' ?></span>
                    <span class="centro-notificaciones-flecha" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></span>
                </span>
            </button>
        </div>

        <div class="centro-notificaciones-contenido" id="contenidoCentroNotificaciones">
        <?php if (count($notificaciones) > 0): ?>
            <div class="lista-notificaciones">
                <?php foreach ($notificaciones as $notificacion): ?>
                    <?php
                        $tipoNotificacion = $notificacion['Tipo_Notificacion'] ?? '';
                        $claseNotificacion = 'notificacion-proxima';
                        $etiquetaNotificacion = 'Próximo a vencer';
                        if ($tipoNotificacion === 'vencido') {
                            $claseNotificacion = 'notificacion-vencida';
                            $etiquetaNotificacion = 'Contrato vencido';
                        } elseif ($tipoNotificacion === 'vence_hoy' || $tipoNotificacion === '1_dia') {
                            $claseNotificacion = 'notificacion-critica';
                            $etiquetaNotificacion = $tipoNotificacion === 'vence_hoy' ? 'Vence hoy' : 'Queda 1 día';
                        } elseif ($tipoNotificacion === '5_dias') {
                            $claseNotificacion = 'notificacion-cercana';
                            $etiquetaNotificacion = 'Aviso de 5 días';
                        } elseif ($tipoNotificacion === '15_dias') {
                            $claseNotificacion = 'notificacion-proxima';
                            $etiquetaNotificacion = 'Aviso de 15 días';
                        } elseif ($tipoNotificacion === '30_dias') {
                            $claseNotificacion = 'notificacion-proxima';
                            $etiquetaNotificacion = 'Próximo a vencer';
                        }
                    ?>
                    <?php $notificacionLeida = !empty($notificacion['Leida']); ?>
                    <article class="notificacion-item <?= $claseNotificacion ?> <?= $notificacionLeida ? 'notificacion-leida-item' : 'notificacion-no-leida-item' ?>" data-leida="<?= $notificacionLeida ? '1' : '0' ?>" data-clave-notificacion="<?= htmlspecialchars($notificacion['Clave_Notificacion'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                        <div class="notificacion-marca" aria-hidden="true">
                            <?php if ($tipoNotificacion === 'vencido'): ?>!
                            <?php elseif ($tipoNotificacion === 'vence_hoy' || $tipoNotificacion === '1_dia'): ?>!
                            <?php else: ?>⏱
                            <?php endif; ?>
                        </div>
                        <div class="notificacion-contenido">
                            <div class="notificacion-meta">
                                <span class="notificacion-etiqueta"><?= htmlspecialchars($etiquetaNotificacion) ?></span>
                                <span class="notificacion-id">Contrato #<?= (int)$notificacion['Id_Contratos'] ?></span>
                                <span class="notificacion-estado <?= $notificacionLeida ? 'notificacion-estado-leida' : 'notificacion-estado-nueva' ?>" data-estado-notificacion><?= $notificacionLeida ? 'Leída' : 'Nueva' ?></span>
                            </div>
                            <p><?= htmlspecialchars($notificacion['Mensaje'] ?? '') ?></p>
                            <div class="notificacion-pie">
                                <span>Generada: <?= !empty($notificacion['Fecha_Creacion']) ? date('d/m/Y', strtotime($notificacion['Fecha_Creacion'])) : '—' ?></span>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="notificaciones-vacias">
                <span aria-hidden="true">✓</span>
                <div>
                    <strong>No hay alertas de vencimiento por ahora.</strong>
                    <p>Cuando un contrato entre en los 30 días previos a su renovación, aparecerá aquí. También se mostrarán avisos a 15, 5 y 1 día, el día del vencimiento y después de vencer.</p>
                </div>
            </div>
        <?php endif; ?>
        </div>
    </section>

    <?php if ($mensaje): ?>

        <div class="mensaje">
            <?= htmlspecialchars($mensaje) ?>
        </div>

    <?php endif; ?>


    <?php if ($error): ?>

        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php endif; ?>


    <div class="barra">
        <div class="barra-titulo">
            <div>
                <h2>Contratos</h2>
                <span>Listado y seguimiento de contratos registrados</span>
            </div>
        </div>

        <div class="barra-controles">
            <div class="buscador-wrap">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/></svg>
                <input
                    type="text"
                    id="buscador"
                    class="buscador"
                    placeholder="Buscar contrato o persona..."
                >
            </div>

            <button type="button" class="btn btn-nuevo" onclick="nuevoContrato()">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Nuevo contrato
            </button>
        </div>
    </div>


    <div class="tabla-contenedor">

        <table id="tablaContratos">

            <thead>

                <tr>
                    <th>ID</th>
                    <th>Persona</th>
                    <th>Salario</th>
                    <th>Fecha Inicial</th>
                    <th>Vigencia</th>
                    <th>Renovación</th>
                    <th>Estado</th>
                    <th>Acciones</th>
                </tr>

            </thead>

            <tbody>

            <?php if (count($contratos) > 0): ?>

                <?php foreach ($contratos as $contrato): ?>

                    <?php
                        $estadoTexto = 'Vigente';
                        $estadoClase = 'estado-vigente';
                        $diasRestantes = null;

                        if (!empty($contrato['Prox_Renovacion'])) {
                            $hoy = new DateTime('today');
                            $fechaEstado = new DateTime($contrato['Prox_Renovacion']);
                            $diasRestantes = (int)$hoy->diff($fechaEstado)->format('%r%a');

                            if ($diasRestantes < 0) {
                                $estadoTexto = 'Vencido';
                                $estadoClase = 'estado-vencido';
                            } elseif ($diasRestantes <= 30) {
                                $estadoTexto = 'Por vencer';
                                $estadoClase = 'estado-proximo';
                            }
                        }
                    ?>

                    <tr>

                        <td>
                            #<?= (int)$contrato["Id_Contratos"] ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($contrato["Persona_Nombre"] ?? "Sin persona") ?>
                        </td>

                        <td>
                            $<?= number_format($contrato["Salario"], 2) ?>
                        </td>

                        <td>
                            <?= !empty($contrato["Fecha_Inicial"]) ? date('d/m/Y', strtotime($contrato["Fecha_Inicial"])) : '—' ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($contrato["Vigencia"] ?? '') ?> meses
                        </td>

                        <td>
                            <div class="renovacion-tabla">
                                <strong>
                                    <?= !empty($contrato["Prox_Renovacion"]) ? date('d/m/Y', strtotime($contrato["Prox_Renovacion"])) : '—' ?>
                                </strong>
                                <?php if ($diasRestantes !== null): ?>
                                    <span>
                                        <?php if ($diasRestantes < 0): ?>
                                            Vencido hace <?= abs($diasRestantes) ?> <?= abs($diasRestantes) === 1 ? 'día' : 'días' ?>
                                        <?php elseif ($diasRestantes === 0): ?>
                                            Vence hoy
                                        <?php elseif ($diasRestantes === 1): ?>
                                            1 día restante
                                        <?php else: ?>
                                            <?= $diasRestantes ?> días restantes
                                        <?php endif; ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </td>

                        <td>
                            <span class="estado <?= $estadoClase ?>">
                                <?= $estadoTexto ?>
                            </span>
                        </td>

                        <td>
                            <div class="acciones">
                                <button type="button" class="btn-accion btn-ver" data-id="<?= $contrato['Id_Contratos'] ?>" title="Ver contrato" aria-label="Ver contrato">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3.5 12s3.2-5 8.5-5 8.5 5 8.5 5-3.2 5-8.5 5-8.5-5-8.5-5Z"/><circle cx="12" cy="12" r="2.2"/></svg>
                                </button>
                                <button type="button" class="btn-accion btn-editar" data-id="<?= $contrato['Id_Contratos'] ?>" title="Editar contrato" aria-label="Editar contrato">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16.5-.8 4.3 4.3-.8L18 9.5 14.5 6z"/><path d="m13.5 7 3.5 3.5M19 3.5l1.5 1.5a1.4 1.4 0 0 1 0 2L19 8.5 15.5 5 17 3.5a1.4 1.4 0 0 1 2 0Z"/></svg>
                                </button>
                                <button type="button" class="btn-accion btn-eliminar" data-id="<?= $contrato['Id_Contratos'] ?>" title="Eliminar contrato" aria-label="Eliminar contrato">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M9 7V4.5h6V7M7.5 7l.7 12.5h7.6L16.5 7M10 10.5v6M14 10.5v6"/></svg>
                                </button>
                            </div>
                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php else: ?>

                <tr>
                    <td colspan="5" style="text-align:center; padding:45px 30px; color:#64748b;">
                        No hay contratos registrados.
                    </td>
                </tr>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>


<!-- =====================================================
     MODAL MANTENIMIENTO DE PERSONAS
     ===================================================== -->

<div id="modalPersonas" class="modal">
    <div class="modal-contenido modal-personas-contenido">

        <div class="modal-header">
            <div class="modal-titulo">
                <div class="modal-titulo-icono" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="9" cy="8" r="3"/>
                        <path d="M3.8 19c.8-3.1 2.6-4.7 5.2-4.7s4.4 1.6 5.2 4.7"/>
                        <path d="M16 5.5a2.5 2.5 0 0 1 0 5M16.2 14.5c2.2.3 3.7 1.8 4.5 4.5"/>
                    </svg>
                </div>
                <div>
                    <h2>Mantenimiento de personas</h2>
                    <p class="modal-subtitulo">Administración de las personas de la empresa</p>
                </div>
            </div>
            <button type="button" class="cerrar" onclick="cerrarMantenimientoPersonas()" aria-label="Cerrar">×</button>
        </div>

        <div class="modal-body">
            <div class="mantenimiento-barra">
                <input type="text" id="buscadorPersonas" class="mantenimiento-buscador" placeholder="Buscar por nombre o identificación..." autocomplete="off">
                <button type="button" class="btn btn-nuevo" onclick="nuevaPersona()">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    Nueva persona
                </button>
            </div>

            <div class="tabla-personas-contenedor">
                <table class="tabla-personas" id="tablaPersonas">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Identificación</th>
                            <th>Nombre</th>
                            <th>Nacionalidad</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody id="cuerpoTablaPersonas"></tbody>
                </table>
            </div>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-cancelar" onclick="cerrarMantenimientoPersonas()">Cerrar</button>
        </div>
    </div>
</div>

<!-- =====================================================
     MODAL NUEVA / EDITAR PERSONA
     ===================================================== -->

<div id="modalPersonaForm" class="modal modal-persona-form">
    <div class="modal-contenido" style="max-width: 650px;">
        <div class="modal-header">
            <div class="modal-titulo">
                <div class="modal-titulo-icono" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="9" cy="8" r="3"/>
                        <path d="M3.8 19c.8-3.1 2.6-4.7 5.2-4.7s4.4 1.6 5.2 4.7"/>
                        <path d="M16 8h5M18.5 5.5v5"/>
                    </svg>
                </div>
                <div>
                    <h2 id="tituloModalPersona">Nueva persona</h2>
                    <p class="modal-subtitulo" id="subtituloModalPersona">Complete la información de la persona</p>
                </div>
            </div>
            <button type="button" class="cerrar" onclick="cerrarModalPersonaForm()" aria-label="Cerrar">×</button>
        </div>

        <form method="POST" id="formPersona">
            <input type="hidden" name="accion" id="accionPersona" value="guardar_persona">
            <input type="hidden" name="id_Persona_mantenimiento" id="idPersonaMantenimiento">

            <div class="modal-body">
                <div class="seccion">
                    <h3>Información personal</h3>
                    <div class="persona-form-grid">
                        <div class="campo">
                            <label>Identificación</label>
                            <input type="text" name="Identificacion" id="personaIdentificacion" maxlength="20" required>
                        </div>
                        <div class="campo">
                            <label>Nombre</label>
                            <input type="text" name="Nombre" id="personaNombre" maxlength="50" required>
                        </div>
                        <div class="campo campo-completo">
                            <label>Nacionalidad</label>
                            <div class="item-autocomplete" id="nacionalidadAutocomplete">
                                <input type="text" id="personaNacBusqueda" class="item-busqueda" autocomplete="off" placeholder="Seleccione una nacionalidad...">
                                <input type="hidden" name="Nac_a" id="personaNacA">
                                <input type="hidden" name="Nac_b" id="personaNacB">
                                <input type="hidden" name="Nac_c" id="personaNacC">
                                <div id="listaNacionalidades" class="lista-items"></div>
                            </div>
                        </div>
                        <div class="campo">
                            <label for="personaNumeroContacto">Número de contacto</label>
                            <input type="text" name="Numero_Contacto" id="personaNumeroContacto" maxlength="30">
                        </div>
                        <div class="campo">
                            <label for="personaCorreoNovaComp">Correo NovaComp</label>
                            <input type="email" name="Correo_NovaComp" id="personaCorreoNovaComp" maxlength="150">
                        </div>
                        <div class="campo">
                            <label for="personaCorreoBanco">Correo Banco</label>
                            <input type="email" name="Correo_Banco" id="personaCorreoBanco" maxlength="150">
                        </div>
                        <div class="campo">
                            <label for="personaCorreoPersonal">Correo personal</label>
                            <input type="email" name="Correo_Personal" id="personaCorreoPersonal" maxlength="150">
                        </div>
                        <div class="campo campo-completo">
                            <label for="personaTranscrip">Transcrip (enlace web)</label>
                            <input type="url" name="Transcrip" id="personaTranscrip" maxlength="500" placeholder="https://...">
                        </div>
                        <div class="campo">
                            <label for="personaFechaIngreso">Fecha de ingreso</label>
                            <input type="date" name="Fecha_Ingreso" id="personaFechaIngreso">
                        </div>
                        <div class="campo">
                            <label for="personaApostillado">Apostillado</label>
                            <select name="Apostillado" id="personaApostillado">
                                <option value="">Seleccione...</option>
                                <option value="SI">Sí</option>
                                <option value="NO">No</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="seccion">
                    <h3>Cursos</h3>
                    <p class="modal-subtitulo">Seleccione los cursos que ha completado la persona.</p>
                    <div id="listaCursosPersona" class="persona-items-grid"></div>
                </div>

                <div class="seccion">
                    <h3>Certificaciones</h3>
                    <p class="modal-subtitulo">Seleccione las certificaciones que posee la persona.</p>
                    <div id="listaCertificacionesPersona" class="persona-items-grid"></div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-cancelar" onclick="cerrarModalPersonaForm()">Cancelar</button>
                <button type="submit" class="btn btn-guardar"><span id="textoBotonPersona">Guardar persona</span></button>
            </div>
        </form>
    </div>
</div>

<!-- =====================================================
     MODAL NUEVO CONTRATO
     ===================================================== -->

<div id="modalContrato" class="modal">

    <div class="modal-contenido">

        <div class="modal-header">

            <div class="modal-titulo">
                <div class="modal-titulo-icono" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                        <path d="M14 2v6h6"/>
                        <path d="M8 13h8M8 17h5"/>
                    </svg>
                </div>
                <div>
                    <h2 id="tituloModalContrato">Nuevo contrato</h2>
                    <p class="modal-subtitulo" id="subtituloModalContrato">Complete la información para registrar el contrato</p>
                </div>
            </div>

            <button
                type="button"
                class="cerrar"
                onclick="cerrarModal()"
                aria-label="Cerrar"
            >
                ×
            </button>

        </div>


        <form method="POST" id="formContrato">

            <input type="hidden" name="accion" id="accionContrato" value="guardar">
            <input type="hidden" name="Id_Contratos" id="Id_Contratos">


            <div class="modal-body">


                <!-- INFORMACIÓN GENERAL -->

                <div class="seccion">

                    <h3>Información general</h3>

                    <div class="grid grid-dos">

                        <div class="campo campo-persona">
                            <label>Persona</label>
                            <div class="persona-autocomplete">
                                <input
                                    type="text"
                                    id="personaBusqueda"
                                    autocomplete="off"
                                    placeholder="Seleccione una persona..."
                                    required
                                >
                                <input type="hidden" name="id_Persona" id="id_Persona">
                                <div id="listaPersonas" class="lista-personas"></div>
                            </div>
                        </div>

                        <div class="campo">
                            <label>Sociedad</label>
                            <div class="item-autocomplete" data-item-campo="Sociedad">
                                <input type="text" id="Sociedad_busqueda" class="item-busqueda" data-item-campo="Sociedad" autocomplete="off" placeholder="Seleccione una sociedad..." required>
                                <input type="hidden" name="Sociedad_a" id="Sociedad_a">
                                <input type="hidden" name="Sociedad_b" id="Sociedad_b">
                                <input type="hidden" name="Sociedad_c" id="Sociedad_c">
                                <div id="listaItems_Sociedad" class="lista-items"></div>
                            </div>
                        </div>

                        <div class="campo">
                            <label>Tipo Persona</label>
                            <div class="item-autocomplete" data-item-campo="Tipo_Persona">
                                <input type="text" id="Tipo_Persona_busqueda" class="item-busqueda" data-item-campo="Tipo_Persona" autocomplete="off" placeholder="Seleccione un tipo de persona..." required>
                                <input type="hidden" name="Tipo_Persona_a" id="Tipo_Persona_a">
                                <input type="hidden" name="Tipo_Persona_b" id="Tipo_Persona_b">
                                <input type="hidden" name="Tipo_Persona_c" id="Tipo_Persona_c">
                                <div id="listaItems_Tipo_Persona" class="lista-items"></div>
                            </div>
                        </div>

                        <div class="campo">
                            <label>Unidad</label>
                            <div class="item-autocomplete" data-item-campo="Unidad">
                                <input type="text" id="Unidad_busqueda" class="item-busqueda" data-item-campo="Unidad" autocomplete="off" placeholder="Seleccione una unidad..." required>
                                <input type="hidden" name="Unidad_a" id="Unidad_a">
                                <input type="hidden" name="Unidad_b" id="Unidad_b">
                                <input type="hidden" name="Unidad_c" id="Unidad_c">
                                <div id="listaItems_Unidad" class="lista-items"></div>
                            </div>
                        </div>

                        <div class="campo">
                            <label>Cliente</label>
                            <div class="item-autocomplete" data-item-campo="Cliente">
                                <input type="text" id="Cliente_busqueda" class="item-busqueda" data-item-campo="Cliente" autocomplete="off" placeholder="Seleccione un cliente..." required>
                                <input type="hidden" name="Cliente_a" id="Cliente_a">
                                <input type="hidden" name="Cliente_b" id="Cliente_b">
                                <input type="hidden" name="Cliente_c" id="Cliente_c">
                                <div id="listaItems_Cliente" class="lista-items"></div>
                            </div>
                        </div>

                        <div class="campo campo-ultimo-centrado">
                            <label>DM</label>
                            <div class="item-autocomplete" data-item-campo="Dm">
                                <input type="text" id="Dm_busqueda" class="item-busqueda" data-item-campo="Dm" autocomplete="off" placeholder="Seleccione un responsable..." required>
                                <input type="hidden" name="Dm_a" id="Dm_a">
                                <input type="hidden" name="Dm_b" id="Dm_b">
                                <input type="hidden" name="Dm_c" id="Dm_c">
                                <div id="listaItems_Dm" class="lista-items"></div>
                            </div>
                        </div>

                    </div>

                </div>


                <!-- DURACIÓN -->

                <div class="seccion">

                    <h3>Duración del contrato</h3>

                    <div class="grid">

                        <div class="campo">

                            <label>Salario</label>

                            <input
                                type="number"
                                name="Salario"
                                step="0.01"
                                required
                            >

                        </div>


                        <div class="campo">

                            <label>Fecha inicial</label>

                            <input
                                type="date"
                                name="Fecha_Inicial"
                                id="Fecha_Inicial"
                                required
                            >

                        </div>


                        <div class="campo">

                            <label>Vigencia (meses)</label>

                            <input
                                type="number"
                                name="Vigencia"
                                id="Vigencia"
                                min="1"
                            >

                        </div>

                    </div>


                    <div class="renovacion" style="margin-top:15px;">

                        <div class="campo">

                            <label>Próxima renovación</label>

                            <input
                                type="date"
                                name="Prox_Renovacion"
                                id="Prox_Renovacion"
                                readonly
                            >

                        </div>

                    </div>

                    <div class="campo" style="margin-top:15px;">

                        <label>Detalles</label>

                        <textarea
                            name="Detalles"
                            maxlength="200"
                        ></textarea>

                    </div>

                </div>


                <!-- DÍAS Y FERIADOS -->

                <div class="seccion">

                    <h3>Días y feriados</h3>

                    <div class="grid grid-dos">

                        <div class="campo">

                            <label>Días libres</label>

                            <input
                                type="number"
                                name="Dias_libres"
                                required
                            >

                        </div>

                        <div class="campo">
                            <label>Feriados</label>
                            <div class="item-autocomplete" data-item-campo="Feriados">
                                <input type="text" id="Feriados_busqueda" class="item-busqueda" data-item-campo="Feriados" autocomplete="off" placeholder="Seleccione un feriado..." required>
                                <input type="hidden" name="Feriados_a" id="Feriados_a">
                                <input type="hidden" name="Feriados_b" id="Feriados_b">
                                <input type="hidden" name="Feriados_c" id="Feriados_c">
                                <div id="listaItems_Feriados" class="lista-items"></div>
                            </div>
                        </div>

                    </div>

                </div>


                <!-- BENEFICIOS -->

                <div class="seccion">

                    <h3>Beneficios</h3>

                    <div class="checkboxes">

                        <label class="checkbox">

                            <input
                                type="checkbox"
                                name="Bono_Aguinaldo"
                            >

                            Bono Aguinaldo

                        </label>


                        <label class="checkbox">

                            <input
                                type="checkbox"
                                name="Bono_Wellness"
                            >

                            Bono Wellness

                        </label>


                        <label class="checkbox">

                            <input
                                type="checkbox"
                                name="Alquiler"
                            >

                            Alquiler

                        </label>

                    </div>

                </div>


                <!-- ESTADOS E IMPUESTOS -->

                <div class="seccion">

                    <h3>Estados e impuestos</h3>

                    <div class="grid grid-dos">

                        <div class="campo">
                            <label>Estado</label>
                            <div class="item-autocomplete" data-item-campo="Estado">
                                <input type="text" id="Estado_busqueda" class="item-busqueda" data-item-campo="Estado" autocomplete="off" placeholder="Seleccione un estado...">
                                <input type="hidden" name="Estado_a" id="Estado_a">
                                <input type="hidden" name="Estado_b" id="Estado_b">
                                <input type="hidden" name="Estado_c" id="Estado_c">
                                <div id="listaItems_Estado" class="lista-items"></div>
                            </div>
                        </div>

                        <div class="campo">
                            <label>Impuesto <span style="font-weight:400; color:#94a3b8;">(opcional)</span></label>
                            <div class="item-autocomplete" data-item-campo="Impuesto">
                                <input type="text" id="Impuesto_busqueda" class="item-busqueda" data-item-campo="Impuesto" autocomplete="off" placeholder="Seleccione un impuesto...">
                                <input type="hidden" name="Impuesto_a" id="Impuesto_a">
                                <input type="hidden" name="Impuesto_b" id="Impuesto_b">
                                <input type="hidden" name="Impuesto_c" id="Impuesto_c">
                                <div id="listaItems_Impuesto" class="lista-items"></div>
                            </div>
                        </div>

                    </div>

                </div>

            </div>


            <div class="modal-footer">

                <button
                    type="button"
                    class="btn btn-cancelar"
                    onclick="cerrarModal()"
                >
                    Cancelar
                </button>

                <button
                    type="submit"
                    class="btn btn-guardar"
                >
                    <span id="textoBotonGuardar">Guardar contrato</span>
                </button>

            </div>

        </form>

    </div>

</div>




<!-- MODAL CONFIRMAR ELIMINACIÓN -->
<div id="modalEliminar" class="modal modal-eliminar">
    <div class="modal-confirmacion">
        <div class="confirmacion-icono">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.5 21 20H3z"/><path d="M12 9v4M12 16.5v.2"/></svg>
        </div>
        <h2>Confirmar eliminación</h2>
        <p>¿Está seguro de que desea eliminar este contrato?</p>
        <div class="contrato-a-eliminar" id="textoContratoEliminar">Contrato</div>
        <span class="confirmacion-aviso">Esta acción no se puede deshacer.</span>
        <input type="hidden" id="idContratoEliminar">
        <div class="confirmacion-botones">
            <button type="button" class="btn btn-cancelar" onclick="cerrarModalEliminar()">Cancelar</button>
            <button type="button" class="btn btn-eliminar-confirmar" onclick="confirmarEliminar()">Eliminar contrato</button>
        </div>
    </div>
</div>


<!-- MODAL VER PERSONA -->
<div id="modalVerPersona" class="modal">
    <div class="modal-contenido">
        <div class="modal-header">
            <div class="modal-titulo">
                <div class="modal-titulo-icono" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="8" r="3"/>
                        <path d="M5 20c.8-4 3.1-6 7-6s6.2 2 7 6"/>
                    </svg>
                </div>
                <div>
                    <h2>Información de la persona</h2>
                    <p class="modal-subtitulo" id="detallePersonaSubtitulo">Información completa de la persona</p>
                </div>
            </div>
            <button type="button" class="cerrar" onclick="cerrarModalVerPersona()" aria-label="Cerrar">×</button>
        </div>
        <div class="modal-body">
            <div class="seccion">
                <h3>Información personal</h3>
                <div id="detallePersona" class="persona-form-grid"></div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-cancelar" onclick="cerrarModalVerPersona()">Cerrar</button>
        </div>
    </div>
</div>


<!-- MODAL VER CONTRATO -->
<div id="modalVerContrato" class="modal">
    <div class="modal-contenido modal-ver-contenido">
        <div class="modal-header">
            <div class="modal-titulo">
                <div class="modal-titulo-icono" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M3.5 12s3.2-5 8.5-5 8.5 5 8.5 5-3.2 5-8.5 5-8.5-5-8.5-5Z"/><circle cx="12" cy="12" r="2.2"/>
                    </svg>
                </div>
                <div>
                    <h2>Detalle del contrato</h2>
                    <p class="modal-subtitulo" id="detalleSubtitulo">Información completa del contrato</p>
                </div>
            </div>
            <button type="button" class="cerrar" onclick="cerrarModalVer()" aria-label="Cerrar">×</button>
        </div>
        <div class="modal-body">
            <div id="detalleContrato" class="detalle-grid"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-cancelar" onclick="cerrarModalVer()">Cerrar</button>
        </div>
    </div>
</div>

<script>


/* =========================================================
   LIMPIAR MENSAJE DE LA URL DESPUÉS DE MOSTRARLO UNA VEZ
   ========================================================= */
if (window.history && window.history.replaceState) {
    const url = new URL(window.location.href);
    if (url.searchParams.has("guardado") || url.searchParams.has("editado") || url.searchParams.has("eliminado") ||
        url.searchParams.has("persona_guardada") || url.searchParams.has("persona_editada") ||
        url.searchParams.has("persona_eliminada") || url.searchParams.has("persona_error") ||
        url.searchParams.has("personas")) {
        ["guardado", "editado", "eliminado", "persona_guardada", "persona_editada", "persona_eliminada", "persona_error", "personas"]
            .forEach(param => url.searchParams.delete(param));
        window.history.replaceState({}, document.title, url.pathname + url.search);
    }
}

/* =========================================================
   DATOS DE CONTRATOS PARA VER / EDITAR
   ========================================================= */
const contratosData = <?= json_encode($contratos, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const personasData = <?= json_encode($personas, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const itemsData = <?= json_encode($items, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const cursosCatalogo = <?= json_encode($cursosCatalogo, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const certificacionesCatalogo = <?= json_encode($certificacionesCatalogo, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const cursosPorPersona = <?= json_encode($cursosPorPersona, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const certificacionesPorPersona = <?= json_encode($certificacionesPorPersona, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

const itemCategorias = <?= json_encode($itemCategorias, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const itemService = <?= (int)$itemService ?>;

/* =========================================================
   MANTENIMIENTO DE PERSONAS
   ========================================================= */

const nacionalidadesData = itemsData
    .filter(item => Number(item.cod_category) === 6)
    .sort((a, b) => Number(a.cod_item) - Number(b.cod_item));

function nombreNacionalidad(codigo) {
    if (!codigo) return "—";
    const item = nacionalidadesData.find(n => Number(n.cod_item) === Number(codigo));
    return item ? item.item_name : "—";
}

function renderOpcionesPersona(contenedorId, nombreCampo, catalogo, seleccionados = []) {
    const contenedor = document.getElementById(contenedorId);
    if (!contenedor) return;
    const ids = (seleccionados || []).map(Number);
    const opcionesActivas = catalogo.filter(item => Number(item.item_is_active) === 1);
    if (!opcionesActivas.length) {
        contenedor.innerHTML = '<div class="persona-items-vacio">No hay opciones activas registradas en el catálogo.</div>';
        return;
    }
    contenedor.innerHTML = opcionesActivas.map(item => {
        const codigo = Number(item.cod_item);
        const marcado = ids.includes(codigo) ? 'checked' : '';
        return `<label class="persona-item-opcion">
            <input type="checkbox" name="${nombreCampo}[]" value="${codigo}" ${marcado}>
            <span>${escapeHtml(item.item_name)}</span>
        </label>`;
    }).join('');
}

function nombresSeleccionados(catalogo, codigos) {
    const ids = (codigos || []).map(Number);
    return catalogo.filter(item => ids.includes(Number(item.cod_item))).map(item => item.item_name);
}

function htmlListaDetalle(nombres) {
    if (!nombres.length) return '—';
    return `<div class="persona-lista-detalle">${nombres.map(nombre => `<span>${escapeHtml(nombre)}</span>`).join('')}</div>`;
}

function verPersona(id) {
    const persona = personasData.find(p => String(p.id_Persona) === String(id));
    if (!persona) return;

    const mostrarValor = valor => {
        return valor !== null && valor !== undefined && String(valor).trim() !== ""
            ? escapeHtml(valor)
            : "—";
    };

    // Fecha y antigüedad calculadas usando la fecha local de Costa Rica.
    let fechaIngreso = "—";
    let antiguedad = "—";

    if (persona.Fecha_Ingreso) {
        const coincidencia = String(persona.Fecha_Ingreso).match(/^(\d{4})-(\d{2})-(\d{2})/);

        if (coincidencia) {
            const anioIngreso = Number(coincidencia[1]);
            const mesIngreso = Number(coincidencia[2]);
            const diaIngreso = Number(coincidencia[3]);

            fechaIngreso = `${String(diaIngreso).padStart(2, "0")}/${String(mesIngreso).padStart(2, "0")}/${anioIngreso}`;

            const partesHoy = new Intl.DateTimeFormat("en-CA", {
                timeZone: "America/Costa_Rica",
                year: "numeric",
                month: "2-digit",
                day: "2-digit"
            }).formatToParts(new Date());

            const hoyPartes = {};
            partesHoy.forEach(parte => {
                if (parte.type !== "literal") hoyPartes[parte.type] = Number(parte.value);
            });

            const hoy = new Date(Date.UTC(hoyPartes.year, hoyPartes.month - 1, hoyPartes.day));
            const ingreso = new Date(Date.UTC(anioIngreso, mesIngreso - 1, diaIngreso));

            if (ingreso <= hoy) {
                let anios = hoy.getUTCFullYear() - anioIngreso;
                let meses = hoy.getUTCMonth() - (mesIngreso - 1);
                let dias = hoy.getUTCDate() - diaIngreso;

                if (dias < 0) {
                    meses--;
                    const diasMesAnterior = new Date(Date.UTC(hoy.getUTCFullYear(), hoy.getUTCMonth(), 0)).getUTCDate();
                    dias += diasMesAnterior;
                }

                if (meses < 0) {
                    anios--;
                    meses += 12;
                }

                antiguedad = `${anios} años, ${meses} meses y ${dias} días`;
            } else {
                antiguedad = "Fecha futura";
            }
        } else {
            fechaIngreso = mostrarValor(persona.Fecha_Ingreso);
        }
    }

    // Solo se permite abrir enlaces HTTP o HTTPS.
    let enlaceTranscrip = "—";
    if (persona.Transcrip && String(persona.Transcrip).trim() !== "") {
        const valorTranscrip = String(persona.Transcrip).trim();
        try {
            const url = new URL(valorTranscrip);
            if (url.protocol === "https:" || url.protocol === "http:") {
                enlaceTranscrip = `<a href="${escapeHtml(url.href)}" target="_blank" rel="noopener noreferrer">Abrir enlace de Transcrip</a>`;
            } else {
                enlaceTranscrip = mostrarValor(valorTranscrip);
            }
        } catch (error) {
            enlaceTranscrip = mostrarValor(valorTranscrip);
        }
    }

    let apostillado = "—";
    if (persona.Apostillado !== null && persona.Apostillado !== undefined && String(persona.Apostillado).trim() !== "") {
        const valorApostillado = String(persona.Apostillado).trim().toUpperCase();
        apostillado = ["SI", "SÍ", "YES", "1"].includes(valorApostillado) ? "Sí" : "No";
    }

    // Se respeta el mismo orden y distribución de dos columnas del
    // formulario de nueva persona / editar persona.
    const campos = [
        ["Identificación", mostrarValor(persona.Identificacion), ""],
        ["Nombre", mostrarValor(persona.Nombre), ""],
        ["Nacionalidad", escapeHtml(nombreNacionalidad(persona.Nac_c)), "campo-completo"],
        ["Número de contacto", mostrarValor(persona.Numero_Contacto), ""],
        ["Correo NovaComp", mostrarValor(persona.Correo_NovaComp), ""],
        ["Correo Banco", mostrarValor(persona.Correo_Banco), ""],
        ["Correo Personal", mostrarValor(persona.Correo_Personal), ""],
        ["Transcrip (enlace web)", enlaceTranscrip, "campo-completo"],
        ["Fecha de ingreso", fechaIngreso, ""],
        ["Antigüedad", antiguedad, ""],
        ["Apostillado", apostillado, ""],
        ["Cursos", htmlListaDetalle(nombresSeleccionados(cursosCatalogo, cursosPorPersona[String(id)] || [])), "campo-completo"],
        ["Certificaciones", htmlListaDetalle(nombresSeleccionados(certificacionesCatalogo, certificacionesPorPersona[String(id)] || [])), "campo-completo"]
    ];

    document.getElementById("detallePersona").innerHTML = campos.map(([label, valor, clase]) => `
        <div class="campo ${clase}">
            <label>${escapeHtml(label)}</label>
            <div class="persona-valor">${valor}</div>
        </div>
    `).join("");

    document.getElementById("detallePersonaSubtitulo").textContent = persona.Nombre || "Información de la persona";
    document.getElementById("modalVerPersona").classList.add("activo");
}

function cerrarModalVerPersona() {
    document.getElementById("modalVerPersona").classList.remove("activo");
}

function abrirMantenimientoPersonas() {
    renderTablaPersonas();
    document.getElementById("modalPersonas").classList.add("activo");
}

function cerrarMantenimientoPersonas() {
    document.getElementById("modalPersonas").classList.remove("activo");
}

function renderTablaPersonas() {
    const cuerpo = document.getElementById("cuerpoTablaPersonas");
    const texto = (document.getElementById("buscadorPersonas").value || "").trim().toLowerCase();

    const filtradas = personasData.filter(persona => {
        const nombre = String(persona.Nombre || "").toLowerCase();
        const identificacion = String(persona.Identificacion || "").toLowerCase();
        return !texto || nombre.includes(texto) || identificacion.includes(texto);
    });

    if (!filtradas.length) {
        cuerpo.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:30px; color:#64748b;">No se encontraron personas.</td></tr>';
        return;
    }

    cuerpo.innerHTML = filtradas.map(persona => `
        <tr>
            <td>#${Number(persona.id_Persona)}</td>
            <td>${escapeHtml(persona.Identificacion)}</td>
            <td>${escapeHtml(persona.Nombre)}</td>
            <td>${escapeHtml(nombreNacionalidad(persona.Nac_c))}</td>
            <td>
                <div class="acciones-persona">
                    <button type="button" class="btn-accion btn-pdf" onclick="descargarReportePersona(${Number(persona.id_Persona)})" title="Descargar reporte PDF" aria-label="Descargar reporte PDF">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3"/></svg>
                    </button>
                    <button type="button" class="btn-accion btn-editar" onclick="editarPersona(${Number(persona.id_Persona)})" title="Editar persona" aria-label="Editar persona">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16.5-.8 4.3 4.3-.8L18 9.5 14.5 6z"/><path d="m13.5 7 3.5 3.5M19 3.5l1.5 1.5a1.4 1.4 0 0 1 0 2L19 8.5 15.5 5 17 3.5a1.4 1.4 0 0 1 2 0Z"/></svg>
                    </button>
                    <button type="button" class="btn-accion btn-eliminar" onclick="eliminarPersona(${Number(persona.id_Persona)})" title="Eliminar persona" aria-label="Eliminar persona">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M9 7V4.5h6V7M7.5 7l.7 12.5h7.6L16.5 7M10 10.5v6M14 10.5v6"/></svg>
                    </button>
                </div>
            </td>
        </tr>
    `).join("");
}

function descargarReportePersona(id) {
    const persona = personasData.find(p => String(p.id_Persona) === String(id));
    if (!persona) return;
    window.open(`pdf_persona.php?id=${encodeURIComponent(id)}`, "_blank");
}

function renderTablaPersonasPagina() {
    const cuerpo = document.getElementById("cuerpoTablaPersonasPagina");
    const buscador = document.getElementById("buscadorPersonasPagina");
    if (!cuerpo || !buscador) return;

    const texto = (buscador.value || "").trim().toLowerCase();

    const filtradas = personasData.filter(persona => {
        const nombre = String(persona.Nombre || "").toLowerCase();
        const identificacion = String(persona.Identificacion || "").toLowerCase();
        return !texto || nombre.includes(texto) || identificacion.includes(texto);
    });

    if (!filtradas.length) {
        cuerpo.innerHTML = '<tr><td colspan="5" class="personas-vacio">No se encontraron personas.</td></tr>';
        return;
    }

    cuerpo.innerHTML = filtradas.map(persona => `
        <tr>
            <td>#${Number(persona.id_Persona)}</td>
            <td>${escapeHtml(persona.Identificacion)}</td>
            <td>${escapeHtml(persona.Nombre)}</td>
            <td>${escapeHtml(nombreNacionalidad(persona.Nac_c))}</td>
            <td>
                <div class="acciones-persona">
                    <button type="button" class="btn-accion btn-ver" onclick="verPersona(${Number(persona.id_Persona)})" title="Ver información de la persona" aria-label="Ver información de la persona">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3.5 12s3.2-5 8.5-5 8.5 5 8.5 5-3.2 5-8.5 5-8.5-5-8.5-5Z"/><circle cx="12" cy="12" r="2.2"/></svg>
                    </button>
                    <button type="button" class="btn-accion btn-pdf" onclick="descargarReportePersona(${Number(persona.id_Persona)})" title="Descargar reporte PDF" aria-label="Descargar reporte PDF">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3"/></svg>
                    </button>
                    <button type="button" class="btn-accion btn-editar" onclick="editarPersona(${Number(persona.id_Persona)})" title="Editar persona" aria-label="Editar persona">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16.5-.8 4.3 4.3-.8L18 9.5 14.5 6z"/><path d="m13.5 7 3.5 3.5M19 3.5l1.5 1.5a1.4 1.4 0 0 1 0 2L19 8.5 15.5 5 17 3.5a1.4 1.4 0 0 1 2 0Z"/></svg>
                    </button>
                    <button type="button" class="btn-accion btn-eliminar" onclick="eliminarPersona(${Number(persona.id_Persona)})" title="Eliminar persona" aria-label="Eliminar persona">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M9 7V4.5h6V7M7.5 7l.7 12.5h7.6L16.5 7M10 10.5v6M14 10.5v6"/></svg>
                    </button>
                </div>
            </td>
        </tr>
    `).join("");
}

function mostrarListaNacionalidades(texto = "") {
    const input = document.getElementById("personaNacBusqueda");
    const lista = document.getElementById("listaNacionalidades");
    if (!input || !lista) return;

    const termino = String(texto).trim().toLowerCase();
    const filtradas = nacionalidadesData.filter(item => {
        const nombre = String(item.item_name || "").toLowerCase();
        return !termino || nombre.includes(termino) || String(item.cod_item).includes(termino);
    });

    const limite = 25;
    const visibles = filtradas.slice(0, limite);

    if (!visibles.length) {
        lista.innerHTML = '<div class="items-sin-resultados">No se encontraron opciones.</div>';
        lista.classList.add("activa");
        return;
    }

    lista.innerHTML = visibles.map(item => `
        <button type="button" class="item-opcion" data-nacionalidad="${Number(item.cod_item)}">
            <strong>${escapeHtml(item.item_name)}</strong>
        </button>
    `).join("");

    lista.classList.add("activa");
    lista.querySelectorAll(".item-opcion").forEach(opcion => {
        opcion.addEventListener("click", function() {
            seleccionarNacionalidad(this.dataset.nacionalidad);
        });
    });
}

function seleccionarNacionalidad(codigo) {
    const item = nacionalidadesData.find(i => String(i.cod_item) === String(codigo));
    if (!item) return;

    document.getElementById("personaNacBusqueda").value = item.item_name;
    document.getElementById("personaNacA").value = itemService;
    document.getElementById("personaNacB").value = 6;
    document.getElementById("personaNacC").value = Number(item.cod_item);
    document.getElementById("listaNacionalidades").classList.remove("activa");
}

const personaNacBusqueda = document.getElementById("personaNacBusqueda");
const listaNacionalidades = document.getElementById("listaNacionalidades");
if (personaNacBusqueda && listaNacionalidades) {
    personaNacBusqueda.addEventListener("focus", function() {
        mostrarListaNacionalidades(this.value);
    });

    personaNacBusqueda.addEventListener("input", function() {
        document.getElementById("personaNacA").value = "";
        document.getElementById("personaNacB").value = "";
        document.getElementById("personaNacC").value = "";
        mostrarListaNacionalidades(this.value);
    });

    document.addEventListener("click", function(event) {
        const contenedor = document.getElementById("nacionalidadAutocomplete");
        if (contenedor && !contenedor.contains(event.target)) {
            listaNacionalidades.classList.remove("activa");
        }
    });
}

function nuevaPersona() {
    document.getElementById("formPersona").reset();
    document.getElementById("accionPersona").value = "guardar_persona";
    document.getElementById("idPersonaMantenimiento").value = "";
    document.getElementById("tituloModalPersona").textContent = "Nueva persona";
    document.getElementById("subtituloModalPersona").textContent = "Complete la información de la persona";
    document.getElementById("textoBotonPersona").textContent = "Guardar persona";
    renderOpcionesPersona("listaCursosPersona", "cursos", cursosCatalogo, []);
    renderOpcionesPersona("listaCertificacionesPersona", "certificaciones", certificacionesCatalogo, []);
    document.getElementById("modalPersonaForm").classList.add("activo");
}

function editarPersona(id) {
    const persona = personasData.find(p => String(p.id_Persona) === String(id));
    if (!persona) return;

    document.getElementById("accionPersona").value = "editar_persona";
    document.getElementById("idPersonaMantenimiento").value = persona.id_Persona;
    document.getElementById("personaIdentificacion").value = persona.Identificacion || "";
    document.getElementById("personaNombre").value = persona.Nombre || "";
    const nacionalidad = nacionalidadesData.find(n => Number(n.cod_item) === Number(persona.Nac_c));
    document.getElementById("personaNacBusqueda").value = nacionalidad ? nacionalidad.item_name : "";
    document.getElementById("personaNacA").value = nacionalidad ? itemService : "";
    document.getElementById("personaNacB").value = nacionalidad ? 6 : "";
    document.getElementById("personaNacC").value = nacionalidad ? Number(nacionalidad.cod_item) : "";
    document.getElementById("personaNumeroContacto").value = persona.Numero_Contacto || "";
    document.getElementById("personaCorreoNovaComp").value = persona.Correo_NovaComp || "";
    document.getElementById("personaCorreoBanco").value = persona.Correo_Banco || "";
    document.getElementById("personaCorreoPersonal").value = persona.Correo_Personal || "";
    document.getElementById("personaTranscrip").value = persona.Transcrip || "";
    document.getElementById("personaFechaIngreso").value = persona.Fecha_Ingreso ? String(persona.Fecha_Ingreso).substring(0, 10) : "";
    document.getElementById("personaApostillado").value = persona.Apostillado ? String(persona.Apostillado).trim().toUpperCase() : "";
    document.getElementById("tituloModalPersona").textContent = "Editar persona";
    document.getElementById("subtituloModalPersona").textContent = "Modifique la información de la persona seleccionada";
    document.getElementById("textoBotonPersona").textContent = "Actualizar persona";
    renderOpcionesPersona("listaCursosPersona", "cursos", cursosCatalogo, cursosPorPersona[String(id)] || []);
    renderOpcionesPersona("listaCertificacionesPersona", "certificaciones", certificacionesCatalogo, certificacionesPorPersona[String(id)] || []);
    document.getElementById("modalPersonaForm").classList.add("activo");
}

function cerrarModalPersonaForm() {
    document.getElementById("modalPersonaForm").classList.remove("activo");
}

function eliminarPersona(id) {
    const persona = personasData.find(p => String(p.id_Persona) === String(id));
    if (!persona) return;

    if (!confirm(`¿Desea eliminar a ${persona.Nombre}?\n\nSi tiene contratos asociados, el sistema no permitirá eliminarla.`)) return;

    const form = document.createElement("form");
    form.method = "POST";
    form.action = "contratos.php";
    form.innerHTML = `
        <input type="hidden" name="accion" value="eliminar_persona">
        <input type="hidden" name="id_Persona_mantenimiento" value="${Number(id)}">
    `;
    document.body.appendChild(form);
    form.submit();
}

const buscadorPersonasModal = document.getElementById("buscadorPersonas");
if (buscadorPersonasModal) {
    buscadorPersonasModal.addEventListener("input", renderTablaPersonas);
}

const buscadorPersonasPagina = document.getElementById("buscadorPersonasPagina");
if (buscadorPersonasPagina) {
    buscadorPersonasPagina.addEventListener("input", renderTablaPersonasPagina);
}

const panelPersonasPagina = document.getElementById("panelPersonasPagina");
const togglePersonasPagina = document.getElementById("togglePersonasPagina");
if (panelPersonasPagina && togglePersonasPagina) {
    togglePersonasPagina.addEventListener("click", function() {
        const cerrado = panelPersonasPagina.classList.toggle("personas-cerrado");
        this.setAttribute("aria-expanded", String(!cerrado));
    });
}

/* Centro de notificaciones con estado persistente de lectura.
   El contador incluye únicamente las alertas nuevas no leídas.
   Al abrir el centro mediante un clic, las alertas nuevas pasan a leídas. */
const centroNotificaciones = document.getElementById("centroNotificaciones");
const toggleCentroNotificaciones = document.getElementById("toggleCentroNotificaciones");
const contadorCentroNotificaciones = document.getElementById("contadorCentroNotificaciones");

if (centroNotificaciones && toggleCentroNotificaciones && contadorCentroNotificaciones) {
    const obtenerNoLeidas = () => Array.from(
        centroNotificaciones.querySelectorAll(".notificacion-item[data-leida='0']")
    );

    const actualizarContadorNoLeidas = () => {
        const cantidad = obtenerNoLeidas().length;
        contadorCentroNotificaciones.dataset.total = String(cantidad);
        contadorCentroNotificaciones.textContent = cantidad === 0
            ? "Sin recientes"
            : cantidad + (cantidad === 1 ? " reciente" : " recientes");
    };

    const aplicarEstadoCentroNotificaciones = (cerrado, guardarEstado = true) => {
        centroNotificaciones.classList.toggle("centro-notificaciones-cerrado", cerrado);
        toggleCentroNotificaciones.setAttribute("aria-expanded", String(!cerrado));
        if (guardarEstado) {
            try {
                localStorage.setItem("centroNotificacionesCerrado", cerrado ? "1" : "0");
            } catch (error) {
                // El centro funciona aunque el navegador bloquee el almacenamiento local.
            }
        }
    };

    const marcarNotificacionesComoLeidas = async () => {
        const pendientes = obtenerNoLeidas();
        if (pendientes.length === 0) {
            actualizarContadorNoLeidas();
            return;
        }

        try {
            const cuerpo = new URLSearchParams();
            cuerpo.set("accion", "marcar_notificaciones_leidas");
            cuerpo.set("claves", JSON.stringify(pendientes.map(item => item.dataset.claveNotificacion)));
            const respuesta = await fetch(window.location.pathname, {
                method: "POST",
                headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
                body: cuerpo.toString()
            });
            const resultado = await respuesta.json();
            if (!respuesta.ok || !resultado.ok) return;

            pendientes.forEach(item => {
                item.dataset.leida = "1";
                item.classList.remove("notificacion-no-leida-item");
                item.classList.add("notificacion-leida-item");
                const estado = item.querySelector("[data-estado-notificacion]");
                if (estado) {
                    estado.textContent = "Leída";
                    estado.classList.remove("notificacion-estado-nueva");
                    estado.classList.add("notificacion-estado-leida");
                }
            });
            actualizarContadorNoLeidas();
        } catch (error) {
            // Si falla la conexión, se mantienen como nuevas para poder intentarlo de nuevo.
        }
    };

    let centroCerradoGuardado = false;
    try {
        centroCerradoGuardado = localStorage.getItem("centroNotificacionesCerrado") === "1";
    } catch (error) {
        centroCerradoGuardado = false;
    }
    aplicarEstadoCentroNotificaciones(centroCerradoGuardado, false);
    actualizarContadorNoLeidas();

    toggleCentroNotificaciones.addEventListener("click", function() {
        const estabaCerrado = centroNotificaciones.classList.contains("centro-notificaciones-cerrado");
        aplicarEstadoCentroNotificaciones(!estabaCerrado);
        if (estabaCerrado) {
            marcarNotificacionesComoLeidas();
        }
    });
}

renderTablaPersonasPagina();

/* =========================================================
   AUTOCOMPLETADO DE PERSONAS
   ========================================================= */

const personaBusqueda = document.getElementById("personaBusqueda");
const idPersona = document.getElementById("id_Persona");
const listaPersonas = document.getElementById("listaPersonas");

function mostrarListaPersonas(texto = "") {
    const termino = String(texto).trim().toLowerCase();

    const filtradas = personasData.filter(persona => {
        const nombre = String(persona.Nombre || "").toLowerCase();
        const identificacion = String(persona.Identificacion || "").toLowerCase();
        return !termino || nombre.includes(termino) || identificacion.includes(termino);
    });

    const limite = 25;
    const visibles = filtradas.slice(0, limite);

    if (!visibles.length) {
        listaPersonas.innerHTML = '<div class="personas-sin-resultados">No se encontraron personas.</div>';
        listaPersonas.classList.add("activa");
        return;
    }

    listaPersonas.innerHTML = visibles.map(persona => `
        <button type="button" class="persona-opcion" data-id="${Number(persona.id_Persona)}">
            <strong>${escapeHtml(persona.Nombre)}</strong>
            <span>Identificación: ${escapeHtml(persona.Identificacion)}</span>
        </button>
    `).join("");

    if (filtradas.length > limite) {
        listaPersonas.innerHTML += `
            <div class="personas-contador">
                Mostrando ${limite} de ${filtradas.length} coincidencias. Siga escribiendo para filtrar más.
            </div>
        `;
    }

    listaPersonas.classList.add("activa");

    listaPersonas.querySelectorAll(".persona-opcion").forEach(opcion => {
        opcion.addEventListener("click", function() {
            seleccionarPersonaPorId(this.dataset.id);
        });
    });
}

function seleccionarPersonaPorId(id) {
    const persona = personasData.find(p => String(p.id_Persona) === String(id));
    if (!persona) return;

    idPersona.value = persona.id_Persona;
    personaBusqueda.value = `${persona.Nombre} — ${persona.Identificacion}`;
    listaPersonas.classList.remove("activa");
}

personaBusqueda.addEventListener("focus", function() {
    mostrarListaPersonas(this.value);
});

personaBusqueda.addEventListener("input", function() {
    idPersona.value = "";
    mostrarListaPersonas(this.value);
});

document.addEventListener("click", function(event) {
    const contenedor = document.querySelector(".persona-autocomplete");
    if (contenedor && !contenedor.contains(event.target)) {
        listaPersonas.classList.remove("activa");
    }
});

/* =========================================================
   AUTOCOMPLETADO DE ITEMS
   ========================================================= */

function itemsDeCampo(campo) {
    const categoria = Number(itemCategorias[campo]);
    return itemsData.filter(item => Number(item.cod_service) === itemService && Number(item.cod_category) === categoria);
}

function mostrarListaItem(campo, texto = "") {
    const input = document.getElementById(campo + "_busqueda");
    const lista = document.getElementById("listaItems_" + campo);
    if (!input || !lista) return;

    const termino = String(texto).trim().toLowerCase();
    const disponibles = itemsDeCampo(campo);
    const filtrados = disponibles.filter(item => {
        const nombre = String(item.item_name || "").toLowerCase();
        return !termino || nombre.includes(termino) || String(item.cod_item).includes(termino);
    });

    const limite = 25;
    const visibles = filtrados.slice(0, limite);

    if (!visibles.length) {
        lista.innerHTML = '<div class="items-sin-resultados">No se encontraron opciones.</div>';
        lista.classList.add("activa");
        return;
    }

    lista.innerHTML = visibles.map(item => `
        <button type="button" class="item-opcion" data-campo="${campo}" data-item="${Number(item.cod_item)}">
            <strong>${escapeHtml(item.item_name)}</strong>
        </button>
    `).join("");

    if (filtrados.length > limite) {
        lista.innerHTML += `
            <div class="items-contador">
                Mostrando ${limite} de ${filtrados.length} opciones. Siga escribiendo para filtrar.
            </div>
        `;
    }

    lista.classList.add("activa");

    lista.querySelectorAll(".item-opcion").forEach(opcion => {
        opcion.addEventListener("click", function() {
            seleccionarItemPorCodigo(this.dataset.campo, this.dataset.item);
        });
    });
}

function seleccionarItemPorCodigo(campo, codigo) {
    const item = itemsDeCampo(campo).find(i => String(i.cod_item) === String(codigo));
    if (!item) return;

    const input = document.getElementById(campo + "_busqueda");
    const lista = document.getElementById("listaItems_" + campo);
    const campoA = document.getElementById(campo + "_a");
    const campoB = document.getElementById(campo + "_b");
    const campoC = document.getElementById(campo + "_c");

    input.value = item.item_name;
    campoA.value = itemService;
    campoB.value = itemCategorias[campo];
    campoC.value = item.cod_item;

    lista.classList.remove("activa");
}

Object.keys(itemCategorias).forEach(campo => {
    const input = document.getElementById(campo + "_busqueda");
    if (!input) return;

    input.addEventListener("focus", function() {
        mostrarListaItem(campo, this.value);
    });

    input.addEventListener("input", function() {
        const campoC = document.getElementById(campo + "_c");
        const campoA = document.getElementById(campo + "_a");
        const campoB = document.getElementById(campo + "_b");
        if (campoC) campoC.value = "";
        if (campoA) campoA.value = "";
        if (campoB) campoB.value = "";
        mostrarListaItem(campo, this.value);
    });
});

document.addEventListener("click", function(event) {
    document.querySelectorAll(".item-autocomplete").forEach(contenedor => {
        if (!contenedor.contains(event.target)) {
            const lista = contenedor.querySelector(".lista-items");
            if (lista) lista.classList.remove("activa");
        }
    });
});

/* =========================================================
   MODAL
   ========================================================= */

function abrirModal() {

    document
        .getElementById("modalContrato")
        .classList.add("activo");

}


function cerrarModal() {
    document.getElementById("modalContrato").classList.remove("activo");
}


function buscarContrato(id) {
    return contratosData.find(c => String(c.Id_Contratos) === String(id));
}

function formatoFecha(fecha) {
    if (!fecha) return "—";
    const partes = String(fecha).split("-");
    if (partes.length !== 3) return fecha;
    return `${partes[2]}/${partes[1]}/${partes[0]}`;
}

function escapeHtml(valor) {
    return String(valor ?? "").replace(/[&<>'"]/g, function(c) {
        return {"&":"&amp;","<":"&lt;",">":"&gt;","'":"&#039;","\"":"&quot;"}[c];
    });
}

function nombreItem(campo, codigo) {
    const item = itemsDeCampo(campo).find(i => String(i.cod_item) === String(codigo));
    return item ? item.item_name : (codigo ? "Código " + codigo : "—");
}

function verContrato(id) {
    const c = buscarContrato(id);
    if (!c) return;

    const beneficios = [];
    if (Number(c.Bono_Aguinaldo) === 1) beneficios.push("Bono Aguinaldo");
    if (Number(c.Bono_Wellness) === 1) beneficios.push("Bono Wellness");
    if (Number(c.Alquiler) === 1) beneficios.push("Alquiler");

    const filas = [
        { clase: "detalle-fila detalle-fila-1", campos: [
            ["Identificador", c.Id_Contratos]
        ]},
        { clase: "detalle-fila detalle-fila-1", campos: [
            ["Persona", c.Persona_Nombre ? (c.Persona_Nombre + " — " + (c.Persona_Identificacion || "Sin identificación")) : "Sin persona asociada"]
        ]},
        { clase: "detalle-fila detalle-fila-1", campos: [
            ["Sociedad", nombreItem("Sociedad", c.Sociedad_c)]
        ]},
        { clase: "detalle-fila detalle-fila-3", campos: [
            ["Tipo Persona", nombreItem("Tipo_Persona", c.Tipo_Persona_c)],
            ["Unidad", nombreItem("Unidad", c.Unidad_c)],
            ["Cliente", nombreItem("Cliente", c.Cliente_c)]
        ]},
        { clase: "detalle-fila detalle-fila-1", campos: [
            ["DM", nombreItem("Dm", c.Dm_c)]
        ]},
        { clase: "detalle-fila detalle-fila-3", campos: [
            ["Salario", "$" + Number(c.Salario || 0).toLocaleString("es-CR", {minimumFractionDigits:2, maximumFractionDigits:2})],
            ["Fecha inicial", formatoFecha(c.Fecha_Inicial)],
            ["Vigencia", c.Vigencia ? c.Vigencia + " meses" : "—"]
        ]},
        { clase: "detalle-fila detalle-fila-1", campos: [
            ["Próxima renovación", formatoFecha(c.Prox_Renovacion)]
        ]},
        { clase: "detalle-fila detalle-fila-1", campos: [
            ["Días libres", c.Dias_libres]
        ]},
        { clase: "detalle-fila detalle-fila-2", campos: [
            ["Feriados", nombreItem("Feriados", c.Feriados_c)],
            ["Estado", nombreItem("Estado", c.Estado_c)]
        ]},
        { clase: "detalle-fila detalle-fila-1", campos: [
            ["Impuesto", nombreItem("Impuesto", c.Impuesto_c)]
        ]},
        { clase: "detalle-fila detalle-fila-2", campos: [
            ["Beneficios", beneficios.length ? beneficios.join(", ") : "Ninguno"],
            ["Detalles", c.Detalles || "—"]
        ]}
    ];

    document.getElementById("detalleContrato").innerHTML = filas.map(fila => `
        <div class="${fila.clase}">
            ${fila.campos.map(([label, value]) => `
                <div class="detalle-item">
                    <span>${escapeHtml(label)}</span>
                    <strong>${escapeHtml(value)}</strong>
                </div>
            `).join("")}
        </div>
    `).join("");

    document.getElementById("detalleSubtitulo").textContent = "Contrato #" + c.Id_Contratos;
    document.getElementById("modalVerContrato").classList.add("activo");
}

function cerrarModalVer() {
    document.getElementById("modalVerContrato").classList.remove("activo");
}

function editarContrato(id) {
    const c = buscarContrato(id);
    if (!c) return;

    document.getElementById("accionContrato").value = "editar";
    document.getElementById("Id_Contratos").value = c.Id_Contratos;
    document.getElementById("tituloModalContrato").textContent = "Editar contrato";
    document.getElementById("subtituloModalContrato").textContent = "Modifique la información del contrato seleccionado";
    document.getElementById("textoBotonGuardar").textContent = "Actualizar contrato";

    const nombres = [
        "id_Persona",
        "Salario","Fecha_Inicial","Vigencia","Detalles","Dias_libres"
    ];

    nombres.forEach(nombre => {
        const campo = document.querySelector(`[name="${nombre}"]`);
        if (campo) campo.value = c[nombre] ?? "";
    });

    seleccionarPersonaPorId(c.id_Persona);

    Object.keys(itemCategorias).forEach(campo => {
        seleccionarItemPorCodigo(campo, c[campo + "_c"]);
    });

    document.querySelector('[name="Bono_Aguinaldo"]').checked = Number(c.Bono_Aguinaldo) === 1;
    document.querySelector('[name="Bono_Wellness"]').checked = Number(c.Bono_Wellness) === 1;
    document.querySelector('[name="Alquiler"]').checked = Number(c.Alquiler) === 1;

    calcularRenovacion();
    document.getElementById("modalContrato").classList.add("activo");
}

function nuevoContrato() {
    document.getElementById("formContrato").reset();
    idPersona.value = "";
    personaBusqueda.value = "";
    listaPersonas.classList.remove("activa");
    Object.keys(itemCategorias).forEach(campo => {
        const input = document.getElementById(campo + "_busqueda");
        const lista = document.getElementById("listaItems_" + campo);
        if (input) input.value = "";
        if (lista) lista.classList.remove("activa");
    });
    document.getElementById("accionContrato").value = "guardar";
    document.getElementById("Id_Contratos").value = "";
    document.getElementById("tituloModalContrato").textContent = "Nuevo contrato";
    document.getElementById("subtituloModalContrato").textContent = "Complete la información para registrar el contrato";
    document.getElementById("textoBotonGuardar").textContent = "Guardar contrato";
    document.getElementById("modalContrato").classList.add("activo");
}

function eliminarContrato(id) {
    const c = buscarContrato(id);
    if (!c) return;

    document.getElementById("idContratoEliminar").value = id;
    document.getElementById("textoContratoEliminar").textContent = "Contrato #" + id;
    document.getElementById("modalEliminar").classList.add("activo");
}

function cerrarModalEliminar() {
    document.getElementById("modalEliminar").classList.remove("activo");
}

function confirmarEliminar() {
    const id = document.getElementById("idContratoEliminar").value;
    if (!id) return;

    const form = document.createElement("form");
    form.method = "POST";
    form.action = "contratos.php";
    form.innerHTML = `
        <input type="hidden" name="accion" value="eliminar">
        <input type="hidden" name="Id_Contratos" value="${escapeHtml(id)}">
    `;
    document.body.appendChild(form);
    form.submit();
}


/* =========================================================
   CALCULAR RENOVACIÓN
   Fecha inicial + meses - 1 día
   ========================================================= */

function calcularRenovacion() {

    const fechaInput =
        document.getElementById("Fecha_Inicial");

    const vigenciaInput =
        document.getElementById("Vigencia");

    const renovacionInput =
        document.getElementById("Prox_Renovacion");


    if (
        !fechaInput.value ||
        !vigenciaInput.value ||
        parseInt(vigenciaInput.value) <= 0
    ) {

        renovacionInput.value = "";

        return;
    }


    const partes =
        fechaInput.value.split("-");


    let fecha =
        new Date(
            parseInt(partes[0]),
            parseInt(partes[1]) - 1,
            parseInt(partes[2])
        );


    const meses =
        parseInt(vigenciaInput.value);


    fecha.setMonth(
        fecha.getMonth() + meses
    );


    fecha.setDate(
        fecha.getDate() - 1
    );


    const año =
        fecha.getFullYear();


    const mes =
        String(
            fecha.getMonth() + 1
        ).padStart(2, "0");


    const dia =
        String(
            fecha.getDate()
        ).padStart(2, "0");


    renovacionInput.value =
        `${año}-${mes}-${dia}`;
}


document
    .getElementById("Fecha_Inicial")
    .addEventListener(
        "change",
        calcularRenovacion
    );


document
    .getElementById("Vigencia")
    .addEventListener(
        "input",
        calcularRenovacion
    );


/* =========================================================
   VALIDAR PERSONA ANTES DE GUARDAR
   ========================================================= */
document.getElementById("formContrato").addEventListener("submit", function(event) {
    if (!idPersona.value) {
        event.preventDefault();
        personaBusqueda.focus();
        mostrarListaPersonas(personaBusqueda.value);
        alert("Seleccione una persona de la lista.");
        return;
    }

    const camposOpcionales = ["Impuesto"]; // Estado es obligatorio; Impuesto es opcional.

    const camposFaltantes = Object.keys(itemCategorias)
        .filter(campo => !camposOpcionales.includes(campo))
        .filter(campo => {
            const campoC = document.getElementById(campo + "_c");
            return !campoC || !campoC.value;
        });

    if (camposFaltantes.length) {
        event.preventDefault();
        const etiquetas = {
            Sociedad: "Sociedad",
            Tipo_Persona: "Tipo Persona",
            Unidad: "Unidad",
            Cliente: "Cliente",
            Dm: "DM",
            Feriados: "Feriados",
            Estado: "Estado",
            Impuesto: "Impuesto"
        };
        const primerCampo = camposFaltantes[0];
        document.getElementById(primerCampo + "_busqueda").focus();
        mostrarListaItem(primerCampo, document.getElementById(primerCampo + "_busqueda").value);
        alert("Seleccione una opción en: " + etiquetas[primerCampo] + ".");
    }
});

/* =========================================================
   BUSCADOR
   ========================================================= */

document
    .getElementById("buscador")
    .addEventListener("input", function() {

        const texto =
            this.value.toLowerCase();

        const filas =
            document.querySelectorAll(
                "#tablaContratos tbody tr"
            );


        filas.forEach(function(fila) {

            const contenido =
                fila.textContent.toLowerCase();

            fila.style.display =
                contenido.includes(texto)
                    ? ""
                    : "none";

        });

    });


document.querySelectorAll(".btn-ver").forEach(btn => {
    btn.addEventListener("click", () => verContrato(btn.dataset.id));
});

document.querySelectorAll(".btn-editar").forEach(btn => {
    btn.addEventListener("click", () => editarContrato(btn.dataset.id));
});

document.querySelectorAll(".btn-eliminar").forEach(btn => {
    btn.addEventListener("click", () => eliminarContrato(btn.dataset.id));
});

/* =========================================================
   CERRAR MODAL AL HACER CLICK AFUERA
   ========================================================= */

window.addEventListener("click", function(event) {

    const modal =
        document.getElementById("modalContrato");

    if (event.target === modal) {
        cerrarModal();
    }

    const modalVer = document.getElementById("modalVerContrato");
    if (event.target === modalVer) {
        cerrarModalVer();
    }

    const modalEliminar = document.getElementById("modalEliminar");
    if (event.target === modalEliminar) {
        cerrarModalEliminar();
    }

    const modalPersonas = document.getElementById("modalPersonas");
    if (event.target === modalPersonas) {
        cerrarMantenimientoPersonas();
    }

    const modalPersonaForm = document.getElementById("modalPersonaForm");
    if (event.target === modalPersonaForm) {
        cerrarModalPersonaForm();
    }

});

document.addEventListener("keydown", function(event) {
    if (event.key === "Escape") {
        cerrarModal();
        cerrarModalVer();
        cerrarModalEliminar();
        cerrarMantenimientoPersonas();
        cerrarModalPersonaForm();
    }
});

</script>

</body>

</html>