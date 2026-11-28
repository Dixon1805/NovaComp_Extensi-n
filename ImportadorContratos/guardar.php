
<?php

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/conexion.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function h($valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function mostrarResultado(
    string $titulo,
    string $mensaje,
    string $tipo
): void {
    $color = $tipo === 'correcto' ? '#176b42' : '#a52222';
    $fondo = $tipo === 'correcto' ? '#edf9f1' : '#fff0f0';

    echo '<!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>' . h($titulo) . '</title>
        <style>
            body {
                margin: 0;
                padding: 30px 16px;
                font-family: Arial, Helvetica, sans-serif;
                background: #f4f6f9;
                color: #202938;
            }
            .panel {
                max-width: 700px;
                margin: 50px auto;
                padding: 30px;
                background: white;
                border: 1px solid #e1e6ed;
                border-radius: 12px;
            }
            .mensaje {
                padding: 18px;
                color: ' . $color . ';
                background: ' . $fondo . ';
                border-radius: 8px;
                line-height: 1.7;
                overflow-wrap: anywhere;
            }
            a {
                display: inline-block;
                margin-top: 20px;
                padding: 12px 18px;
                color: white;
                text-decoration: none;
                background: #1e4f91;
                border-radius: 8px;
            }
        </style>
    </head>
    <body>
        <main class="panel">
            <h1>' . h($titulo) . '</h1>
            <div class="mensaje">' . $mensaje . '</div>
            <a href="impcontratos.php">Volver al importador</a>
        </main>
    </body>
    </html>';
}

/*
 * Campos del contrato que se compararán.
 *
 * Se compara la cédula de la persona en lugar del ID interno.
 * Así, dos registros de la misma persona se pueden comparar
 * correctamente aunque se esté procesando una persona nueva.
 */
function camposComparacion(): array
{
    return [
        'Sociedad_a',
        'Sociedad_b',
        'Sociedad_c',
        'Tipo_Persona_a',
        'Tipo_Persona_b',
        'Tipo_Persona_c',
        'Unidad_a',
        'Unidad_b',
        'Unidad_c',
        'Cliente_a',
        'Cliente_b',
        'Cliente_c',
        'Dm_a',
        'Dm_b',
        'Dm_c',
        'Salario',
        'Fecha_Inicial',
        'Vigencia',
        'Prox_Renovacion',
        'Detalles',
        'Dias_libres',
        'Feriados_a',
        'Feriados_b',
        'Feriados_c',
        'Bono_Aguinaldo',
        'Bono_Wellness',
        'Alquiler',
        'Estado_a',
        'Estado_b',
        'Estado_c',
        'Impuesto_a',
        'Impuesto_b',
        'Impuesto_c'
    ];
}

/*
 * Normalizar los valores para comparar lo que realmente se guardaría.
 */
function normalizarValor(string $campo, $valor): string
{
    if ($valor === null || $valor === '') {
        return 'NULL';
    }

    if (in_array($campo, [
        'Fecha_Inicial',
        'Prox_Renovacion'
    ], true)) {
        $texto = (string)$valor;

        try {
            return (new DateTimeImmutable($texto))->format('Y-m-d');
        } catch (Throwable $e) {
            return $texto;
        }
    }

    if (in_array($campo, [
        'Salario',
        'Dias_libres'
    ], true)) {
        return number_format((float)$valor, 2, '.', '');
    }

    if (in_array($campo, [
        'Sociedad_a',
        'Sociedad_b',
        'Sociedad_c',
        'Tipo_Persona_a',
        'Tipo_Persona_b',
        'Tipo_Persona_c',
        'Unidad_a',
        'Unidad_b',
        'Unidad_c',
        'Cliente_a',
        'Cliente_b',
        'Cliente_c',
        'Dm_a',
        'Dm_b',
        'Dm_c',
        'Vigencia',
        'Feriados_a',
        'Feriados_b',
        'Feriados_c',
        'Bono_Aguinaldo',
        'Bono_Wellness',
        'Alquiler',
        'Estado_a',
        'Estado_b',
        'Estado_c',
        'Impuesto_a',
        'Impuesto_b',
        'Impuesto_c'
    ], true)) {
        return (string)(int)$valor;
    }

    /*
     * Los detalles se comparan ignorando espacios al principio
     * y al final. No se ignoran diferencias en el contenido.
     */
    return trim((string)$valor);
}

/*
 * Crear una firma con la cédula y todos los campos del contrato.
 */
function firmaContrato(array $registro): string
{
    $firma = [
        'cedula' => trim((string)($registro['__cedula'] ??
                                 $registro['cedula'] ?? ''))
    ];

    foreach (camposComparacion() as $campo) {
        $valor = $registro[$campo] ?? null;
        $firma[$campo] = normalizarValor($campo, $valor);
    }

    return hash(
        'sha256',
        json_encode(
            $firma,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        )
    );
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);

    mostrarResultado(
        'Solicitud no válida',
        'Debes iniciar la importación desde la vista previa.',
        'error'
    );
    exit;
}

