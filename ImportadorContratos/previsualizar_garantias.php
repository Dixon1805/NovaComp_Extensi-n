
<?php
session_start();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

date_default_timezone_set('America/Costa_Rica');

function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function norm($v) {
    $v = trim((string)$v);
    $v = preg_replace('/\s+/u', ' ', $v);
    return mb_strtolower($v, 'UTF-8');
}

function cellText($v) {
    return trim((string)($v ?? ''));
}

function parseDateValue($v) {
    if ($v === null || $v === '') {
        return null;
    }

    if ($v instanceof DateTimeInterface) {
        return $v->format('Y-m-d');
    }

    if (is_numeric($v) && (float)$v > 20000) {
        try {
            return ExcelDate::excelToDateTimeObject((float)$v)->format('Y-m-d');
        } catch (Throwable $e) {
            // Continuar con los demás formatos de fecha.
        }
    }

    $v = trim((string)$v);

    foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'm/d/Y', 'd/m/y'] as $fmt) {
        $d = DateTime::createFromFormat('!' . $fmt, $v);

        if ($d && $d->format($fmt) === $v) {
            return $d->format('Y-m-d');
        }
    }

    $ts = strtotime($v);

    return $ts !== false ? date('Y-m-d', $ts) : null;
}

function failPage($msg) {
    echo '<!doctype html>
    <html lang="es">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Error</title>
        <style>
            * { box-sizing: border-box; }
            body {
                margin: 0;
                padding: 24px;
                background: #f4f6f9;
                color: #1f2937;
                font: 15px Arial, Helvetica, sans-serif;
            }
            .error-container {
                max-width: 700px;
                margin: 50px auto;
                padding: 28px;
                background: #fff;
                border: 1px solid #fecaca;
                border-radius: 12px;
                box-shadow: 0 4px 15px rgba(15,23,42,.06);
            }
            h2 { color: #991b1b; margin-top: 0; }
            p { line-height: 1.6; }
            a {
                display: inline-block;
                margin-top: 10px;
                padding: 11px 16px;
                border-radius: 7px;
                background: #475569;
                color: #fff;
                text-decoration: none;
                font-weight: bold;
            }
            a:hover { background: #334155; }
        </style>
    </head>
    <body>
        <main class="error-container">
            <h2>No se pudo procesar el Excel</h2>
            <p>' . h($msg) . '</p>
            <a href="impcontratos.php">Volver al importador</a>
        </main>
    </body>
    </html>';

    exit;
}

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' ||
    !hash_equals(
        $_SESSION['csrf_garantias'] ?? '',
        $_POST['csrf_garantias'] ?? ''
    )
) {
    failPage('La sesión expiró o la solicitud no es válida. Vuelve a intentarlo.');
}

if (
    empty($_FILES['archivo_excel']['tmp_name']) ||
    ($_FILES['archivo_excel']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
) {
    failPage('Selecciona un archivo Excel válido.');
}

$ext = strtolower(pathinfo($_FILES['archivo_excel']['name'], PATHINFO_EXTENSION));

if (!in_array($ext, ['xlsx', 'xls'], true)) {
    failPage('El archivo debe tener extensión .xlsx o .xls.');
}

try {
    $book = IOFactory::load($_FILES['archivo_excel']['tmp_name']);
} catch (Throwable $e) {
    failPage('No se pudo leer el Excel. Verifica que el archivo no esté dañado.');
}


$colMap = [
    'entidad'       => 1,
    'ordenante'     => 2,
    'n° garantía'   => 3,
    'tipo'          => 4,
    'a favor de'    => 5,
    'moneda'        => 6,
    'importe'       => 7,
    'emisión'       => 8,
    'vencimiento'   => 9,
    'categoria'     => 10,
    'estado'        => 11,
    'procedimiento' => 12,
    'contacto'      => 13
];

$sheet = null;
$headers = [];
$headerRow = null;
$missingBest = array_keys($colMap);

foreach ($book->getWorksheetIterator() as $candidate) {

    $lastSearchRow = min(30, $candidate->getHighestDataRow());

    for ($row = 1; $row <= $lastSearchRow; $row++) {

        $rowHeaders = $candidate->rangeToArray(
            'A' . $row . ':P' . $row,
            null,
            true,
            false
        )[0];

        $normalizedHeaders = [];

        foreach ($rowHeaders as $i => $value) {
            $normalizedHeaders[$i + 1] = norm($value);
        }

        $missing = [];

        foreach ($colMap as $label => $expected) {
            if (!in_array($label, $normalizedHeaders, true)) {
                $missing[] = $label;
            }
        }

        if (count($missing) < count($missingBest)) {
            $missingBest = $missing;
        }

        // Encontró una fila con todos los encabezados requeridos.
        if (empty($missing)) {
            $sheet = $candidate;
            $headers = $normalizedHeaders;
            $headerRow = $row;
            break 2;
        }
    }
}

if (!$sheet) {
    failPage(
        'No se encontró ninguna hoja con todos los encabezados ' .
        'obligatorios en las primeras 30 filas. ' .
        'Columnas faltantes en la hoja más compatible: ' .
        implode(', ', $missingBest) . '.'
    );
}

// Crear el mapa de columnas de la hoja detectada.
$cols = [];

foreach ($headers as $col => $name) {
    if ($name !== '') {
        $cols[$name] = $col;
    }
}

// Obtener la última fila con datos.
$lastRow = $sheet->getHighestDataRow();

$items = [];
$generalErrors = [];
$entityMap = [];
$applicantMap = [];
$alertMap = [];

try {
    $q = $conexion->query("
        SELECT cod_service, cod_category, cod_item, item_name
        FROM dbo.Item
        WHERE
            (cod_service = 7 AND cod_category IN (1, 2))
            OR
            (cod_service = 1 AND cod_category = 3)
    ");

    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $it) {
        if (
            (int)$it['cod_service'] === 7 &&
            (int)$it['cod_category'] === 1
        ) {
            $entityMap[norm($it['item_name'])] = $it;
        }

        if (
            (int)$it['cod_service'] === 7 &&
            (int)$it['cod_category'] === 2
        ) {
            $applicantMap[norm($it['item_name'])] = $it;
        }

        if (
            (int)$it['cod_service'] === 1 &&
            (int)$it['cod_category'] === 3
        ) {
            $alertMap[(int)$it['item_name']] = $it;
        }
    }

    $existing = $conexion->query(
        "SELECT * FROM dbo.Guarantee"
    )->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    failPage(
        'No fue posible consultar las tablas Guarantee e Item. Revisa conexion.php y los permisos de SQL Server.'
    );
}

function findName($value, $map) {
    $n = norm($value);

    if (isset($map[$n])) {
        return $map[$n];
    }

    foreach ($map as $key => $row) {
        if (
            $key !== '' &&
            (str_contains($n, $key) || str_contains($key, $n))
        ) {
            return $row;
        }
    }

    return null;
}

/*
 * Firma de duplicados:
 * - Compara los 21 campos de la garantía.
 * - Normaliza los campos enteros.
 * - Normaliza los importes a dos decimales.
 * - Normaliza las fechas a Y-m-d.
 * - Normaliza los textos con norm().
 *
 * Esta función debe usar las mismas reglas que signatureSave()
 * en guardar_garantias.php.
 */
function duplicateSignature($r) {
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

        // Mantener NULL y cadenas vacías como el mismo valor.
        if ($v === null || $v === '') {
            $values[] = null;
            continue;
        }

        // Los códigos y estados numéricos se comparan como enteros.
        if (in_array($f, $integerFields, true)) {
            if (is_numeric($v)) {
                $v = (int)$v;
            } else {
                $v = norm($v);
            }
        }

        // Los importes se comparan con dos decimales.
        elseif ($f === 'guarantee_amount') {
            if (is_numeric($v)) {
                $v = number_format((float)$v, 2, '.', '');
            } else {
                $v = norm($v);
            }
        }

        // Se elimina cualquier componente de hora de las fechas.
        elseif (in_array($f, $dateFields, true)) {
            if ($v instanceof DateTimeInterface) {
                $v = $v->format('Y-m-d');
            } else {
                $timestamp = strtotime((string)$v);

                $v = $timestamp !== false
                    ? date('Y-m-d', $timestamp)
                    : norm($v);
            }
        }

        // Los campos de texto se comparan normalizados.
        elseif (is_string($v)) {
            $v = norm($v);
        }

        $values[] = $v;
    }

    return hash(
        'sha256',
        json_encode(
            $values,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        )
    );
}

$existingSigs = [];

foreach ($existing as $row) {
    $existingSigs[duplicateSignature($row)] = true;
}

$seenExcel = [];
$totalRows = 0;

for ($row = 4; $row <= $lastRow; $row++) {
    $v = $sheet->rangeToArray(
        'A' . $row . ':P' . $row,
        null,
        true,
        false
    )[0];

    $nonEmpty = false;

    foreach ($v as $x) {
        if ($x !== null && trim((string)$x) !== '') {
            $nonEmpty = true;
            break;
        }
    }

    if (!$nonEmpty) {
        continue;
    }

    $totalRows++;

    $get = function ($col) use ($v) {
        return $v[$col - 1] ?? null;
    };

    $errs = [];
    $warn = [];

    $entity = cellText($get(1));
    $applicant = cellText($get(2));
    $num = cellText($get(3));
    $type = cellText($get(4));
    $beneficiary = cellText($get(5));
    $currencyRaw = cellText($get(6));
    $amount = $get(7);

    $issue = parseDateValue($get(8));
    $expiration = parseDateValue($get(9));

    $category = cellText($get(10));
    $statusRaw = norm($get(11));
    $procedure = cellText($get(12));
    $email = cellText($get(13));

    $ent = findName($entity, $entityMap);

    if (!$ent) {
            if (
                str_contains(norm($entity), 'servicios computacionales nova comp') ||
                str_contains(norm($entity), 'novacomp')
            ) {
                $ent = $entityMap[norm('NovaComp')] ?? null;

                if ($ent) {
                    $warn[] = 'Entidad asignada a NovaComp por coincidencia aproximada.';
                }
            } else {
                $errs[] = 'Entidad no encontrada en Item: ' .
                    $entity .
                    '; no se asignó NovaComp automáticamente.';
            }
        }


    $app = findName($applicant, $applicantMap);

    if (!$app) {
        if (
            str_contains(norm($applicant), 'servicios computacionales nova comp') ||
            str_contains(norm($applicant), 'novacomp')
        ) {
            $app = $applicantMap[norm('NovaComp')] ?? null;

            if ($app) {
                $warn[] = 'Ordenante asignado a NovaComp por coincidencia aproximada.';
            }
        } else {
            $errs[] = 'Ordenante no encontrado en Item: ' .
                $applicant .
                '; no se asignó NovaComp automáticamente.';
        }
    }

    $currency = null;

    if (
        str_contains($currencyRaw, '¢') ||
        str_contains(norm($currencyRaw), 'colon')
    ) {
        $currency = 2;
    } elseif (
        str_contains($currencyRaw, '$') ||
        str_contains(norm($currencyRaw), 'dolar')
    ) {
        $currency = 1;
    } else {
        $errs[] = 'Moneda no reconocida: ' . $currencyRaw;
    }

    $status = null;

    if (in_array($statusRaw, ['activa', 'activo', 'active'], true)) {
        $status = 1;
    } elseif ($statusRaw === 'vencido' || $statusRaw === 'vencida') {
        $status = 2;
    } elseif (
        in_array(
            $statusRaw,
            ['proximo a vencer', 'próximo a vencer', 'por vencer'],
            true
        )
    ) {
        $status = 3;
    } elseif (
        in_array(
            $statusRaw,
            ['desactivada', 'desactivado', 'inactiva', 'inactivo'],
            true
        )
    ) {
        $status = 4;
    } else {
        $errs[] = 'Estado no reconocido: ' . cellText($get(11));
    }

    if ($num === '') {
        $errs[] = 'Número de garantía vacío.';
    }

    if ($type === '') {
        $errs[] = 'Tipo vacío.';
    }

    if ($beneficiary === '') {
        $errs[] = 'Beneficiario vacío.';
    }

    if (!is_numeric($amount)) {
        $errs[] = 'Importe no numérico.';
    }

    if (!$issue) {
        $errs[] = 'Fecha de emisión inválida.';
    }

    if (!$expiration) {
        $errs[] = 'Fecha de vencimiento inválida.';
    }

    if ($category === '') {
        $errs[] = 'Categoría vacía.';
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errs[] = 'Correo de contacto inválido.';
    }

    if (mb_strlen($num) > 30) {
        $errs[] = 'El número de garantía supera 30 caracteres.';
    }

    if (mb_strlen($beneficiary) > 200) {
        $errs[] = 'El beneficiario supera 200 caracteres.';
    }

    if (mb_strlen($type) > 50) {
        $errs[] = 'El tipo supera 50 caracteres.';
    }

    if (mb_strlen($category) > 50) {
        $errs[] = 'La categoría supera 50 caracteres.';
    }

    if (mb_strlen($procedure) > 100) {
        $errs[] = 'El procedimiento supera 100 caracteres.';
    }

    if (mb_strlen($email) > 100) {
        $errs[] = 'El correo supera 100 caracteres.';
    }

    $alertDays = 30;

    // Si una columna de plazo de alerta está realmente poblada, se utiliza.
    $alertRaw = null;

    foreach ($v as $idx => $cell) {
        if (
            $idx >= 13 &&
            $cell !== null &&
            trim((string)$cell) !== ''
        ) {
            $txt = norm($cell);

            if (
                is_numeric($cell) &&
                in_array((int)$cell, [15, 30, 45, 60], true)
            ) {
                $alertRaw = (int)$cell;
            } elseif (
                preg_match(
                    '/(?:alerta|dias|días)\s*[:=-]?\s*(15|30|45|60)/u',
                    $txt,
                    $m
                )
            ) {
                $alertRaw = (int)$m[1];
            }
        }
    }

    if ($alertRaw !== null) {
        $alertDays = $alertRaw;
    }

    if (!isset($alertMap[$alertDays])) {
        $errs[] = 'No existe el plazo de alerta ' . $alertDays . ' días en Item.';
    }

    $record = [
        'guarantee_entity_service_code' => 7,
        'guarantee_entity_category_code' => 1,
        'guarantee_entity_item_code' => $ent ? (int)$ent['cod_item'] : null,

        'guarantee_applicant_service_code' => 7,
        'guarantee_applicant_category_code' => 2,
        'guarantee_applicant_item_code' => $app ? (int)$app['cod_item'] : null,

        'guarantee_number' => $num,
        'guarantee_type' => $type,
        'guarantee_beneficiary' => $beneficiary,
        'guarantee_currency' => $currency,
        'guarantee_amount' => is_numeric($amount) ? round((float)$amount, 2) : null,
        'guarantee_issue_date' => $issue,
        'guarantee_expiration_date' => $expiration,
        'guarantee_category' => $category,
        'guarantee_status' => $status,
        'guarantee_procedure' => $procedure === '' ? null : $procedure,
        'guarantee_email_contact_alert' => $email === '' ? null : $email,
        'guarantee_is_notified' => 0,

        'guarantee_alert_time_service_code' => 1,
        'guarantee_alert_time_category_code' => 3,
        'guarantee_alert_time_item_code' => isset($alertMap[$alertDays])
            ? (int)$alertMap[$alertDays]['cod_item']
            : null
    ];

    $sig = duplicateSignature($record);
    $dup = null;

    if (isset($existingSigs[$sig])) {
        $dup = 'base';
    } elseif (isset($seenExcel[$sig])) {
        $dup = 'excel';
    }

    $seenExcel[$sig] = true;

    $items[] = [
        'fila' => $row,
        'original' => array_map(
            fn($x) => $x === null ? '' : (string)$x,
            array_slice($v, 0, 13)
        ),
        'record' => $record,
        'errores' => $errs,
        'advertencias' => $warn,
        'duplicado' => $dup,
        'firma' => $sig
    ];
}

$hasErrors = false;
$baseDup = 0;
$excelDup = 0;

foreach ($items as $it) {
    if ($it['errores']) {
        $hasErrors = true;
    }

    if ($it['duplicado'] === 'base') {
        $baseDup++;
    }

    if ($it['duplicado'] === 'excel') {
        $excelDup++;
    }
}

$puedeImportar = count($items) > 0 && !$hasErrors;

$_SESSION['garantias_preview'] = [
    'records' => array_column($items, 'record'),
    'signatures' => array_column($items, 'firma'),
    'csrf' => $_SESSION['csrf_garantias']
];
?>

<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Vista previa de garantías</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 24px;
            background: #f4f6f9;
            color: #1f2937;
            font: 14px Arial, Helvetica, sans-serif;
        }

        .wrap {
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
        }

        .panel {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 24px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(15, 23, 42, .04);
        }

        h1 {
            margin: 0 0 14px;
            color: #0f172a;
            font-size: 25px;
        }

        h2 {
            margin-top: 0;
            color: #1e293b;
            font-size: 18px;
        }

        .summary {
            color: #475569;
            line-height: 1.7;
            margin-bottom: 20px;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
            gap: 14px;
        }

        .stat {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 16px;
            color: #475569;
        }

        .stat strong {
            display: block;
            margin-top: 8px;
            font-size: 27px;
            color: #0f172a;
        }

        .tablewrap {
            width: 100%;
            max-height: 68vh;
            overflow: auto;
            border: 1px solid #e2e8f0;
            border-radius: 9px;
        }

        table {
            width: 100%;
            min-width: 1450px;
            border-collapse: separate;
            border-spacing: 0;
            background: #fff;
        }

        th,
        td {
            padding: 11px 12px;
            text-align: left;
            vertical-align: top;
            line-height: 1.5;
            border-bottom: 1px solid #e5e7eb;
        }

        th {
            position: sticky;
            top: 0;
            z-index: 2;
            background: #f1f5f9;
            color: #334155;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: .03em;
            white-space: nowrap;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        tbody tr:last-child td {
            border-bottom: 0;
        }

        small {
            color: #64748b;
        }

        .pill {
            display: inline-block;
            padding: 5px 8px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .error {
            color: #991b1b;
            background: #fef2f2;
            border: 1px solid #fecaca;
            border-radius: 6px;
            padding: 7px 9px;
            margin-bottom: 5px;
        }

        .warn {
            color: #92400e;
            background: #fffbeb;
            border: 1px solid #fde68a;
            border-radius: 6px;
            padding: 7px 9px;
            margin-bottom: 5px;
        }

        .good {
            display: inline-block;
            color: #166534;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-radius: 6px;
            padding: 7px 9px;
        }

        .summary-status {
            margin: 18px 0;
            padding: 14px 16px;
            border-radius: 8px;
            line-height: 1.6;
        }

        .summary-status strong {
            display: block;
            margin-bottom: 4px;
        }

        .summary-status.good {
            color: #166534;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
        }

        .summary-status.error {
            color: #991b1b;
            background: #fef2f2;
            border: 1px solid #fecaca;
        }

        .btn {
            display: inline-block;
            border: 0;
            border-radius: 7px;
            padding: 12px 17px;
            background: #1d4ed8;
            color: #fff;
            text-decoration: none;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
            transition: background .15s ease;
        }

        .btn:hover {
            background: #1e40af;
        }

        .secondary {
            background: #475569;
        }

        .secondary:hover {
            background: #334155;
        }

        form {
            display: inline-block;
            margin-right: 8px;
        }

        @media (max-width: 700px) {
            body {
                padding: 12px;
            }

            .panel {
                padding: 16px;
            }

            h1 {
                font-size: 21px;
            }

            .stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .stat {
                min-width: 0;
            }
        }
    </style>
</head>

<body>
<main class="wrap">

    <section class="panel">
        <h1>Vista previa de importación de garantías</h1>

        <p class="summary">
            Se procesan las filas con datos. Los duplicados se omitirán;
            los errores de validación bloquean la importación completa.
            Revisa las advertencias de asignación de ordenante.
        </p>

        <div class="stats">
            <div class="stat">
                Registros leídos
                <strong><?= count($items) ?></strong>
            </div>

            <div class="stat">
                Duplicados en base
                <strong><?= $baseDup ?></strong>
            </div>

            <div class="stat">
                Duplicados en Excel
                <strong><?= $excelDup ?></strong>
            </div>

            <div class="stat">
                Filas con errores
                <strong><?= count(array_filter($items, fn($x) => count($x['errores']) > 0)) ?></strong>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="tablewrap">
            <table>
                <thead>
                    <tr>
                        <th>Fila</th>
                        <th>Entidad</th>
                        <th>Ordenante</th>
                        <th>N° Garantía</th>
                        <th>Tipo</th>
                        <th>Beneficiario</th>
                        <th>Moneda</th>
                        <th>Importe</th>
                        <th>Emisión</th>
                        <th>Vencimiento</th>
                        <th>Categoría</th>
                        <th>Estado</th>
                        <th>Duplicado</th>
                        <th>Validación / advertencias</th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($items as $it): $r = $it['record']; ?>
                        <tr>
                            <td><?= $it['fila'] ?></td>

                            <td>
                                <?= h($it['original'][0]) ?>
                                <br>
                                <small>
                                    Item <?= h($r['guarantee_entity_item_code'] ?? '—') ?>
                                </small>
                            </td>

                            <td>
                                <?= h($it['original'][1]) ?>
                                <br>
                                <small>
                                    Item <?= h($r['guarantee_applicant_item_code'] ?? '—') ?>
                                </small>
                            </td>

                            <td><?= h($r['guarantee_number']) ?></td>

                            <td><?= h($r['guarantee_type']) ?></td>

                            <td><?= h($r['guarantee_beneficiary']) ?></td>

                            <td>
                                <?= $r['guarantee_currency'] === 2
                                    ? 'Colones (2)'
                                    : ($r['guarantee_currency'] === 1 ? 'Dólares (1)' : '—') ?>
                            </td>

                            <td>
                                <?= is_numeric($r['guarantee_amount'])
                                    ? number_format($r['guarantee_amount'], 2, '.', ',')
                                    : '—' ?>
                            </td>

                            <td><?= h($r['guarantee_issue_date'] ?? '—') ?></td>

                            <td><?= h($r['guarantee_expiration_date'] ?? '—') ?></td>

                            <td><?= h($r['guarantee_category']) ?></td>

                            <td>
                                <?= h($it['original'][10]) ?>
                                (<?= h($r['guarantee_status'] ?? '—') ?>)
                            </td>

                            <td>
                                <?php if ($it['duplicado'] === 'base'): ?>
                                    <span class="pill warn">Ya existe en base</span>
                                <?php elseif ($it['duplicado'] === 'excel'): ?>
                                    <span class="pill warn">Repetido en Excel</span>
                                <?php else: ?>
                                    <span class="pill good">No duplicado</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?php foreach ($it['errores'] as $e): ?>
                                    <div class="error"><?= h($e) ?></div>
                                <?php endforeach; ?>

                                <?php foreach ($it['advertencias'] as $w): ?>
                                    <div class="warn"><?= h($w) ?></div>
                                <?php endforeach; ?>

                                <?php if (!$it['errores'] && !$it['advertencias']): ?>
                                    <span class="good">Correcto</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($puedeImportar): ?>
            <div class="summary-status good">
                <strong>No hay errores que bloqueen la importación.</strong>
                Los duplicados detectados se omitirán al guardar.
                Revisa las advertencias antes de continuar.
            </div>
        <?php else: ?>
            <div class="summary-status error">
                <strong>Importación bloqueada.</strong>
                Corrige los errores de validación o verifica que el archivo
                contenga registros antes de continuar.
            </div>
        <?php endif; ?>

        <?php if ($puedeImportar): ?>
            <form
                action="guardar_garantias.php"
                method="post"
                onsubmit="return confirm('¿Confirmas la importación? Los duplicados se omitirán y no se modificarán registros existentes.');"
            >
                <input
                    type="hidden"
                    name="csrf_garantias"
                    value="<?= h($_SESSION['csrf_garantias']) ?>"
                >

                <button class="btn" type="submit">
                    Confirmar importación
                </button>

                <a class="btn secondary" href="impcontratos.php">
                    Cancelar
                </a>
            </form>
        <?php else: ?>
            <a class="btn secondary" href="impcontratos.php">
                Volver y corregir el Excel
            </a>
        <?php endif; ?>
    </section>

</main>
</body>
</html>
