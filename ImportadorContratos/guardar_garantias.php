<?php
session_start();

require_once __DIR__ . '/conexion.php';

date_default_timezone_set('America/Costa_Rica');

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function normSave($v) {
    $v = trim((string)($v ?? ''));
    $v = preg_replace('/\s+/u', ' ', $v);
    return mb_strtolower($v, 'UTF-8');
}

/*
 * Firma completa de una garantía.
 *
 * Los tipos numéricos, importes y fechas se normalizan para
 * que los valores de SQL Server y los de la vista previa
 * puedan compararse correctamente.
 *
 * Debe coincidir con duplicateSignature() de la vista previa.
 */
function signatureSave($r) {
    $fields = [
        'guarantee_entity_service_code',
        'guarantee_entity_category_code',
        'guarantee_entity_item_code',
        'guarantee_applicant_service_code',
        'guarantee_applicant_category_code',
        'guarantee_applicant_item_code',
        'guarantee_number',
        'guarantee_type',
        'guarantee_beneficiary',
        'guarantee_currency',
        'guarantee_amount',
        'guarantee_issue_date',
        'guarantee_expiration_date',
        'guarantee_category',
        'guarantee_status',
        'guarantee_procedure',
        'guarantee_email_contact_alert',
        'guarantee_is_notified',
        'guarantee_alert_time_service_code',
        'guarantee_alert_time_category_code',
        'guarantee_alert_time_item_code'
    ];

    $integerFields = [
        'guarantee_entity_service_code',
        'guarantee_entity_category_code',
        'guarantee_entity_item_code',
        'guarantee_applicant_service_code',
        'guarantee_applicant_category_code',
        'guarantee_applicant_item_code',
        'guarantee_currency',
        'guarantee_status',
        'guarantee_is_notified',
        'guarantee_alert_time_service_code',
        'guarantee_alert_time_category_code',
        'guarantee_alert_time_item_code'
    ];

    $dateFields = [
        'guarantee_issue_date',
        'guarantee_expiration_date'
    ];

    $values = [];

    foreach ($fields as $f) {
        $v = $r[$f] ?? null;

        if ($v === null || $v === '') {
            $values[] = null;
            continue;
        }

        if (in_array($f, $integerFields, true)) {
            if (!is_numeric($v)) {
                throw new RuntimeException(
                    'Valor numérico inválido en el campo ' . $f
                );
            }

            $values[] = (int)$v;
            continue;
        }

        if ($f === 'guarantee_amount') {
            if (!is_numeric($v)) {
                throw new RuntimeException(
                    'Importe inválido al comparar duplicados.'
                );
            }

            $values[] = number_format((float)$v, 2, '.', '');
            continue;
        }

        if (in_array($f, $dateFields, true)) {
            if ($v instanceof DateTimeInterface) {
                $values[] = $v->format('Y-m-d');
            } else {
                $ts = strtotime((string)$v);

                if ($ts === false) {
                    throw new RuntimeException(
                        'Fecha inválida en el campo ' . $f
                    );
                }

                $values[] = date('Y-m-d', $ts);
            }

            continue;
        }

        $values[] = is_string($v) ? normSave($v) : $v;
    }

    return hash(
        'sha256',
        json_encode(
            $values,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        )
    );
}

function page($title, $msg, $ok = false) {
    $color = $ok ? '#166534' : '#991b1b';

    echo '<!doctype html>
    <html lang="es">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>' . h($title) . '</title>
        <style>
            * { box-sizing: border-box; }
            body {
                margin: 0;
                padding: 24px;
                background: #f4f6f9;
                color: #1f2937;
                font: 15px Arial, Helvetica, sans-serif;
            }
            main {
                max-width: 760px;
                margin: 50px auto;
                padding: 28px;
                background: white;
                border: 1px solid #e2e8f0;
                border-radius: 12px;
                box-shadow: 0 4px 15px rgba(15,23,42,.06);
            }
            h1 { color: ' . $color . '; margin-top: 0; }
            p { line-height: 1.7; }
            a {
                display: inline-block;
                margin-top: 10px;
                padding: 11px 16px;
                border-radius: 7px;
                background: #475569;
                color: white;
                text-decoration: none;
                font-weight: bold;
            }
            a:hover { background: #334155; }
        </style>
    </head>
    <body>
        <main>
            <h1>' . h($title) . '</h1>
            <p>' . h($msg) . '</p>
            <p><a href="impcontratos.php">Volver al importador</a></p>
        </main>
    </body>
    </html>';

    exit;
}

/* Validar método de envío y token de seguridad. */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    page(
        'Solicitud inválida',
        'Abre el importador principal y vuelve a realizar el proceso.'
    );
}

if (
    empty($_SESSION['csrf_garantias']) ||
    !hash_equals(
        (string)$_SESSION['csrf_garantias'],
        (string)($_POST['csrf_garantias'] ?? '')
    )
) {
    page(
        'Solicitud inválida',
        'La sesión expiró o la solicitud no es válida. ' .
        'Vuelve al importador y genera una nueva vista previa.'
    );
}

