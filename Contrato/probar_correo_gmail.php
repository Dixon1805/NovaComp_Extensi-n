<?php
/*
 * Prueba de correo SMTP de Gmail para uso local.
 * Abra solamente en http://localhost/Contrato/probar_correo_gmail.php
 * Cuando termine la prueba, elimine este archivo del proyecto.
 */
$ipCliente = (string)($_SERVER['REMOTE_ADDR'] ?? '');
if (!in_array($ipCliente, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Esta prueba solo se permite desde el mismo equipo (localhost).');
}

$configPath = __DIR__ . DIRECTORY_SEPARATOR . 'gmail_config.php';
$autoloadPath = __DIR__ . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
$config = is_file($configPath) ? @include $configPath : null;
$message = '';
$messageType = '';

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enviar_prueba'])) {
    if (!is_array($config)) {
        $message = 'No se encuentra gmail_config.php o el archivo no devuelve una configuración válida.';
        $messageType = 'error';
    } elseif (empty($config['habilitado'])) {
        $message = 'Abre gmail_config.php, pega la contraseña de aplicación y cambia habilitado a true.';
        $messageType = 'error';
    } elseif (!is_file($autoloadPath)) {
        $message = 'No se encontró vendor/autoload.php. Primero instala PHPMailer con Composer desde la carpeta del proyecto.';
        $messageType = 'error';
    } else {
        $usuario = trim((string)($config['usuario'] ?? ''));
        $destinatario = trim((string)($config['destinatario'] ?? ''));
        $contrasena = preg_replace('/\s+/', '', (string)($config['contrasena_aplicacion'] ?? ''));
        if ($usuario !== 'contratosp2026@gmail.com' || $destinatario !== 'contratosp2026@gmail.com') {
            $message = 'Verifica que el remitente y el destinatario sean contratosp2026@gmail.com.';
            $messageType = 'error';
        } elseif ($contrasena === '' || stripos($contrasena, 'PEGA_AQUI') !== false || stripos($contrasena, 'REEMPLAZAR') !== false) {
            $message = 'Falta pegar una contraseña de aplicación válida en gmail_config.php.';
            $messageType = 'error';
        } else {
            require_once $autoloadPath;
            if (!class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
                $message = 'PHPMailer no se pudo cargar. Vuelve a instalarlo con Composer.';
                $messageType = 'error';
            } else {
                try {
                    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                    $mail->isSMTP();
                    $mail->Host = 'smtp.gmail.com';
                    $mail->SMTPAuth = true;
                    $mail->Username = $usuario;
                    $mail->Password = $contrasena;
                    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                    $mail->Port = 587;
                    $mail->CharSet = 'UTF-8';
                    $mail->Timeout = 20;
                    $mail->SMTPDebug = 0;
                    $mail->setFrom($usuario, 'Gestión de Contratos');
                    $mail->addAddress($destinatario);
                    $mail->isHTML(true);
                    $mail->Subject = 'Prueba de correo - Gestión de Contratos';
                    $mail->Body = '<div style="font-family:Arial,sans-serif;color:#172033"><h2>Prueba de correo exitosa</h2><p>El sistema de Gestión de Contratos logró conectarse con Gmail y enviar este mensaje.</p><p>Fecha de prueba: ' . h(date('d/m/Y H:i:s')) . '</p></div>';
                    $mail->AltBody = 'El sistema de Gestión de Contratos logró conectarse con Gmail y enviar este mensaje. Fecha de prueba: ' . date('d/m/Y H:i:s');
                    $mail->send();
                    $message = '¡Correo enviado! Revisa la bandeja de entrada de contratosp2026@gmail.com y también Spam.';
                    $messageType = 'ok';
                } catch (\Throwable $e) {
                    $detalle = isset($mail) ? (string)$mail->ErrorInfo : $e->getMessage();
                    $detalle = preg_replace('/[\r\n]+/', ' ', $detalle);
                    $message = 'No se pudo enviar el correo. Detalle de Gmail/PHPMailer: ' . $detalle;
                    $messageType = 'error';
                    $logDir = dirname(rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), "\\/")) . DIRECTORY_SEPARATOR . 'contratos_alertas';
                    if (!is_dir($logDir)) @mkdir($logDir, 0775, true);
                    @file_put_contents($logDir . DIRECTORY_SEPARATOR . 'correo_gmail.log', '[' . date('Y-m-d H:i:s') . '] Prueba SMTP: ' . $detalle . PHP_EOL, FILE_APPEND | LOCK_EX);
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Probar correo Gmail</title>
<style>
:root{font-family:Segoe UI,Arial,sans-serif;color:#182335;background:#f4f7fb}*{box-sizing:border-box}body{margin:0;padding:28px 16px}.card{max-width:620px;margin:5vh auto;background:#fff;border:1px solid #e0e7f0;border-radius:18px;padding:28px;box-shadow:0 16px 45px #1b2d4a14}h1{font-size:23px;margin:0 0 8px}.sub{color:#65748b;line-height:1.6;margin:0 0 22px}.target{background:#f4f7fb;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;margin-bottom:18px}.message{border-radius:10px;padding:13px 15px;margin:0 0 18px;line-height:1.5;overflow-wrap:anywhere}.message.ok{background:#eaf8ef;border:1px solid #a7e2b8;color:#176534}.message.error{background:#fff1f0;border:1px solid #fecaca;color:#a61b1b}button{min-height:46px;border:0;border-radius:10px;background:#245dc7;color:white;font-weight:700;font-size:15px;padding:12px 18px;cursor:pointer}button:focus-visible{outline:3px solid #94b7ff;outline-offset:2px}.note{font-size:12px;color:#6c788b;line-height:1.55;margin-top:18px}
</style>
</head>
<body>
<main class="card">
<h1>Prueba de correo de Gestión de Contratos</h1>
<p class="sub">Este mensaje sirve para comprobar la conexión SMTP con Gmail antes de esperar a que un contrato genere una alerta real.</p>
<div class="target"><strong>Remitente y destinatario:</strong><br>contratosp2026@gmail.com</div>
<?php if ($message !== ''): ?><div class="message <?= h($messageType) ?>" role="status"><?= h($message) ?></div><?php endif; ?>
<form method="post">
<button type="submit" name="enviar_prueba" value="1">Enviar correo de prueba</button>
</form>
<p class="note">Esta página solo acepta conexiones desde localhost. Cuando confirmes que recibes el correo, elimina probar_correo_gmail.php. No muestra ni envía tu contraseña a la pantalla.</p>
</main>
</body>
</html>
