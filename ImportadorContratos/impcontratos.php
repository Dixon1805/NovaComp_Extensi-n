
<?php
session_start();

// Token de seguridad para la importación de garantías.
if (empty($_SESSION['csrf_garantias'])) {
    $_SESSION['csrf_garantias'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Importador de contratos y garantías</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 30px 16px;
            font-family: Arial, Helvetica, sans-serif;
            color: #202938;
            background: #f4f6f9;
        }

        .contenedor {
            max-width: 900px;
            margin: 30px auto;
            padding: 32px;
            background: #fff;
            border: 1px solid #e1e6ed;
            border-radius: 14px;
            box-shadow: 0 8px 28px rgba(20, 35, 55, .07);
        }

        h1 { margin: 0 0 10px; font-size: 28px; }

        .descripcion {
            margin-bottom: 26px;
            color: #5b6574;
            line-height: 1.6;
        }

        .zona-archivo {
            padding: 28px;
            text-align: center;
            background: #f8fafc;
            border: 2px dashed #b8c4d3;
            border-radius: 12px;
        }

        .campo-tipo {
            margin-bottom: 22px;
            text-align: left;
        }

        .campo-tipo label {
            display: block;
            margin-bottom: 9px;
            font-weight: bold;
        }

        select, input[type="file"] {
            display: block;
            width: 100%;
            padding: 13px;
            color: #202938;
            font-size: 15px;
            background: white;
            border: 1px solid #d5dce5;
            border-radius: 8px;
        }

        input[type="file"] { margin: 18px 0; }

        button {
            padding: 13px 22px;
            color: white;
            font-size: 15px;
            font-weight: bold;
            background: #1e4f91;
            border: none;
            border-radius: 8px;
            cursor: pointer;
        }

        button:hover { background: #173e73; }

        .requisitos {
            margin-top: 24px;
            color: #465164;
            line-height: 1.8;
        }

        code {
            padding: 2px 5px;
            background: #edf1f5;
            border-radius: 4px;
        }

        @media (max-width: 600px) {
            .contenedor { padding: 22px 18px; }
            h1 { font-size: 24px; }
            .zona-archivo { padding: 20px 14px; }
        }
    </style>
</head>

<body>
<main class="contenedor">
    <h1>Importador de contratos y garantías</h1>

    <p class="descripcion">
        Selecciona qué información deseas importar y luego elige
        el archivo Excel. El sistema mostrará una vista previa
        con los errores y advertencias antes de guardar los datos.
    </p>

    <form
        id="formImportacion"
        action="previsualizar.php"
        method="POST"
        enctype="multipart/form-data"
    >
        <input
            type="hidden"
            name="csrf_garantias"
            value="<?= htmlspecialchars(
                $_SESSION['csrf_garantias'],
                ENT_QUOTES,
                'UTF-8'
            ) ?>"
        >

        <div class="zona-archivo">
            <div class="campo-tipo">
                <label for="tipo_importacion">¿Qué deseas importar?</label>

                <select
                    id="tipo_importacion"
                    name="tipo_importacion"
                    required
                >
                    <option value="contratos" selected>Contratos</option>
                    <option value="garantias">Garantías</option>
                </select>
            </div>

            <strong>Seleccionar archivo de Excel</strong>

            <input
                type="file"
                name="archivo_excel"
                accept=".xlsx,.xls"
                required
            >

            <button type="submit">Revisar archivo</button>
        </div>
    </form>

    <div class="requisitos">
        <strong>Antes de seleccionar el archivo:</strong>
        <ul>
            <li>Selecciona si deseas importar contratos o garantías.</li>
            <li>Se admiten archivos <code>.xlsx</code> y <code>.xls</code>.</li>
            <li>Los encabezados deben corresponder al tipo de importación.</li>
            <li>Revisa la vista previa antes de guardar los datos.</li>
        </ul>
    </div>
</main>

<script>
document.addEventListener("DOMContentLoaded", function () {
    const formulario = document.getElementById("formImportacion");
    const selector = document.getElementById("tipo_importacion");

    formulario.addEventListener("submit", function () {
        if (selector.value === "garantias") {
            formulario.action = "previsualizar_garantias.php";
        } else {
            formulario.action = "previsualizar.php";
        }
    });
});
</script>
</body>
</html>