/* Recuperar los registros revisados en la vista previa. */
$preview = $_SESSION['garantias_preview'] ?? null;

if (
    !is_array($preview) ||
    !isset($preview['records']) ||
    !is_array($preview['records']) ||
    !isset($preview['csrf']) ||
    !hash_equals(
        (string)$_SESSION['csrf_garantias'],
        (string)$preview['csrf']
    )
) {
    page(
        'Vista previa vencida',
        'Vuelve a seleccionar el Excel y genera una nueva vista previa.'
    );
}

$records = $preview['records'];

if (count($records) === 0) {
    page(
        'Sin registros',
        'La vista previa no contiene registros para guardar.'
    );
}

/* Columnas que se insertarán en dbo.Guarantee. */
$fields = [
    'guarantee_entity_service_code',
    'guarantee_entity_category_code',
    'guarantee_entity_item_code',
    'guarantee_applicant_service_code',
    'guarantee_applicant_category_code',
    'guarantee_applicant_item_code',
    'guarantee_number',
    'guarantee_type',
    'guarantee_beneficiary',
    'guarantee_currency',
    'guarantee_amount',
    'guarantee_issue_date',
    'guarantee_expiration_date',
    'guarantee_category',
    'guarantee_status',
    'guarantee_procedure',
    'guarantee_email_contact_alert',
    'guarantee_is_notified',
    'guarantee_alert_time_service_code',
    'guarantee_alert_time_category_code',
    'guarantee_alert_time_item_code'
];

try {
    /*
     * Validar los datos antes de iniciar la transacción.
     */
    foreach ($records as $r) {
        if (!is_array($r)) {
            throw new RuntimeException(
                'La vista previa contiene un registro inválido.'
            );
        }

        foreach ($fields as $f) {
            if (!array_key_exists($f, $r)) {
                throw new RuntimeException(
                    'Falta el campo requerido: ' . $f
                );
            }
        }

        if (
            $r['guarantee_entity_item_code'] === null ||
            $r['guarantee_applicant_item_code'] === null ||
            $r['guarantee_currency'] === null ||
            $r['guarantee_status'] === null ||
            $r['guarantee_amount'] === null ||
            $r['guarantee_issue_date'] === null ||
            $r['guarantee_expiration_date'] === null ||
            $r['guarantee_alert_time_item_code'] === null
        ) {
            throw new RuntimeException(
                'La vista previa contiene campos obligatorios sin valor.'
            );
        }
    }

    $insertados = 0;
    $duplicados = 0;

    /*
     * Iniciar la transacción antes de volver a consultar la base.
     */
    $conexion->beginTransaction();

    /*
     * Leer nuevamente las garantías existentes.
     * No dependemos únicamente de la detección de la vista previa.
     */
    $existing = $conexion
        ->query("SELECT * FROM dbo.Guarantee")
        ->fetchAll(PDO::FETCH_ASSOC);

    $signatures = [];

    foreach ($existing as $r) {
        $signatures[signatureSave($r)] = true;
    }

    $placeholders = implode(',', array_fill(0, count($fields), '?'));

    $sql = 'INSERT INTO dbo.Guarantee (' .
        implode(',', $fields) .
        ') VALUES (' . $placeholders . ')';

    $stmt = $conexion->prepare($sql);

    /*
     * Comprobar cada registro antes de insertarlo.
     * Después de insertar uno, su firma se registra para impedir
     * que otro registro idéntico del mismo Excel se inserte.
     */
    foreach ($records as $r) {
        $sig = signatureSave($r);

        if (isset($signatures[$sig])) {
            $duplicados++;
            continue;
        }

        $values = [];

        foreach ($fields as $f) {
            $values[] = $r[$f];
        }

        $stmt->execute($values);

        $signatures[$sig] = true;
        $insertados++;
    }

    $conexion->commit();

    /* Invalidar la vista previa utilizada. */
    unset($_SESSION['garantias_preview']);

    $_SESSION['csrf_garantias'] = bin2hex(random_bytes(32));

    page(
        'Importación finalizada',
        'Registros insertados: ' . $insertados .
        '. Duplicados omitidos: ' . $duplicados .
        '. No se modificaron garantías existentes.',
        true
    );

} catch (Throwable $e) {
    if (
        isset($conexion) &&
        $conexion instanceof PDO &&
        $conexion->inTransaction()
    ) {
        $conexion->rollBack();
    }

    error_log(
        'Error en importación de garantías: ' . $e->getMessage()
    );

    page(
        'Error al guardar',
        'No se pudo completar la importación y se revirtieron los cambios. ' .
        'Revisa la estructura de dbo.Guarantee y los datos del Excel. ' .
        'El detalle técnico se registró en el log de PHP.'
    );
}
