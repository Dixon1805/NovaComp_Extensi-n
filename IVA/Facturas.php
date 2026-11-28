

<?php

require_once 'conexion.php';

$mensaje = '';

$error = '';

/* Cargar proveedores y clasificaciones activas */

$proveedores = $conexion->query("

    SELECT cod_item, item_name

    FROM dbo.Item

    WHERE cod_service = 11

      AND cod_category = 1

      AND item_is_active = 1

    ORDER BY item_name

")->fetchAll(PDO::FETCH_ASSOC);

$clasificaciones = $conexion->query("

    SELECT cod_item, item_name

    FROM dbo.Item

    WHERE cod_service = 11

      AND cod_category = 2

      AND item_is_active = 1

    ORDER BY item_name

")->fetchAll(PDO::FETCH_ASSOC);

/* Obtener un elemento válido de Item */

function obtenerItem($conexion, $codItem, $categoria)

{

    $sql = "

        SELECT cod_service, cod_category, cod_item

        FROM dbo.Item

        WHERE cod_service = 11

          AND cod_category = ?

          AND cod_item = ?

          AND item_is_active = 1

    ";

    $stmt = $conexion->prepare($sql);

    $stmt->execute([$categoria, $codItem]);

    $item = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$item) {

        throw new Exception('El proveedor o la clasificación seleccionada no es válida.');

    }

    return $item;

}

/* Convertir campos decimales opcionales */

function decimalOpcional($valor)

{

    if ($valor === null || trim((string)$valor) === '') {

        return null;

    }

    if (!is_numeric($valor)) {

        throw new Exception('Uno de los importes ingresados no es válido.');

    }

    return $valor;

}

/* Guardar, editar o eliminar factura */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? 'crear';

    try {
        if ($accion === 'eliminar') {
            $id = filter_var($_POST['Id_Factura'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || $id < 1) throw new Exception('El identificador de la factura no es válido.');
            $stmt = $conexion->prepare("DELETE FROM dbo.IVA WHERE Id_Factura = ?");
            $stmt->execute([$id]);
            if ($stmt->rowCount() < 1) throw new Exception('No se encontró la factura que deseas eliminar.');
            header('Location: facturas.php?eliminado=1');
            exit;
        }

        $idFactura = null;
        if ($accion === 'editar') {
            $idFactura = filter_var($_POST['Id_Factura'] ?? null, FILTER_VALIDATE_INT);
            if (!$idFactura || $idFactura < 1) throw new Exception('El identificador de la factura no es válido.');
        } elseif ($accion !== 'crear') {
            throw new Exception('La acción solicitada no es válida.');
        }

        $fecha = $_POST['Fecha'] ?? '';
        $numFactura = trim($_POST['Num_Factura'] ?? '');
        $concepto = trim($_POST['Concepto'] ?? '');
        if ($fecha === '' || $numFactura === '' || $concepto === '') {
            throw new Exception('Completa la fecha, el número de factura y el concepto.');
        }

        $origen = $_POST['Loc_Ext'] ?? '';
        $combustible = $_POST['Tipo_Combustible'] ?? '';
        if (!in_array($origen, ['Local', 'Exterior'], true)) throw new Exception('Selecciona un origen válido.');
        if (!in_array($combustible, ['Super', 'Regular', 'Diesel'], true)) throw new Exception('Selecciona un combustible válido.');
        if (mb_strlen($numFactura) > 30 || mb_strlen($concepto) > 100) {
            throw new Exception('El número de factura o el concepto excede la longitud permitida.');
        }

        $proveedor = obtenerItem($conexion, $_POST['proveedor'] ?? '', 1);
        $clasificacion = obtenerItem($conexion, $_POST['clasificacion'] ?? '', 2);
        $montColGrav = decimalOpcional($_POST['Mont_Col_Grav'] ?? '');
        $montColEx = decimalOpcional($_POST['Mont_Col_Ex'] ?? '');
        $montDolGrav = decimalOpcional($_POST['Mont_Dol_Grav'] ?? '');
        $montDolEx = decimalOpcional($_POST['Mont_Dol_Ex'] ?? '');
        $tipoCambio = decimalOpcional($_POST['Tipo_Cambio'] ?? '');
        $iva = decimalOpcional($_POST['IVA'] ?? '');
        $total = $_POST['Total_Fac'] ?? '';
        $litros = $_POST['Litros'] ?? '';

        if ($total === '' || !is_numeric($total)) throw new Exception('Ingresa un total de factura válido.');
        if ($litros === '' || !is_numeric($litros) || (float)$litros < 0 || (float)$litros >= 10000) {
            throw new Exception('Ingresa una cantidad de litros válida.');
        }
        if ((float)$total < 0 || (float)$total >= 1e16) throw new Exception('El total de la factura está fuera del rango permitido.');
        if ($iva !== null && ((float)$iva < 0 || (float)$iva > 99.99)) throw new Exception('El IVA debe estar entre 0 y 99.99.');

        $params = [
            ':fecha' => $fecha,
            ':proveedor_a' => $proveedor['cod_service'],
            ':proveedor_b' => $proveedor['cod_category'],
            ':proveedor_c' => $proveedor['cod_item'],
            ':num_factura' => $numFactura,
            ':concepto' => $concepto,
            ':clasificacion_a' => $clasificacion['cod_service'],
            ':clasificacion_b' => $clasificacion['cod_category'],
            ':clasificacion_c' => $clasificacion['cod_item'],
            ':loc_ext' => $origen,
            ':mont_col_grav' => $montColGrav,
            ':mont_col_ex' => $montColEx,
            ':mont_dol_grav' => $montDolGrav,
            ':mont_dol_ex' => $montDolEx,
            ':tipo_cambio' => $tipoCambio,
            ':iva' => $iva,
            ':total_fac' => $total,
            ':litros' => $litros,
            ':combustible' => $combustible
        ];

        if ($accion === 'editar') {
            $sql = "UPDATE dbo.IVA SET
                Fecha = :fecha,
                Proveedor_a = :proveedor_a, Proveedor_b = :proveedor_b, Proveedor_c = :proveedor_c,
                Num_Factura = :num_factura, Concepto = :concepto,
                Clasificacion_a = :clasificacion_a, Clasificacion_b = :clasificacion_b, Clasificacion_c = :clasificacion_c,
                Loc_Ext = :loc_ext,
                Mont_Col_Grav = :mont_col_grav, Mont_Col_Ex = :mont_col_ex,
                Mont_Dol_Grav = :mont_dol_grav, Mont_Dol_Ex = :mont_dol_ex,
                Tipo_Cambio = :tipo_cambio, IVA = :iva,
                Total_Fac = :total_fac, Litros = :litros, Tipo_Combustible = :combustible
                WHERE Id_Factura = :id_factura";
            $params[':id_factura'] = $idFactura;
            $mensajeExito = 'actualizado=1';
        } else {
            $sql = "INSERT INTO dbo.IVA (
                Fecha, Proveedor_a, Proveedor_b, Proveedor_c, Num_Factura, Concepto,
                Clasificacion_a, Clasificacion_b, Clasificacion_c, Loc_Ext,
                Mont_Col_Grav, Mont_Col_Ex, Mont_Dol_Grav, Mont_Dol_Ex,
                Tipo_Cambio, IVA, Total_Fac, Litros, Tipo_Combustible
            ) VALUES (
                :fecha, :proveedor_a, :proveedor_b, :proveedor_c, :num_factura, :concepto,
                :clasificacion_a, :clasificacion_b, :clasificacion_c, :loc_ext,
                :mont_col_grav, :mont_col_ex, :mont_dol_grav, :mont_dol_ex,
                :tipo_cambio, :iva, :total_fac, :litros, :combustible
            )";
            $mensajeExito = 'guardado=1';
        }

        $stmt = $conexion->prepare($sql);
        $stmt->execute($params);
        header('Location: facturas.php?' . $mensajeExito);
        exit;
    } catch (PDOException $e) {
        $error = 'No se pudo procesar la factura. Verifica los datos y la estructura de la tabla.';
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

if (isset($_GET['guardado'])) {

    $mensaje = 'La factura se guardó correctamente.';

}

/* Consultar las últimas 100 facturas */

$sqlLista = "
    SELECT *
    FROM (
        SELECT TOP 100
            f.Id_Factura,
            CONVERT(varchar(10), f.Fecha, 23) AS Fecha,
            f.Proveedor_c,
            f.Clasificacion_c,
            f.Num_Factura,
            f.Concepto,
            p.item_name AS Proveedor,
            c.item_name AS Clasificacion,
            f.Loc_Ext,
            f.Mont_Col_Grav,
            f.Mont_Col_Ex,
            f.Mont_Dol_Grav,
            f.Mont_Dol_Ex,
            f.Tipo_Cambio,
            f.IVA,
            f.Total_Fac,
            f.Litros,
            f.Tipo_Combustible
        FROM dbo.IVA f
        LEFT JOIN dbo.Item p
            ON p.cod_service = f.Proveedor_a
           AND p.cod_category = f.Proveedor_b
           AND p.cod_item = f.Proveedor_c
        LEFT JOIN dbo.Item c
            ON c.cod_service = f.Clasificacion_a
           AND c.cod_category = f.Clasificacion_b
           AND c.cod_item = f.Clasificacion_c
        ORDER BY f.Id_Factura DESC
    ) AS UltimasFacturas
    ORDER BY Id_Factura ASC
";

$facturas = $conexion->query($sqlLista)->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>

<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Control de facturas | NovaComp</title>

    <style>

        \* {

            box-sizing: border-box;

        }

        body {

            margin: 0;

            padding: 28px;

            background: #f3f5f9;

            color: #243047;

            font-family: Arial, sans-serif;

        }

        .contenedor {

            max-width: 1450px;

            margin: auto;

        }

        header {

            background: linear-gradient(135deg, #172b4d, #24558a);

            color: white;

            padding: 28px;

            border-radius: 16px;

            margin-bottom: 24px;

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 20px;

            flex-wrap: wrap;

        }

        header h1 {

            margin: 0 0 8px;

            font-size: 28px;

        }

        header p {

            margin: 0;

            color: #d8e2f0;

        }

        .panel {

            background: white;

            border-radius: 14px;

            padding: 24px;

            margin-bottom: 24px;

            box-shadow: 0 4px 18px #172b4d0b;

        }

        .encabezado-tabla {

            display: flex;

            justify-content: space-between;

            align-items: center;

            gap: 16px;

            flex-wrap: wrap;

            margin-bottom: 20px;

        }

        h2 {

            margin: 0;

            font-size: 21px;

        }

        .boton {

            display: inline-flex;

            justify-content: center;

            align-items: center;

            gap: 8px;

            border: 0;

            padding: 12px 18px;

            border-radius: 8px;

            cursor: pointer;

            font-weight: bold;

            font-size: 14px;

            text-decoration: none;

            transition: 0.2s;

        }

        .boton-principal {

            background: #176b50;

            color: white;

        }

        .boton-principal:hover {

            background: #12563f;

        }

        .boton-secundario {

            background: #e9edf4;

            color: #243047;

        }

        .boton-secundario:hover {

            background: #dce3ed;

        }

        .campo {

            min-width: 0;

        }

        label {

            display: block;

            font-weight: bold;

            font-size: 13px;

            margin-bottom: 7px;

        }

        input, select {

            width: 100%;

            min-width: 0;

            padding: 11px 12px;

            border: 1px solid #ccd3df;

            border-radius: 8px;

            background: white;

            font-size: 14px;

            color: #243047;

        }

        input:focus, select:focus {

            outline: none;

            border-color: #3678b8;

            box-shadow: 0 0 0 3px #3678b81a;

        }

        .buscador {

            max-width: 440px;

            width: 100%;

        }

        .tabla-contenedor {

            overflow-x: auto;

        }

        table {

            width: 100%;

            border-collapse: collapse;

            font-size: 14px;

        }

        th, td {

            padding: 14px 12px;

            border-bottom: 1px solid #e8ecf2;

            text-align: left;

            white-space: nowrap;

        }

        th {

            background: #f5f7fb;

            color: #536178;

            font-size: 12px;

            text-transform: uppercase;

            letter-spacing: 0.4px;

        }

        tbody tr:hover {

            background: #f8faff;

        }

        .etiqueta {

            display: inline-block;

            padding: 5px 9px;

            border-radius: 20px;

            font-size: 12px;

            font-weight: bold;

        }

        .local {

            background: #dcefe5;

            color: #176b50;

        }

        .exterior {

            background: #e1eaff;

            color: #2857a4;

        }

        .aviso {

            padding: 14px 16px;

            border-radius: 9px;

            margin-bottom: 18px;

        }

        .exito {

            background: #d9f4e5;

            color: #14532d;

        }

        .error {

            background: #fee2e2;

            color: #991b1b;

        }

        .vacio {

            text-align: center;

            color: #718096;

            padding: 28px;

        }

        /* Modal */

        .modal {

            display: none;

            position: fixed;

            inset: 0;

            z-index: 1000;

            padding: 20px;

            background: rgba(15, 27, 46, 0.65);

            align-items: center;

            justify-content: center;

        }

        .modal.abierto {

            display: flex;

        }

        .modal-contenido {
            background: #fff;
            width: 100%;
            max-width: 900px;
            max-height: 92vh;
            overflow-y: auto;
            border-radius: 18px;
            box-shadow: 0 24px 70px rgba(15, 27, 46, 0.28);
            border: 1px solid rgba(255, 255, 255, 0.7);
        }

        .modal-encabezado {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            padding: 18px 24px;
            border-bottom: 1px solid #e8ecf2;
            border-top: 5px solid #24558a;
            position: sticky;
            top: 0;
            background: #fff;
            z-index: 2;
        }

        .modal-encabezado h2 {
            margin: 0 0 7px;
            font-size: 19px;
            color: #172b4d;
        }

        .modal-encabezado p {
            margin: 0;
            color: #718096;
            font-size: 13px;
            line-height: 1.45;
        }

        .cerrar {
            border: 0;
            background: #edf1f7;
            color: #243047;
            border-radius: 10px;
            width: 36px;
            height: 36px;
            font-size: 22px;
            cursor: pointer;
            flex-shrink: 0;
            transition: background .2s, transform .2s;
        }
        .cerrar:hover {
            background: #dce3ed;
            transform: rotate(90deg);
        }

        .modal-cuerpo {
            padding: 22px 24px 8px;
        }

        .seccion-formulario {
            margin-bottom: 18px;
            padding: 18px;
            background: #fbfcfe;
            border: 1px solid #e6ebf2;
            border-radius: 14px;
        }

        .seccion-formulario h3 {
            font-size: 14px;
            margin: 0 0 16px;
            padding-bottom: 10px;
            border-bottom: 1px solid #e1e7f0;
            color: #24558a;
            letter-spacing: .2px;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            column-gap: 30px;
            row-gap: 18px;
        }
        .campo {
            min-width: 0;
            box-sizing: border-box;
        }
        .campo:has(#Concepto) {
            grid-column: 1 / -1;
        }
        .campo label {
            font-size: 12px;
            margin-bottom: 6px;
            color: #344258;
        }
        .modal-cuerpo input,
        .modal-cuerpo select {
            box-sizing: border-box;
            width: 100%;
            min-width: 0;
            min-height: 39px;
            padding: 9px 11px;
            font-size: 13px;
            border-color: #d5dce7;
            border-radius: 7px;
            background-color: #fff;
            transition: border-color .2s, box-shadow .2s;
        }
        .modal-cuerpo input:focus,
        .modal-cuerpo select:focus {
            border-color: #3678b8;
            box-shadow: 0 0 0 3px rgba(54, 120, 184, .12);
        }
        .modal-cuerpo .solo-lectura {
            background: #eef2f7;
            color: #596579;
            cursor: default;
        }

        .modal-pie {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            padding: 15px 24px 18px;
            border-top: 1px solid #e8ecf2;
            position: sticky;
            bottom: 0;
            background: rgba(255, 255, 255, .97);
            z-index: 2;
        }
        .modal-pie .boton {
            min-width: 120px;
            padding: 10px 16px;
        }

        body.modal-abierto {

            overflow: hidden;

        }

        .acciones { display: flex; gap: 6px; }
        .boton-accion { border: 0; border-radius: 6px; padding: 8px 10px; cursor: pointer; font-size: 12px; font-weight: bold; }
        .accion-ver { background: #e1eaff; color: #2857a4; }
        .accion-editar { background: #fff0cc; color: #805b00; }
        .accion-eliminar { background: #fee2e2; color: #991b1b; }
        .solo-lectura { background: #f5f7fb; }
        @media (max-width: 760px) {

            body {

                padding: 12px;

            }

            header {

                padding: 20px;

            }

            header h1 {

                font-size: 23px;

            }

            .panel {

                padding: 16px;

            }

            .grid {
                grid-template-columns: 1fr;
                row-gap: 18px;
            }
            .campo:has(#Concepto) {
                grid-column: auto;
            }
            .seccion-formulario {
                padding: 18px;
                margin-bottom: 18px;
            }

            .modal {

                padding: 8px;

            }

            .modal-contenido {
                max-height: 96vh;
                border-radius: 14px;
            }

            .modal-encabezado,

            .modal-cuerpo,

            .modal-pie {

                padding: 17px;

            }

            .modal-encabezado {
                padding: 20px;
            }
            .modal-cuerpo {
                padding: 18px 14px 4px;
            }
            .modal-pie {
                padding: 15px;
                flex-direction: column-reverse;
            }
            .modal-pie .boton {
                width: 100%;
            }

        }

    </style>

</head>

<body>

<div class="contenedor">

    <header>

        <div>

            <h1>Control de facturas</h1>

            <p>Registro y consulta de facturas de combustible</p>

        </div>

        <button type="button" class="boton boton-principal"

                id="abrirModal">

            + Nueva factura

        </button>

    </header>

    <?php if ($mensaje): ?>

        <div class="aviso exito">

            <?= htmlspecialchars($mensaje) ?>

        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="aviso error">

            <?= htmlspecialchars($error) ?>

        </div>

    <?php endif; ?>

    <section class="panel">

        <div class="encabezado-tabla">

            <h2>Facturas registradas</h2>

            <div class="buscador">

                <input type="search" id="buscar"

                       placeholder="Buscar factura, proveedor o concepto...">

            </div>

        </div>

        <div class="tabla-contenedor">

            <table id="tablaFacturas">

                <thead>

                    <tr>

                        <th>Fecha</th>

                        <th>N.º factura</th>

                        <th>Proveedor</th>

                        <th>Concepto</th>

                        <th>Clasificación</th>

                        <th>Origen</th>

                        <th>Total</th>

                        <th>Litros</th>

                        <th>Combustible</th>
                        <th>Acciones</th>

                    </tr>

                </thead>

                <tbody>

                <?php foreach ($facturas as $f): ?>

                    <?php
                    $datosFactura = [
                        'Id_Factura' => (int)$f['Id_Factura'],
                        'Fecha' => (string)$f['Fecha'],
                        'Num_Factura' => (string)$f['Num_Factura'],
                        'Concepto' => (string)$f['Concepto'],
                        'proveedor' => (string)$f['Proveedor_c'],
                        'clasificacion' => (string)$f['Clasificacion_c'],
                        'Loc_Ext' => (string)$f['Loc_Ext'],
                        'Mont_Col_Grav' => $f['Mont_Col_Grav'],
                        'Mont_Col_Ex' => $f['Mont_Col_Ex'],
                        'Mont_Dol_Grav' => $f['Mont_Dol_Grav'],
                        'Mont_Dol_Ex' => $f['Mont_Dol_Ex'],
                        'Tipo_Cambio' => $f['Tipo_Cambio'],
                        'IVA' => $f['IVA'],
                        'Total_Fac' => $f['Total_Fac'],
                        'Litros' => $f['Litros'],
                        'Tipo_Combustible' => (string)$f['Tipo_Combustible']
                    ];
                    $jsonFactura = htmlspecialchars(
                        json_encode($datosFactura, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP),
                        ENT_QUOTES, 'UTF-8'
                    );
                    ?>
                    <tr data-factura="<?= $jsonFactura ?>">
                        <td>
                            <?php
                            $fechaMostrar = $f['Fecha'];

                            if ($fechaMostrar instanceof DateTimeInterface) {

                                echo htmlspecialchars($fechaMostrar->format('d/m/Y'));

                            } else {

                                $fechaMostrar = strtotime((string)$fechaMostrar);

                                echo $fechaMostrar

                                    ? date('d/m/Y', $fechaMostrar)

                                    : '';

                            }

                            ?>

                        </td>

                        <td><?= htmlspecialchars($f['Num_Factura']) ?></td>

                        <td><?= htmlspecialchars($f['Proveedor'] ?? 'No encontrado') ?></td>

                        <td><?= htmlspecialchars($f['Concepto']) ?></td>

                        <td><?= htmlspecialchars($f['Clasificacion'] ?? 'No encontrada') ?></td>

                        <td>

                            <span class="etiqueta <?= $f['Loc_Ext'] === 'Local' ? 'local' : 'exterior' ?>">

                                <?= htmlspecialchars($f['Loc_Ext']) ?>

                            </span>

                        </td>

                        <td><?= number_format((float)$f['Total_Fac'], 2, ',', '.') ?></td>

                        <td><?= number_format((float)$f['Litros'], 3, ',', '.') ?></td>

                        <td><?= htmlspecialchars($f['Tipo_Combustible']) ?></td>
                        <td>
                            <div class="acciones">
                                <button type="button" class="boton-accion accion-ver" onclick="verFactura(this)">Ver</button>
                                <button type="button" class="boton-accion accion-editar" onclick="editarFactura(this)">Editar</button>
                                <form method="POST" onsubmit="return confirm('¿Seguro que deseas eliminar esta factura? Esta acción no se puede deshacer.');">
                                    <input type="hidden" name="accion" value="eliminar">
                                    <input type="hidden" name="Id_Factura" value="<?= (int)$f['Id_Factura'] ?>">
                                    <button type="submit" class="boton-accion accion-eliminar">Eliminar</button>
                                </form>
                            </div>
                        </td>
                    </tr>

                <?php endforeach; ?>

                <?php if (!$facturas): ?>

                    <tr>

                        <td colspan="10" class="vacio">

                            Todavía no hay facturas registradas.

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</div>

<!-- Modal para registrar o consultar una factura -->

<div class="modal" id="modalFactura" aria-hidden="true">

    <div class="modal-contenido" role="dialog"

         aria-modal="true" aria-labelledby="tituloModal">

        <div class="modal-encabezado">

            <div>

                <h2 id="tituloModal">Registrar factura</h2>

                <p>Completa los datos de la factura de combustible.</p>

            </div>

            <button type="button" class="cerrar" id="cerrarModal"

                    aria-label="Cerrar">&times;</button>

        </div>

        <form method="POST" id="formFactura">
            <input type="hidden" name="accion" id="accionFormulario" value="crear">
            <input type="hidden" name="Id_Factura" id="Id_Factura" value="">

            <div class="modal-cuerpo">

                <div class="seccion-formulario">

                    <h3>Información general</h3>

                    <div class="grid">

                        <div class="campo">

                            <label for="Fecha">Fecha</label>

                            <input type="date" id="Fecha" name="Fecha"

                                   value="<?= htmlspecialchars($_POST['Fecha'] ?? '') ?>"

                                   required>

                        </div>

                        <div class="campo">

                            <label for="Num_Factura">Número de factura</label>

                            <input type="text" id="Num_Factura" name="Num_Factura"

                                   maxlength="30"

                                   value="<?= htmlspecialchars($_POST['Num_Factura'] ?? '') ?>"

                                   required>

                        </div>

                        <div class="campo">

                            <label for="Concepto">Concepto</label>

                            <input type="text" id="Concepto" name="Concepto"

                                   maxlength="100"

                                   value="<?= htmlspecialchars($_POST['Concepto'] ?? '') ?>"

                                   required>

                        </div>

                        <div class="campo">

                            <label for="proveedor">Proveedor</label>

                            <select id="proveedor" name="proveedor" required>

                                <option value="">Seleccione...</option>

                                <?php foreach ($proveedores as $p): ?>

                                    <option value="<?= (int)$p['cod_item'] ?>"

                                        <?= (string)($_POST['proveedor'] ?? '') === (string)$p['cod_item'] ? 'selected' : '' ?>>

                                        <?= htmlspecialchars($p['item_name']) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="campo">

                            <label for="clasificacion">Clasificación</label>

                            <select id="clasificacion" name="clasificacion" required>

                                <option value="">Seleccione...</option>

                                <?php foreach ($clasificaciones as $c): ?>

                                    <option value="<?= (int)$c['cod_item'] ?>"

                                        <?= (string)($_POST['clasificacion'] ?? '') === (string)$c['cod_item'] ? 'selected' : '' ?>>

                                        <?= htmlspecialchars($c['item_name']) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="campo">

                            <label for="Loc_Ext">Origen</label>

                            <select id="Loc_Ext" name="Loc_Ext" required>

                                <option value="">Seleccione...</option>

                                <option value="Local"

                                    <?= ($_POST['Loc_Ext'] ?? '') === 'Local' ? 'selected' : '' ?>>

                                    Local

                                </option>

                                <option value="Exterior"

                                    <?= ($_POST['Loc_Ext'] ?? '') === 'Exterior' ? 'selected' : '' ?>>

                                    Exterior

                                </option>

                            </select>

                        </div>

                    </div>

                </div>

                <div class="seccion-formulario">

                    <h3>Montos e impuestos</h3>

                    <div class="grid">

                        <div class="campo">

                            <label for="Mont_Col_Grav">Colones gravados</label>

                            <input type="number" step="0.01" min="0"

                                   id="Mont_Col_Grav" name="Mont_Col_Grav"

                                   value="<?= htmlspecialchars($_POST['Mont_Col_Grav'] ?? '') ?>">

                        </div>

                        <div class="campo">

                            <label for="Mont_Col_Ex">Colones exentos</label>

                            <input type="number" step="0.01" min="0"

                                   id="Mont_Col_Ex" name="Mont_Col_Ex"

                                   value="<?= htmlspecialchars($_POST['Mont_Col_Ex'] ?? '') ?>">

                        </div>

                        <div class="campo">

                            <label for="Mont_Dol_Grav">Dólares gravados</label>

                            <input type="number" step="0.01" min="0"

                                   id="Mont_Dol_Grav" name="Mont_Dol_Grav"

                                   value="<?= htmlspecialchars($_POST['Mont_Dol_Grav'] ?? '') ?>">

                        </div>

                        <div class="campo">

                            <label for="Mont_Dol_Ex">Dólares exentos</label>

                            <input type="number" step="0.01" min="0"

                                   id="Mont_Dol_Ex" name="Mont_Dol_Ex"

                                   value="<?= htmlspecialchars($_POST['Mont_Dol_Ex'] ?? '') ?>">

                        </div>

                        <div class="campo">

                            <label for="Tipo_Cambio">Tipo de cambio</label>

                            <input type="number" step="0.01" min="0"

                                   id="Tipo_Cambio" name="Tipo_Cambio"

                                   value="<?= htmlspecialchars($_POST['Tipo_Cambio'] ?? '') ?>">

                        </div>

                        <div class="campo">

                            <label for="IVA">IVA</label>

                            <input type="number" step="0.01" min="0" max="99.99"

                                   id="IVA" name="IVA"

                                   value="<?= htmlspecialchars($_POST['IVA'] ?? '') ?>">

                        </div>

                        <div class="campo">

                            <label for="Total_Fac">Total de factura</label>

                            <input type="number" step="0.01" min="0"

                                   id="Total_Fac" name="Total_Fac"

                                   value="<?= htmlspecialchars($_POST['Total_Fac'] ?? '') ?>"

                                   required>

                        </div>

                    </div>

                </div>

                <div class="seccion-formulario">

                    <h3>Información del combustible</h3>

                    <div class="grid">

                        <div class="campo">

                            <label for="Litros">Litros</label>

                            <input type="number" step="0.001" min="0" max="9999.999"

                                   id="Litros" name="Litros"

                                   value="<?= htmlspecialchars($_POST['Litros'] ?? '') ?>"

                                   required>

                        </div>

                        <div class="campo">

                            <label for="Tipo_Combustible">Tipo de combustible</label>

                            <select id="Tipo_Combustible" name="Tipo_Combustible" required>

                                <option value="">Seleccione...</option>

                                <option value="Super"

                                    <?= ($_POST['Tipo_Combustible'] ?? '') === 'Super' ? 'selected' : '' ?>>

                                    Super

                                </option>

                                <option value="Regular"

                                    <?= ($_POST['Tipo_Combustible'] ?? '') === 'Regular' ? 'selected' : '' ?>>

                                    Regular

                                </option>

                                <option value="Diesel"

                                    <?= ($_POST['Tipo_Combustible'] ?? '') === 'Diesel' ? 'selected' : '' ?>>

                                    Diesel

                                </option>

                            </select>

                        </div>

                    </div>

                </div>

            </div>

            <div class="modal-pie">

                <button type="button" class="boton boton-secundario"

                        id="cancelarModal">

                    Cancelar

                </button>

                <button type="submit" id="guardarFactura" class="boton boton-principal">

                    Guardar factura

                </button>

            </div>

        </form>

    </div>

</div>

<script>
    const modal = document.getElementById('modalFactura');
    const formFactura = document.getElementById('formFactura');
    const accionFormulario = document.getElementById('accionFormulario');
    const idFacturaInput = document.getElementById('Id_Factura');
    const tituloModal = document.getElementById('tituloModal');
    const botonGuardar = document.getElementById('guardarFactura');

    const campos = [
        'Fecha', 'Num_Factura', 'Concepto', 'proveedor', 'clasificacion',
        'Loc_Ext', 'Mont_Col_Grav', 'Mont_Col_Ex', 'Mont_Dol_Grav',
        'Mont_Dol_Ex', 'Tipo_Cambio', 'IVA', 'Total_Fac', 'Litros',
        'Tipo_Combustible'
    ];

    function abrirModal() {
        modal.classList.add('abierto');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-abierto');
        const primerCampo = document.getElementById('Fecha');
        if (primerCampo) primerCampo.focus();
    }

    function cerrarModal() {
        modal.classList.remove('abierto');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-abierto');
        habilitarCampos();
    }

    function habilitarCampos() {
        formFactura.querySelectorAll('input:not([type="hidden"]), select').forEach(c => {
            c.disabled = false;
            c.readOnly = false;
            c.classList.remove('solo-lectura');
        });
        botonGuardar.style.display = '';
    }

    function limpiarFormulario() {
        formFactura.reset();
        idFacturaInput.value = '';
        accionFormulario.value = 'crear';
        habilitarCampos();
        tituloModal.textContent = 'Registrar factura';
        document.querySelector('#modalFactura .modal-encabezado p').textContent =
            'Completa los datos de la factura de combustible.';
        botonGuardar.textContent = 'Guardar factura';
    }

    function cargarDatos(fila) {
        const datos = JSON.parse(fila.closest('tr').dataset.factura);
        limpiarFormulario();
        campos.forEach(nombre => {
            const campo = formFactura.elements.namedItem(nombre);
            if (campo) campo.value = datos[nombre] ?? '';
        });
        idFacturaInput.value = datos.Id_Factura;
        return datos;
    }

    function verFactura(boton) {
        cargarDatos(boton);
        tituloModal.textContent = 'Ver factura #' + idFacturaInput.value;
        document.querySelector('#modalFactura .modal-encabezado p').textContent =
            'Consulta de los datos registrados. No puedes modificarlos desde esta ventana.';
        formFactura.querySelectorAll('input:not([type="hidden"]), select').forEach(c => {
            c.disabled = true;
            c.readOnly = true;
            c.classList.add('solo-lectura');
        });
        botonGuardar.style.display = 'none';
        abrirModal();
    }

    function editarFactura(boton) {
        cargarDatos(boton);
        accionFormulario.value = 'editar';
        tituloModal.textContent = 'Editar factura #' + idFacturaInput.value;
        document.querySelector('#modalFactura .modal-encabezado p').textContent =
            'Modifica los datos necesarios y guarda los cambios.';
        botonGuardar.textContent = 'Guardar cambios';
        abrirModal();
    }

    document.getElementById('abrirModal').addEventListener('click', function () {
        limpiarFormulario();
        abrirModal();
    });
    document.getElementById('cerrarModal').addEventListener('click', cerrarModal);
    document.getElementById('cancelarModal').addEventListener('click', cerrarModal);
    modal.addEventListener('click', e => { if (e.target === modal) cerrarModal(); });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && modal.classList.contains('abierto')) cerrarModal();
    });

    document.getElementById('buscar').addEventListener('input', function () {
        const filtro = this.value.toLowerCase();
        document.querySelectorAll('#tablaFacturas tbody tr').forEach(fila => {
            fila.style.display = fila.textContent.toLowerCase().includes(filtro) ? '' : 'none';
        });
    });

    <?php if ($error): ?>
        <?php if (($_POST['accion'] ?? 'crear') === 'editar' && isset($_POST['Id_Factura'])): ?>
            window.addEventListener('DOMContentLoaded', () => {
                const datos = <?= json_encode([
                    'Id_Factura' => $_POST['Id_Factura'] ?? '',
                    'Fecha' => $_POST['Fecha'] ?? '',
                    'Num_Factura' => $_POST['Num_Factura'] ?? '',
                    'Concepto' => $_POST['Concepto'] ?? '',
                    'proveedor' => $_POST['proveedor'] ?? '',
                    'clasificacion' => $_POST['clasificacion'] ?? '',
                    'Loc_Ext' => $_POST['Loc_Ext'] ?? '',
                    'Mont_Col_Grav' => $_POST['Mont_Col_Grav'] ?? '',
                    'Mont_Col_Ex' => $_POST['Mont_Col_Ex'] ?? '',
                    'Mont_Dol_Grav' => $_POST['Mont_Dol_Grav'] ?? '',
                    'Mont_Dol_Ex' => $_POST['Mont_Dol_Ex'] ?? '',
                    'Tipo_Cambio' => $_POST['Tipo_Cambio'] ?? '',
                    'IVA' => $_POST['IVA'] ?? '',
                    'Total_Fac' => $_POST['Total_Fac'] ?? '',
                    'Litros' => $_POST['Litros'] ?? '',
                    'Tipo_Combustible' => $_POST['Tipo_Combustible'] ?? ''
                ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                limpiarFormulario();
                campos.forEach(nombre => {
                    const campo = formFactura.elements.namedItem(nombre);
                    if (campo) campo.value = datos[nombre] ?? '';
                });
                idFacturaInput.value = <?= json_encode($_POST['Id_Factura'] ?? '') ?>;
                accionFormulario.value = 'editar';
                tituloModal.textContent = 'Editar factura';
                botonGuardar.textContent = 'Guardar cambios';
                abrirModal();
            });
        <?php else: ?>
            window.addEventListener('DOMContentLoaded', () => abrirModal());
        <?php endif; ?>
    <?php endif; ?>
</script>

</body>

</html>
