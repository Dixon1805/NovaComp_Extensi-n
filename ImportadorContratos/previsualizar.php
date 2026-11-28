
<?php

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/conexion.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

$erroresGenerales = [];
$registros = [];
$datosImportacion = [];
$columnas = [];
$catalogo = [];
$personasExistentes = [];
$firmasBaseDatos = [];
$firmasExcel = [];
$duplicados = [];

function h($valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function normalizar($valor): string
{
    if ($valor === null) {
        return '';
    }

    $texto = str_replace("\xC2\xA0", ' ', (string)$valor);
    $texto = trim($texto);
    $texto = mb_strtolower($texto, 'UTF-8');

    return trim(preg_replace('/\s+/', ' ', strtr($texto, [
        'á' => 'a', 'é' => 'e', 'í' => 'i',
        'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n'
    ])));
}

function vacio($valor): bool
{
    return $valor === null || trim((string)$valor) === '';
}

function fechaExcel($valor): ?DateTimeImmutable
{
    if ($valor === null || trim((string)$valor) === '') {
        return null;
    }

    try {
        if (is_numeric($valor)) {
            $fecha = ExcelDate::excelToDateTimeObject((float)$valor);
            return new DateTimeImmutable($fecha->format('Y-m-d'));
        }

        $texto = trim((string)$valor);

        foreach ([
            '!d/m/Y', '!j/n/Y', '!d-m-Y', '!j-n-Y',
            '!Y-m-d', '!d/m/y', '!j/n/y'
        ] as $formato) {
            $fecha = DateTimeImmutable::createFromFormat($formato, $texto);
            $info = DateTimeImmutable::getLastErrors();

            if (
                $fecha !== false &&
                ($info === false ||
                    ($info['warning_count'] === 0 &&
                     $info['error_count'] === 0))
            ) {
                return new DateTimeImmutable($fecha->format('Y-m-d'));
            }
        }

        $textoNormalizado = normalizar($texto);

        $meses = [
            'enero' => 1, 'febrero' => 2, 'marzo' => 3,
            'abril' => 4, 'mayo' => 5, 'junio' => 6,
            'julio' => 7, 'agosto' => 8, 'septiembre' => 9,
            'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11,
            'diciembre' => 12
        ];

        if (preg_match(
            '/^(\d{1,2})\s+de\s+([a-z]+)\s+de\s+(\d{4})$/',
            $textoNormalizado,
            $m
        )) {
            $dia = (int)$m[1];
            $mes = $meses[$m[2]] ?? 0;
            $anio = (int)$m[3];

            if ($mes && checkdate($mes, $dia, $anio)) {
                return new DateTimeImmutable(
                    sprintf('%04d-%02d-%02d', $anio, $mes, $dia)
                );
            }
        }
    } catch (Throwable $e) {
        return null;
    }

    return null;
}

function calcularRenovacion(
    DateTimeImmutable $inicio,
    int $meses
): DateTimeImmutable {
    $primerDia = $inicio->modify('first day of this month');
    $mesDestino = $primerDia->modify('+' . $meses . ' months');

    $diaOriginal = (int)$inicio->format('d');
    $ultimoDia = (int)$mesDestino->format('t');

    $fechaAjustada = $mesDestino->setDate(
        (int)$mesDestino->format('Y'),
        (int)$mesDestino->format('m'),
        min($diaOriginal, $ultimoDia)
    );

    return $fechaAjustada->modify('-1 day');
}

function valorMeses($valor): ?int
{
    $texto = normalizar($valor);

    if ($texto === '') {
        return null;
    }

    if (preg_match('/^\s*(\d+)/', $texto, $m)) {
        $meses = (int)$m[1];
        return $meses > 0 ? $meses : null;
    }

    return null;
}

function valorDecimal($valor): ?float
{
    if ($valor === null || trim((string)$valor) === '') {
        return null;
    }

    if (is_numeric($valor)) {
        return (float)$valor;
    }

    $texto = trim((string)$valor);
    $texto = str_replace(['$', '₡', ' '], '', $texto);

    if (str_contains($texto, '.') && str_contains($texto, ',')) {
        $texto = str_replace(',', '', $texto);
    } elseif (str_contains($texto, ',') && !str_contains($texto, '.')) {
        $texto = str_replace(',', '.', $texto);
    }

    return is_numeric($texto) ? (float)$texto : null;
}

function esSi($valor): ?int
{
    $v = normalizar($valor);

    if (in_array($v, ['si', 's', 'yes', 'y', 'true', '1'], true)) {
        return 1;
    }

    if (in_array($v, ['no', 'n', 'false', '0'], true)) {
        return 0;
    }

    return null;
}

function nombreFecha(?DateTimeImmutable $fecha): string
{
    return $fecha ? $fecha->format('d/m/Y') : '—';
}

function obtenerColumna(array $encabezados, array $posibles): ?int
{
    foreach ($encabezados as $indice => $encabezado) {
        if (in_array(normalizar($encabezado), $posibles, true)) {
            return $indice;
        }
    }

    return null;
}

function leerDato(array $fila, array $columnas, string $nombre)
{
    return isset($columnas[$nombre])
        ? ($fila[$columnas[$nombre]] ?? null)
        : null;
}

function catalogoId($valor, int $categoria, array $catalogo): ?int
{
    $nombre = normalizar($valor);

    if ($nombre === '') {
        return null;
    }

    if ($categoria === 9 && $nombre === 'cr') {
        $nombre = 'costa rica';
    }

    if ($categoria === 5 && $nombre === 'bncr') {
        $nombre = 'banco nacional de costa rica';
    }

    if ($categoria === 8 && in_array($nombre, ['-', 'n/a'], true)) {
        return null;
    }

    return $catalogo[$categoria][$nombre] ?? null;
}

function textoErrores(array $lista): string
{
    return $lista ? implode(' ', $lista) : '—';
}

/*
 * Estos campos deben coincidir exactamente con guardar.php.
 */
function camposComparacion(): array
{
    return [
        'Sociedad_a', 'Sociedad_b', 'Sociedad_c',
        'Tipo_Persona_a', 'Tipo_Persona_b', 'Tipo_Persona_c',
        'Unidad_a', 'Unidad_b', 'Unidad_c',
        'Cliente_a', 'Cliente_b', 'Cliente_c',
        'Dm_a', 'Dm_b', 'Dm_c',
        'Salario', 'Fecha_Inicial', 'Vigencia', 'Prox_Renovacion',
        'Detalles', 'Dias_libres',
        'Feriados_a', 'Feriados_b', 'Feriados_c',
        'Bono_Aguinaldo', 'Bono_Wellness', 'Alquiler',
        'Estado_a', 'Estado_b', 'Estado_c',
        'Impuesto_a', 'Impuesto_b', 'Impuesto_c'
    ];
}

/*
 * Misma normalización que utiliza guardar.php.
 */
function normalizarValorComparacion(string $campo, $valor): string
{
    if ($valor === null || $valor === '') {
        return 'NULL';
    }

    if (in_array($campo, [
        'Fecha_Inicial', 'Prox_Renovacion'
    ], true)) {
        $texto = (string)$valor;

        try {
            return (new DateTimeImmutable($texto))->format('Y-m-d');
        } catch (Throwable $e) {
            return $texto;
        }
    }

    if (in_array($campo, ['Salario', 'Dias_libres'], true)) {
        return number_format((float)$valor, 2, '.', '');
    }

    if (in_array($campo, [
        'Sociedad_a', 'Sociedad_b', 'Sociedad_c',
        'Tipo_Persona_a', 'Tipo_Persona_b', 'Tipo_Persona_c',
        'Unidad_a', 'Unidad_b', 'Unidad_c',
        'Cliente_a', 'Cliente_b', 'Cliente_c',
        'Dm_a', 'Dm_b', 'Dm_c', 'Vigencia',
        'Feriados_a', 'Feriados_b', 'Feriados_c',
        'Bono_Aguinaldo', 'Bono_Wellness', 'Alquiler',
        'Estado_a', 'Estado_b', 'Estado_c',
        'Impuesto_a', 'Impuesto_b', 'Impuesto_c'
    ], true)) {
        return (string)(int)$valor;
    }

    return trim((string)$valor);
}

function firmaContratoPreview(array $registro): string
{
    $firma = [
        'cedula' => trim((string)($registro['__cedula'] ??
                                  $registro['cedula'] ?? ''))
    ];

    foreach (camposComparacion() as $campo) {
        $firma[$campo] = normalizarValorComparacion(
            $campo,
            $registro[$campo] ?? null
        );
    }

    return hash(
        'sha256',
        json_encode(
            $firma,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        )
    );
}

/*
 * Procesar el archivo Excel.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $erroresGenerales[] =
        'Selecciona primero un archivo desde el importador.';
} elseif (
    !isset($_FILES['archivo_excel']) ||
    $_FILES['archivo_excel']['error'] !== UPLOAD_ERR_OK
) {
    $erroresGenerales[] = 'No se recibió correctamente el archivo.';
} else {
    $archivo = $_FILES['archivo_excel']['tmp_name'];
    $nombreArchivo = $_FILES['archivo_excel']['name'];
    $extension = strtolower(pathinfo($nombreArchivo, PATHINFO_EXTENSION));

    if (!in_array($extension, ['xlsx', 'xls'], true)) {
        $erroresGenerales[] =
            'Solo se permiten archivos .xlsx y .xls.';
    } else {
        try {
            $lector = IOFactory::createReaderForFile($archivo);
            $lector->setReadDataOnly(true);

            $libro = $lector->load($archivo);
            $hoja = $libro->getSheet(0);

            $ultimaFila = $hoja->getHighestDataRow();
            $ultimaColumna = Coordinate::columnIndexFromString(
                $hoja->getHighestDataColumn()
            );

            $encabezados = [];

            for ($col = 1; $col <= $ultimaColumna; $col++) {
                $encabezados[] = $hoja->getCell(
                    Coordinate::stringFromColumnIndex($col) . '1'
                )->getValue();
            }

            $definicion = [
                'cedula' => ['cedula', 'identificacion'],
                'nombre' => ['nombre'],
                'nacionalidad' => ['nacionalidad'],
                'sociedad' => ['sociedad'],
                'tipo_persona' => [
                    'pers. fisica/juridica',
                    'pers fisica/juridica',
                    'tipo persona'
                ],
                'unidad' => ['unidad'],
                'cliente' => ['cliente'],
                'dm' => ['dm'],
                'salario' => ['salario'],
                'inicio' => [
                    'firma inicial',
                    'fecha inicial',
                    'fecha de ingreso'
                ],
                'vigencia' => ['vigencia'],
                'renovacion' => ['proxima renovacion', 'renovacion'],
                'mes' => ['mes'],
                'anio' => ['ano de renovacion'],
                'detalles' => ['detalles'],
                'dias_libres' => ['dias libres al ano', 'dias libres'],
                'feriados' => ['feriados'],
                'aguinaldo' => ['bono equivalente a aguinaldo', 'aguinaldo'],
                'wellness' => ['wellness bonus', 'wellness'],
                'alquiler' => ['alquiler de equipo', 'alquiler'],
                'estado' => ['estado'],
                'impuesto' => ['impuesto']
            ];

            foreach ($definicion as $clave => $posibles) {
                $indice = obtenerColumna($encabezados, $posibles);

                if ($indice !== null) {
                    $columnas[$clave] = $indice;
                }
            }

            $obligatorias = [
                'cedula', 'nombre', 'sociedad', 'tipo_persona',
                'unidad', 'cliente', 'dm', 'salario', 'inicio',
                'vigencia', 'dias_libres', 'feriados', 'estado'
            ];

            foreach ($obligatorias as $campo) {
                if (!isset($columnas[$campo])) {
                    $erroresGenerales[] =
                        'Falta una columna obligatoria: ' .
                        implode(' / ', $definicion[$campo]) . '.';
                }
            }

            if (!$erroresGenerales) {
                /*
                 * Cargar catálogos activos.
                 */
                $consulta = $conexion->query(
                    "SELECT cod_category, cod_item, item_name
                     FROM Item
                     WHERE cod_service = 10
                       AND item_is_active = 1"
                );

                foreach ($consulta->fetchAll(PDO::FETCH_ASSOC) as $item) {
                    $categoria = (int)$item['cod_category'];

                    $catalogo[$categoria][normalizar($item['item_name'])] =
                        (int)$item['cod_item'];
                }

                /*
                 * Cargar personas existentes y nacionalidad.
                 */
                $consultaPersonas = $conexion->query(
                    "SELECT
                        p.Identificacion,
                        p.Nac_c,
                        i.item_name AS Nacionalidad
                     FROM Datos_Personales p
                     LEFT JOIN Item i
                        ON i.cod_service = 10
                       AND i.cod_category = 6
                       AND i.cod_item = p.Nac_c"
                );

                foreach (
                    $consultaPersonas->fetchAll(PDO::FETCH_ASSOC)
                    as $personaExistente
                ) {
                    $identificacionExistente = trim(
                        (string)$personaExistente['Identificacion']
                    );

                    $personasExistentes[$identificacionExistente] = [
                        'nacionalidad_c' =>
                            $personaExistente['Nac_c'] === null
                                ? null
                                : (int)$personaExistente['Nac_c'],
                        'nacionalidad_nombre' =>
                            $personaExistente['Nacionalidad'] ?? null
                    ];
                }

                /*
                 * Cargar las firmas de contratos existentes.
                 * Se usa la misma firma que guardar.php.
                 */
                $consultaContratos = $conexion->query(
                    "SELECT p.Identificacion AS __cedula, c.*
                     FROM contratos c
                     INNER JOIN Datos_Personales p
                        ON p.id_Persona = c.id_Persona"
                );

                foreach (
                    $consultaContratos->fetchAll(PDO::FETCH_ASSOC)
                    as $contratoExistente
                ) {
                    $firma = firmaContratoPreview($contratoExistente);
                    $firmasBaseDatos[$firma] = true;
                }

                /*
                 * Recorrer filas del Excel.
                 */
                for (
                    $numeroFila = 2;
                    $numeroFila <= $ultimaFila;
                    $numeroFila++
                ) {
                    $fila = [];
                    $filaVacia = true;

                    for ($col = 1; $col <= $ultimaColumna; $col++) {
                        $coordenada =
                            Coordinate::stringFromColumnIndex($col) .
                            $numeroFila;

                        $celda = $hoja->getCell($coordenada);
                        $fila[] = $celda->getFormattedValue();

                        if (!vacio($celda->getValue())) {
                            $filaVacia = false;
                        }
                    }

                    if ($filaVacia) {
                        continue;
                    }

                    $errores = [];
                    $advertencias = [];
                    $duplicado = null;

                    $cedula = trim(
                        (string)leerDato($fila, $columnas, 'cedula')
                    );

                    $nombre = trim(
                        (string)leerDato($fila, $columnas, 'nombre')
                    );

                    $sociedad = leerDato($fila, $columnas, 'sociedad');
                    $tipoPersona = leerDato($fila, $columnas, 'tipo_persona');
                    $unidad = leerDato($fila, $columnas, 'unidad');
                    $cliente = leerDato($fila, $columnas, 'cliente');
                    $dm = leerDato($fila, $columnas, 'dm');

                    $salario = valorDecimal(
                        leerDato($fila, $columnas, 'salario')
                    );

                    $vigencia = valorMeses(
                        leerDato($fila, $columnas, 'vigencia')
                    );

                    $detalles = leerDato($fila, $columnas, 'detalles');

                    $diasLibres = valorDecimal(
                        leerDato($fila, $columnas, 'dias_libres')
                    );

                    $feriados = leerDato($fila, $columnas, 'feriados');
                    $estado = leerDato($fila, $columnas, 'estado');
                    $impuesto = leerDato($fila, $columnas, 'impuesto');
                    $nacionalidad = leerDato($fila, $columnas, 'nacionalidad');

                    $inicioColumna = Coordinate::stringFromColumnIndex(
                        $columnas['inicio'] + 1
                    ) . $numeroFila;

                    $inicio = fechaExcel(
                        $hoja->getCell($inicioColumna)->getValue()
                    );

                    $renovacionExcel = null;

                    if (isset($columnas['renovacion'])) {
                        $renovacionColumna =
                            Coordinate::stringFromColumnIndex(
                                $columnas['renovacion'] + 1
                            ) . $numeroFila;

                        $renovacionExcel = fechaExcel(
                            $hoja->getCell($renovacionColumna)->getValue()
                        );
                    }

                    $renovacion = null;

                    if ($cedula === '') {
                        $errores[] = 'La cédula está vacía.';
                    }

                    if ($nombre === '') {
                        $errores[] = 'El nombre está vacío.';
                    }

                    if ($inicio === null) {
                        $errores[] =
                            'Fecha inicial vacía o no reconocida.';
                    }

                    if ($vigencia === null) {
                        $errores[] =
                            'La vigencia debe indicar meses enteros.';
                    }

                    if ($salario === null || $salario < 0) {
                        $errores[] =
                            'El salario está vacío o no es válido.';
                    }

                    if (
                        $diasLibres === null ||
                        $diasLibres < 0 ||
                        floor($diasLibres) != $diasLibres
                    ) {
                        $errores[] =
                            'Los días libres deben ser un número entero.';
                    }

                    $sociedadId = catalogoId($sociedad, 4, $catalogo);
                    $tipoPersonaId = catalogoId($tipoPersona, 1, $catalogo);
                    $unidadId = catalogoId($unidad, 2, $catalogo);
                    $clienteId = catalogoId($cliente, 5, $catalogo);
                    $dmId = catalogoId($dm, 3, $catalogo);
                    $feriadosId = catalogoId($feriados, 9, $catalogo);
                    $estadoId = catalogoId($estado, 7, $catalogo);

                    foreach ([
                        'Sociedad' => $sociedadId,
                        'Tipo de persona' => $tipoPersonaId,
                        'Unidad' => $unidadId,
                        'Cliente' => $clienteId,
                        'DM' => $dmId,
                        'Feriados' => $feriadosId,
                        'Estado' => $estadoId
                    ] as $etiqueta => $id) {
                        if ($id === null) {
                            $errores[] = $etiqueta . ' no reconocido.';
                        }
                    }

                    $nacionalidadId = null;

                    if (!vacio($nacionalidad)) {
                        $nacionalidadId = catalogoId(
                            $nacionalidad,
                            6,
                            $catalogo
                        );

                        if ($nacionalidadId === null) {
                            $errores[] =
                                'Nacionalidad no reconocida: ' .
                                (string)$nacionalidad;
                        }
                    }

                    /*
                     * Advertencia si la nacionalidad difiere.
                     */
                    if (
                        $cedula !== '' &&
                        isset($personasExistentes[$cedula]) &&
                        (
                            vacio($nacionalidad) ||
                            $nacionalidadId !== null
                        )
                    ) {
                        $nacionalidadRegistradaId =
                            $personasExistentes[$cedula]['nacionalidad_c'];

                        if ($nacionalidadId !== $nacionalidadRegistradaId) {
                            $nacionalidadRegistrada =
                                $personasExistentes[$cedula]
                                    ['nacionalidad_nombre'];

                            if (
                                $nacionalidadRegistrada === null &&
                                $nacionalidadRegistradaId !== null
                            ) {
                                $nacionalidadRegistrada =
                                    'código ' . $nacionalidadRegistradaId;
                            }

                            if ($nacionalidadRegistrada === null) {
                                $nacionalidadRegistrada =
                                    'Sin nacionalidad registrada';
                            }

                            $nacionalidadExcel = vacio($nacionalidad)
                                ? 'Sin nacionalidad en el Excel'
                                : trim((string)$nacionalidad);

                            $advertencias[] =
                                'La nacionalidad es diferente a la ya ' .
                                'registrada. En la base de datos: ' .
                                $nacionalidadRegistrada .
                                '. En el Excel: ' . $nacionalidadExcel .
                                '. Se conservará la nacionalidad registrada.';
                        }
                    }

                    $impuestoId = null;

                    if (!vacio($impuesto)) {
                        $impuestoId = catalogoId(
                            $impuesto,
                            8,
                            $catalogo
                        );

                        if (
                            $impuestoId === null &&
                            !in_array(
                                normalizar($impuesto),
                                ['-', 'n/a'],
                                true
                            )
                        ) {
                            $errores[] =
                                'Impuesto no reconocido: ' .
                                (string)$impuesto;
                        }
                    }

                    $aguinaldo = esSi(
                        leerDato($fila, $columnas, 'aguinaldo')
                    );

                    $wellness = esSi(
                        leerDato($fila, $columnas, 'wellness')
                    );

                    $alquiler = esSi(
                        leerDato($fila, $columnas, 'alquiler')
                    );

                    if ($aguinaldo === null) {
                        $errores[] =
                            'Bono de aguinaldo debe ser Sí o No.';
                    }

                    if ($wellness === null) {
                        $errores[] =
                            'Wellness Bonus debe ser Sí o No.';
                    }

                    if ($alquiler === null) {
                        $errores[] =
                            'Alquiler de equipo debe ser Sí o No.';
                    }

                    /*
                     * Calcular renovación.
                     */
                    if ($inicio !== null && $vigencia !== null) {
                        $renovacion = calcularRenovacion(
                            $inicio,
                            $vigencia
                        );

                        if (
                            $renovacionExcel !== null &&
                            $renovacionExcel->format('Y-m-d') !==
                            $renovacion->format('Y-m-d')
                        ) {
                            $advertencias[] =
                                'La renovación del Excel (' .
                                nombreFecha($renovacionExcel) .
                                ') difiere de la calculada (' .
                                nombreFecha($renovacion) .
                                '). Se usará la calculada.';
                        }

                        $mesAuxiliar = leerDato(
                            $fila,
                            $columnas,
                            'mes'
                        );

                        $anioAuxiliar = leerDato(
                            $fila,
                            $columnas,
                            'anio'
                        );

                        if (
                            !vacio($mesAuxiliar) &&
                            (int)$mesAuxiliar !==
                            (int)$renovacion->format('n')
                        ) {
                            $advertencias[] =
                                'El mes auxiliar no coincide con la ' .
                                'renovación calculada.';
                        }

                        if (
                            !vacio($anioAuxiliar) &&
                            (int)$anioAuxiliar !==
                            (int)$renovacion->format('Y')
                        ) {
                            $advertencias[] =
                                'El año auxiliar no coincide con la ' .
                                'renovación calculada.';
                        }
                    }

                    /*
                     * Preparar el contrato exactamente como guardar.php.
                     * Solo se comprueba duplicidad si no tiene errores.
                     */
                    if (!$errores) {
                        $contratoComparacion = [
                            '__cedula' => $cedula,

                            'Sociedad_a' => 10,
                            'Sociedad_b' => 4,
                            'Sociedad_c' => $sociedadId,

                            'Tipo_Persona_a' => 10,
                            'Tipo_Persona_b' => 1,
                            'Tipo_Persona_c' => $tipoPersonaId,

                            'Unidad_a' => 10,
                            'Unidad_b' => 2,
                            'Unidad_c' => $unidadId,

                            'Cliente_a' => 10,
                            'Cliente_b' => 5,
                            'Cliente_c' => $clienteId,

                            'Dm_a' => 10,
                            'Dm_b' => 3,
                            'Dm_c' => $dmId,

                            'Salario' => $salario,
                            'Fecha_Inicial' => $inicio->format('Y-m-d'),
                            'Vigencia' => $vigencia,
                            'Prox_Renovacion' => $renovacion->format('Y-m-d'),

                            'Detalles' => vacio($detalles)
                                ? ''
                                : trim((string)$detalles),

                            'Dias_libres' => $diasLibres,

                            'Feriados_a' => 10,
                            'Feriados_b' => 9,
                            'Feriados_c' => $feriadosId,

                            'Bono_Aguinaldo' => $aguinaldo,
                            'Bono_Wellness' => $wellness,
                            'Alquiler' => $alquiler,

                            'Estado_a' => 10,
                            'Estado_b' => 7,
                            'Estado_c' => $estadoId,

                            'Impuesto_a' => $impuestoId === null
                                ? null : 10,
                            'Impuesto_b' => $impuestoId === null
                                ? null : 8,
                            'Impuesto_c' => $impuestoId
                        ];

                        $firma = firmaContratoPreview(
                            $contratoComparacion
                        );

                        if (isset($firmasBaseDatos[$firma])) {
                            $duplicado = [
                                'motivo' => 'Ya existe en la base de datos',
                                'clase' => 'base'
                            ];
                        } elseif (isset($firmasExcel[$firma])) {
                            $duplicado = [
                                'motivo' => 'Repetido en el Excel',
                                'clase' => 'excel'
                            ];
                        } else {
                            $firmasExcel[$firma] = true;
                        }

                        if ($duplicado !== null) {
                            $duplicados[] = [
                                'fila' => $numeroFila,
                                'cedula' => $cedula,
                                'nombre' => $nombre,
                                'motivo' => $duplicado['motivo'],
                                'clase' => $duplicado['clase']
                            ];
                        }
                    }

                    $registroVista = [
                        'fila' => $numeroFila,
                        'cedula' => $cedula,
                        'nombre' => $nombre,
                        'inicio' => $inicio,
                        'vigencia' => $vigencia,
                        'renovacion' => $renovacion,
                        'salario' => $salario,
                        'errores' => $errores,
                        'advertencias' => $advertencias,
                        'duplicado' => $duplicado
                    ];

                    $registros[] = $registroVista;

                    /*
                     * Datos que recibe guardar.php.
                     */
                    $datosImportacion[] = [
                        'cedula' => $cedula,
                        'nombre' => $nombre,
                        'nacionalidad_c' => $nacionalidadId,

                        'sociedad_c' => $sociedadId,
                        'tipo_persona_c' => $tipoPersonaId,
                        'unidad_c' => $unidadId,
                        'cliente_c' => $clienteId,
                        'dm_c' => $dmId,
                        'feriados_c' => $feriadosId,
                        'estado_c' => $estadoId,
                        'impuesto_c' => $impuestoId,

                        'salario' => $salario,
                        'fecha_inicial' => $inicio
                            ? $inicio->format('Y-m-d') : null,
                        'vigencia' => $vigencia,
                        'prox_renovacion' => $renovacion
                            ? $renovacion->format('Y-m-d') : null,

                        'detalles' => vacio($detalles)
                            ? null : trim((string)$detalles),

                        'dias_libres' => $diasLibres,
                        'bono_aguinaldo' => $aguinaldo,
                        'bono_wellness' => $wellness,
                        'alquiler' => $alquiler,
                        'errores' => $errores
                    ];
                }
            }
        } catch (Throwable $e) {
            $erroresGenerales[] =
                'No se pudo procesar el archivo: ' . $e->getMessage();
        }
    }
}

