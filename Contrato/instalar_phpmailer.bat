@echo off
cd /d "%~dp0"
echo Instalando PHPMailer en: %CD%
echo.
composer require phpmailer/phpmailer
if errorlevel 1 (
  echo.
  echo No se pudo instalar PHPMailer. Verifique que Composer este instalado y que use el PHP de XAMPP.
  echo Si el comando composer no se reconoce, instale Composer para Windows y vuelva a ejecutar este archivo.
) else (
  echo.
  echo Instalacion terminada. Compruebe que existe vendor\autoload.php.
)
echo.
pause
