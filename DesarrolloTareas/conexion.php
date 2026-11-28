<?php

$host = "DESKTOP-5SMNR00";
$dbname = "NovaComp";
$username = "Jafet";
$password = "Jafet2211";

try {
    $conexion = new PDO(
        "sqlsrv:Server=$host;Database=$dbname",
        $username,
        $password
    );

    $conexion->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

} catch (PDOException $e) {
    die("Error de conexión: " . $e->getMessage());
}

?>