/*
 * Resumen de validaciones y duplicados.
 */
$totalRegistros = count($registros);
$totalConErrores = 0;
$totalConAdvertencias = 0;
$totalDuplicadosBase = 0;
$totalDuplicadosExcel = 0;

foreach ($registros as $registro) {
    if ($registro['errores']) {
        $totalConErrores++;
    }

    if ($registro['advertencias']) {
        $totalConAdvertencias++;
    }

    if ($registro['duplicado'] !== null) {
        if ($registro['duplicado']['clase'] === 'base') {
            $totalDuplicadosBase++;
        } else {
            $totalDuplicadosExcel++;
        }
    }
}

$totalDuplicados = count($duplicados);

$puedeImportar =
    !$erroresGenerales &&
    $totalRegistros > 0 &&
    $totalConErrores === 0;

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Vista previa de contratos</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 24px;
            font-family: Arial, Helvetica, sans-serif;
            color: #202938;
            background: #f4f6f9;
        }

        .contenedor {
            max-width: 1500px;
            margin: 0 auto;
        }

        .panel {
            margin-bottom: 22px;
            padding: 24px;
            background: #fff;
            border: 1px solid #e1e6ed;
            border-radius: 12px;
        }

        h1, h2 {
            margin-top: 0;
        }

        .resumen {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin: 20px 0;
        }

        .indicador {
            min-width: 155px;
            padding: 16px;
            background: #f7f9fc;
            border: 1px solid #e0e6ee;
            border-radius: 9px;
        }

        .indicador strong {
            display: block;
            margin-top: 8px;
            font-size: 24px;
        }

        .tabla-contenedor {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
        }

        th, td {
            padding: 12px;
            text-align: left;
            vertical-align: top;
            border-bottom: 1px solid #e3e8ef;
            font-size: 13px;
            line-height: 1.5;
        }

        th {
            color: #334155;
            background: #f3f6fa;
            white-space: nowrap;
        }

        .error {
            color: #a52222;
        }

        .advertencia {
            color: #825a00;
        }

        .correcto {
            color: #176b42;
        }

        .duplicado {
            color: #a52222;
            font-weight: bold;
        }

        .duplicado-excel {
            color: #825a00;
            font-weight: bold;
        }

        .boton {
            display: inline-block;
            margin: 16px 10px 0 0;
            padding: 12px 18px;
            color: white;
            text-decoration: none;
            background: #1e4f91;
            border: 0;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
        }

        .boton-confirmar {
            background: #187447;
        }

        .alerta {
            padding: 14px;
            margin-bottom: 12px;
            color: #9b2222;
            background: #fff0f0;
            border: 1px solid #f1caca;
            border-radius: 8px;
            overflow-wrap: anywhere;
        }

        .alerta-duplicados {
            padding: 16px;
            margin: 20px 0;
            color: #825a00;
            background: #fff8e6;
            border: 1px solid #ead59c;
            border-radius: 9px;
            line-height: 1.6;
        }

        .nota {
            color: #4b5563;
            line-height: 1.6;
        }

        .etiqueta {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 5px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .etiqueta-base {
            color: #a52222;
            background: #ffe8e8;
        }

        .etiqueta-excel {
            color: #825a00;
            background: #fff0c2;
        }

        details {
            margin-top: 18px;
            border: 1px solid #e1e6ed;
            border-radius: 8px;
            overflow: hidden;
        }

        summary {
            padding: 14px;
            cursor: pointer;
            font-weight: bold;
            background: #f7f9fc;
        }

        details .tabla-contenedor {
            padding: 0 12px 12px;
        }

        @media (max-width: 600px) {
            body {
                padding: 12px;
            }

            .panel {
                padding: 16px;
            }

            .indicador {
                flex: 1 1 130px;
            }
        }
    </style>
</head>
<body>
<main class="contenedor">
    <section class="panel">
        <h1>Vista previa de contratos</h1>

        <p class="nota">
            Revisa los datos antes de continuar. Todavía no se ha guardado
            información en SQL Server. Los contratos duplicados se omitirán
            al guardar, mientras que los contratos diferentes sí podrán
            importarse.
        </p>

        <a class="boton" href="impcontratos.php">
            Volver al importador
        </a>

        <?php foreach ($erroresGenerales as $error): ?>
            <div class="alerta"><?= h($error) ?></div>
        <?php endforeach; ?>

        <?php if (!$erroresGenerales && $totalRegistros > 0): ?>

            <div class="resumen">
                <div class="indicador">
                    Registros revisados
                    <strong><?= $totalRegistros ?></strong>
                </div>

                <div class="indicador">
                    Con errores
                    <strong class="<?= $totalConErrores
                        ? 'error' : 'correcto' ?>">
                        <?= $totalConErrores ?>
                    </strong>
                </div>

                <div class="indicador">
                    Con advertencias
                    <strong class="<?= $totalConAdvertencias
                        ? 'advertencia' : 'correcto' ?>">
                        <?= $totalConAdvertencias ?>
                    </strong>
                </div>

                <div class="indicador">
                    Duplicados detectados
                    <strong class="<?= $totalDuplicados
                        ? 'error' : 'correcto' ?>">
                        <?= $totalDuplicados ?>
                    </strong>
                </div>
            </div>

            <?php if ($totalDuplicados > 0): ?>
                <div class="alerta-duplicados">
                    <strong>Atención: se detectaron
                        <?= $totalDuplicados ?> contrato(s) duplicado(s).</strong>

                    <br>
                    Ya existen en la base de datos:
                    <strong><?= $totalDuplicadosBase ?></strong>.

                    <br>
                    Repetidos dentro del Excel:
                    <strong><?= $totalDuplicadosExcel ?></strong>.

                    <br><br>
                    Puedes cancelar la operación o continuar. Si continúas,
                    estos registros duplicados serán omitidos
                    ; los contratos que no sean
                    duplicados se procesarán normalmente.
                </div>

                <details open>
                    <summary>
                        Ver detalle de los <?= $totalDuplicados ?>
                        contratos duplicados
                    </summary>

                    <div class="tabla-contenedor">
                        <table>
                            <thead>
                            <tr>
                                <th>Fila Excel</th>
                                <th>Cédula</th>
                                <th>Nombre</th>
                                <th>Motivo</th>
                            </tr>
                            </thead>

                            <tbody>
                            <?php foreach ($duplicados as $duplicado): ?>
                                <tr>
                                    <td><?= h($duplicado['fila']) ?></td>
                                    <td><?= h($duplicado['cedula']) ?></td>
                                    <td><?= h($duplicado['nombre']) ?></td>
                                    <td>
                                        <?php if (
                                            $duplicado['clase'] === 'base'
                                        ): ?>
                                            <span class="etiqueta etiqueta-base">
                                                Ya existe en la base de datos
                                            </span>
                                        <?php else: ?>
                                            <span class="etiqueta etiqueta-excel">
                                                Repetido en el Excel
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
            <?php else: ?>
                <p class="correcto">
                    No se detectaron contratos duplicados.
                </p>
            <?php endif; ?>

            <div class="tabla-contenedor">
                <table>
                    <thead>
                    <tr>
                        <th>Fila Excel</th>
                        <th>Cédula</th>
                        <th>Nombre</th>
                        <th>Firma inicial</th>
                        <th>Vigencia</th>
                        <th>Renovación calculada</th>
                        <th>Salario</th>
                        <th>Estado de duplicidad</th>
                        <th>Errores</th>
                        <th>Advertencias</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($registros as $registro): ?>
                        <tr>
                            <td><?= h($registro['fila']) ?></td>
                            <td><?= h($registro['cedula']) ?></td>
                            <td><?= h($registro['nombre']) ?></td>

                            <td>
                                <?= h(nombreFecha($registro['inicio'])) ?>
                            </td>

                            <td>
                                <?= $registro['vigencia'] !== null
                                    ? h($registro['vigencia'] . ' meses')
                                    : '—' ?>
                            </td>

                            <td>
                                <?= h(nombreFecha($registro['renovacion'])) ?>
                            </td>

                            <td>
                                <?= $registro['salario'] !== null
                                    ? '$' . h(number_format(
                                        $registro['salario'],
                                        2,
                                        '.',
                                        ','
                                    ))
                                    : '—' ?>
                            </td>

                            <td>
                                <?php if ($registro['duplicado'] === null): ?>
                                    <span class="correcto">No duplicado</span>
                                <?php elseif (
                                    $registro['duplicado']['clase'] === 'base'
                                ): ?>
                                    <span class="duplicado">
                                        Ya existe en la base de datos
                                    </span>
                                <?php else: ?>
                                    <span class="duplicado-excel">
                                        Repetido en el Excel
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td class="<?= $registro['errores']
                                ? 'error' : 'correcto' ?>">
                                <?= h(textoErrores($registro['errores'])) ?>
                            </td>

                            <td class="<?= $registro['advertencias']
                                ? 'advertencia' : '' ?>">
                                <?= h(textoErrores(
                                    $registro['advertencias']
                                )) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($puedeImportar): ?>
                <p class="correcto">
                    No se encontraron errores de validación.
                    <?php if ($totalDuplicados > 0): ?>
                        Los duplicados detectados se omitirán al guardar.
                    <?php else: ?>
                        Puedes confirmar la importación.
                    <?php endif; ?>
                    Revisa las advertencias antes de continuar.
                </p>

                <form
                    action="guardar.php"
                    method="POST"
                    onsubmit="return confirmarImportacion();"
                >
                    <input
                        type="hidden"
                        name="datos_importacion"
                        value="<?= h(json_encode(
                            $datosImportacion,
                            JSON_UNESCAPED_UNICODE |
                            JSON_UNESCAPED_SLASHES
                        )) ?>"
                    >

                    <button
                        class="boton boton-confirmar"
                        type="submit"
                    >
                        Continuar con la importación
                    </button>

                    <a class="boton" href="impcontratos.php">
                        Cancelar y volver
                    </a>
                </form>

                <script>
                    function confirmarImportacion() {
                        const duplicados = <?= (int)$totalDuplicados ?>;
                        const enBase = <?= (int)$totalDuplicadosBase ?>;
                        const enExcel = <?= (int)$totalDuplicadosExcel ?>;

                        let mensaje =
                            '¿Confirmas la importación de los contratos?';

                        if (duplicados > 0) {
                            mensaje =
                                'ATENCIÓN: se detectaron ' + duplicados +
                                ' contrato(s) duplicado(s).\n\n' +
                                'Ya existentes en la base de datos: ' +
                                enBase + '\n' +
                                'Repetidos dentro del Excel: ' + enExcel +
                                '\n\nLos duplicados serán omitidos. ' +
                                'Los demás contratos se procesarán.\n\n' +
                                '¿Deseas continuar?';
                        }

                        return confirm(mensaje);
                    }
                </script>
            <?php else: ?>
                <p class="error">
                    No se puede confirmar la importación mientras haya
                    errores. Corrige el Excel y vuelve a revisarlo.
                </p>
            <?php endif; ?>

        <?php elseif (!$erroresGenerales): ?>
            <p class="advertencia">
                No se encontraron registros con datos debajo de los
                encabezados.
            </p>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