$datosJson = $_POST['datos_importacion'] ?? '';

if (!is_string($datosJson) || $datosJson === '') {
    mostrarResultado(
        'No hay datos para importar',
        'Vuelve a la vista previa y confirma la importación desde allí.',
        'error'
    );
    exit;
}

$datos = json_decode($datosJson, true);

if (!is_array($datos) || empty($datos)) {
    mostrarResultado(
        'Datos no válidos',
        'No fue posible leer los datos preparados para la importación.',
        'error'
    );
    exit;
}

foreach ($datos as $registro) {
    if (!is_array($registro) || !empty($registro['errores'])) {
        mostrarResultado(
            'Importación cancelada',
            'Hay registros con errores. Corrige el Excel y genera nuevamente la vista previa.',
            'error'
        );
        exit;
    }
}

try {
    $conexion->beginTransaction();

    /*
     * Buscar personas existentes.
     */
    $sqlBuscarPersona = "
        SELECT TOP 1 id_Persona
        FROM Datos_Personales
        WHERE Identificacion = :identificacion
    ";

    $buscarPersona = $conexion->prepare($sqlBuscarPersona);

    $sqlInsertarPersona = "
        INSERT INTO Datos_Personales
            (Identificacion, Nombre, Nac_a, Nac_b, Nac_c)
        VALUES
            (:identificacion, :nombre, :nac_a, :nac_b, :nac_c)
    ";

    $insertarPersona = $conexion->prepare($sqlInsertarPersona);

    /*
     * Cargar las firmas de los contratos que ya existen.
     */
    $sqlContratosExistentes = "
        SELECT
            p.Identificacion AS __cedula,
            c.*
        FROM contratos c
        INNER JOIN Datos_Personales p
            ON p.id_Persona = c.id_Persona
    ";

    $consultaContratos = $conexion->query($sqlContratosExistentes);

    $firmasExistentes = [];

    foreach (
        $consultaContratos->fetchAll(PDO::FETCH_ASSOC)
        as $contratoExistente
    ) {
        $firma = firmaContrato($contratoExistente);
        $firmasExistentes[$firma] = true;
    }

    /*
     * Preparar inserción de contratos.
     */
    $sqlInsertarContrato = "
        INSERT INTO contratos (
            Sociedad_a, Sociedad_b, Sociedad_c,
            Tipo_Persona_a, Tipo_Persona_b, Tipo_Persona_c,
            Unidad_a, Unidad_b, Unidad_c,
            Cliente_a, Cliente_b, Cliente_c,
            Dm_a, Dm_b, Dm_c,
            Salario, Fecha_Inicial, Vigencia, Prox_Renovacion,
            Detalles, Dias_libres,
            Feriados_a, Feriados_b, Feriados_c,
            Bono_Aguinaldo, Bono_Wellness, Alquiler,
            Estado_a, Estado_b, Estado_c,
            Impuesto_a, Impuesto_b, Impuesto_c,
            id_Persona
        ) VALUES (
            :sociedad_a, :sociedad_b, :sociedad_c,
            :tipo_persona_a, :tipo_persona_b, :tipo_persona_c,
            :unidad_a, :unidad_b, :unidad_c,
            :cliente_a, :cliente_b, :cliente_c,
            :dm_a, :dm_b, :dm_c,
            :salario, :fecha_inicial, :vigencia, :prox_renovacion,
            :detalles, :dias_libres,
            :feriados_a, :feriados_b, :feriados_c,
            :bono_aguinaldo, :bono_wellness, :alquiler,
            :estado_a, :estado_b, :estado_c,
            :impuesto_a, :impuesto_b, :impuesto_c,
            :id_persona
        )
    ";

    $insertarContrato = $conexion->prepare($sqlInsertarContrato);

    $personasNuevas = 0;
    $personasReutilizadas = 0;
    $contratosInsertados = 0;
    $contratosDuplicados = 0;

    foreach ($datos as $registro) {
        $cedula = trim((string)($registro['cedula'] ?? ''));
        $nombre = trim((string)($registro['nombre'] ?? ''));

        if ($cedula === '' || $nombre === '') {
            throw new RuntimeException(
                'Hay un registro sin cédula o sin nombre.'
            );
        }

        /*
         * Resolver los códigos compuestos.
         */
        $camposCompuestos = [
            'sociedad' => 4,
            'tipo_persona' => 1,
            'unidad' => 2,
            'cliente' => 5,
            'dm' => 3,
            'feriados' => 9,
            'estado' => 7
        ];

        $parametros = [];

        foreach ($camposCompuestos as $campo => $categoria) {
            $codigo = $registro[$campo . '_c'] ?? null;

            if ($codigo === null || $codigo === '' ||
                !is_numeric($codigo)) {
                throw new RuntimeException(
                    'Falta el código validado de ' . $campo .
                    ' para la cédula ' . $cedula . '.'
                );
            }

            $parametros[':' . $campo . '_a'] = 10;
            $parametros[':' . $campo . '_b'] = $categoria;
            $parametros[':' . $campo . '_c'] = (int)$codigo;
        }

        /*
         * Impuesto opcional: las tres columnas serán NULL
         * si el Excel no contiene un impuesto seleccionado.
         */
        $impuestoId = $registro['impuesto_c'] ?? null;

        if ($impuestoId === '' || $impuestoId === null) {
            $impuestoA = null;
            $impuestoB = null;
            $impuestoC = null;
        } else {
            if (!is_numeric($impuestoId) || (int)$impuestoId <= 0) {
                throw new RuntimeException(
                    'El impuesto no es válido para la cédula ' .
                    $cedula . '.'
                );
            }

            $impuestoA = 10;
            $impuestoB = 8;
            $impuestoC = (int)$impuestoId;
        }

        $fechaInicial = $registro['fecha_inicial'] ?? null;
        $fechaRenovacion = $registro['prox_renovacion'] ?? null;
        $vigencia = $registro['vigencia'] ?? null;

        if (
            !$fechaInicial ||
            !$fechaRenovacion ||
            $vigencia === null ||
            $vigencia === '' ||
            !is_numeric($vigencia)
        ) {
            throw new RuntimeException(
                'Falta la fecha inicial, la vigencia o la renovación ' .
                'calculada para la cédula ' . $cedula . '.'
            );
        }

        /*
         * Construir los datos normalizados del contrato.
         * Se usan para comparar y luego para insertar.
         */
        $contrato = [
            'Sociedad_a' => $parametros[':sociedad_a'],
            'Sociedad_b' => $parametros[':sociedad_b'],
            'Sociedad_c' => $parametros[':sociedad_c'],

            'Tipo_Persona_a' => $parametros[':tipo_persona_a'],
            'Tipo_Persona_b' => $parametros[':tipo_persona_b'],
            'Tipo_Persona_c' => $parametros[':tipo_persona_c'],

            'Unidad_a' => $parametros[':unidad_a'],
            'Unidad_b' => $parametros[':unidad_b'],
            'Unidad_c' => $parametros[':unidad_c'],

            'Cliente_a' => $parametros[':cliente_a'],
            'Cliente_b' => $parametros[':cliente_b'],
            'Cliente_c' => $parametros[':cliente_c'],

            'Dm_a' => $parametros[':dm_a'],
            'Dm_b' => $parametros[':dm_b'],
            'Dm_c' => $parametros[':dm_c'],

            'Salario' => $registro['salario'] ?? null,
            'Fecha_Inicial' => $fechaInicial,
            'Vigencia' => (int)$vigencia,
            'Prox_Renovacion' => $fechaRenovacion,

            'Detalles' => trim((string)($registro['detalles'] ?? '')),
            'Dias_libres' => $registro['dias_libres'] ?? null,

            'Feriados_a' => $parametros[':feriados_a'],
            'Feriados_b' => $parametros[':feriados_b'],
            'Feriados_c' => $parametros[':feriados_c'],

            'Bono_Aguinaldo' => $registro['bono_aguinaldo'] ?? null,
            'Bono_Wellness' => $registro['bono_wellness'] ?? null,
            'Alquiler' => $registro['alquiler'] ?? null,

            'Estado_a' => $parametros[':estado_a'],
            'Estado_b' => $parametros[':estado_b'],
            'Estado_c' => $parametros[':estado_c'],

            'Impuesto_a' => $impuestoA,
            'Impuesto_b' => $impuestoB,
            'Impuesto_c' => $impuestoC
        ];

        /*
         * La firma se calcula con la cédula y todos los campos.
         * Si ya existe, se omite sin insertar un contrato.
         *
         * También detecta contratos repetidos dentro del mismo Excel,
         * porque cada contrato insertado se añade a las firmas existentes.
         */
        $contrato['__cedula'] = $cedula;
        $firma = firmaContrato($contrato);

        if (isset($firmasExistentes[$firma])) {
            $contratosDuplicados++;
            continue;
        }

        /*
         * Buscar o crear a la persona después de comprobar
         * que el contrato no sea un duplicado.
         */
        $buscarPersona->execute([
            ':identificacion' => $cedula
        ]);

        $personaExistente = $buscarPersona->fetch(PDO::FETCH_ASSOC);

        if ($personaExistente) {
            $idPersona = (int)$personaExistente['id_Persona'];
            $personasReutilizadas++;
        } else {
            $nacionalidadId = $registro['nacionalidad_c'] ?? null;

            if ($nacionalidadId === '' || $nacionalidadId === null) {
                $nacA = null;
                $nacB = null;
                $nacC = null;
            } else {
                if (!is_numeric($nacionalidadId) ||
                    (int)$nacionalidadId <= 0) {
                    throw new RuntimeException(
                        'La nacionalidad no es válida para la cédula ' .
                        $cedula . '.'
                    );
                }

                $nacA = 10;
                $nacB = 6;
                $nacC = (int)$nacionalidadId;
            }

            $insertarPersona->execute([
                ':identificacion' => $cedula,
                ':nombre' => $nombre,
                ':nac_a' => $nacA,
                ':nac_b' => $nacB,
                ':nac_c' => $nacC
            ]);

            $buscarPersona->execute([
                ':identificacion' => $cedula
            ]);

            $personaCreada = $buscarPersona->fetch(PDO::FETCH_ASSOC);

            if (!$personaCreada) {
                throw new RuntimeException(
                    'No se pudo recuperar la persona recién creada: ' .
                    $cedula
                );
            }

            $idPersona = (int)$personaCreada['id_Persona'];
            $personasNuevas++;
        }

        /*
         * Preparar todos los parámetros para insertar el contrato.
         */
        $parametros += [
            ':salario' => $contrato['Salario'],
            ':fecha_inicial' => $contrato['Fecha_Inicial'],
            ':vigencia' => $contrato['Vigencia'],
            ':prox_renovacion' => $contrato['Prox_Renovacion'],
            ':detalles' => $contrato['Detalles'] === ''
                ? null
                : $contrato['Detalles'],
            ':dias_libres' => $contrato['Dias_libres'],
            ':bono_aguinaldo' => $contrato['Bono_Aguinaldo'],
            ':bono_wellness' => $contrato['Bono_Wellness'],
            ':alquiler' => $contrato['Alquiler'],
            ':impuesto_a' => $impuestoA,
            ':impuesto_b' => $impuestoB,
            ':impuesto_c' => $impuestoC,
            ':id_persona' => $idPersona
        ];

        $insertarContrato->execute($parametros);

        /*
         * Registrar la firma para impedir duplicados dentro
         * de esta misma importación.
         */
        $firmasExistentes[$firma] = true;
        $contratosInsertados++;
    }

    $conexion->commit();

    mostrarResultado(
        'Importación completada',
        '<strong>Contratos insertados:</strong> ' .
        $contratosInsertados .
        '<br><strong>Contratos duplicados omitidos:</strong> ' .
        $contratosDuplicados .
        '<br><strong>Personas nuevas:</strong> ' .
        $personasNuevas .
        '<br><strong>Personas existentes reutilizadas:</strong> ' .
        $personasReutilizadas .
        '<br><br>La transacción se completó correctamente.',
        'correcto'
    );

} catch (Throwable $e) {
    if ($conexion->inTransaction()) {
        $conexion->rollBack();
    }

    error_log(
        'Error de importación de contratos: ' . $e->getMessage()
    );

    mostrarResultado(
        'No se pudo completar la importación',
        'Se revirtieron los cambios de esta operación. Revisa los datos y la estructura de la base de datos. Detalle: ' .
        h($e->getMessage()),
        'error'
    );
}
