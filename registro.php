<?php
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function responderRegistro(int $codigo, bool $registrado, string $mensaje): never {
    http_response_code($codigo);
    echo json_encode(['registrado' => $registrado, 'mensaje' => $mensaje], JSON_UNESCAPED_UNICODE);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responderRegistro(405, false, 'Metodo no permitido.');
}
$cuerpo = file_get_contents('php://input', false, null, 0, 16385);
if (strlen($cuerpo) > 16384) responderRegistro(413, false, 'Solicitud demasiado grande.');
try {
    $entrada = json_decode($cuerpo, true, 16, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    responderRegistro(400, false, 'JSON invalido.');
}
foreach ([
    'nombreApellido',
    'numeroIdentificacion',
    'correoElectronico',
    'contrasena',
    'tipoIdentificacion'
] as $campo) {
    if (!is_array($entrada) || !is_string($entrada[$campo] ?? null)) {
        responderRegistro(400, false, 'Complete todos los campos del registro.');
    }
}
$nombreRegistro = trim($entrada['nombreApellido']);
$identificacionRegistro = trim($entrada['numeroIdentificacion']);
$correoRegistro = strtolower(trim($entrada['correoElectronico']));
$claveRegistro = $entrada['contrasena'];
$tipoIdentificacion = $entrada['tipoIdentificacion'];

// Validar nombre y apellido
if (
    preg_match_all('/./us', $nombreRegistro) > 150 ||
    !preg_match(
        '/^[\p{L}\p{M}]+(?:[ \x{27}\x{2019}-]+[\p{L}\p{M}]+)*$/uD',
        $nombreRegistro
    )
) {
    responderRegistro(
        400,
        false,
        'Ingrese un nombre válido, sin números ni símbolos extraños.'
    );
}

// Validar cédula ecuatoriana
if ($tipoIdentificacion === 'cedula') {

    if (
        !preg_match('/^[0-9]{10}$/D', $identificacionRegistro) ||
        count(array_unique(str_split($identificacionRegistro))) === 1
    ) {
        responderRegistro(400, false, 'Ingrese una cédula válida.');
    }

    $provincia = (int) substr($identificacionRegistro, 0, 2);

    if (
        ($provincia < 1 || $provincia > 24) &&
        $provincia !== 30
    ) {
        responderRegistro(400, false, 'Código de cédula inválido.');
    }

    $suma = 0;

    for ($i = 0; $i < 9; $i++) {

        $digito = (int) $identificacionRegistro[$i];

        if ($i % 2 === 0) {

            $digito *= 2;

            if ($digito > 9) {
                $digito -= 9;
            }
        }

        $suma += $digito;
    }

    $digitoVerificador = (10 - $suma % 10) % 10;

    if ($digitoVerificador !== (int) $identificacionRegistro[9]) {
        responderRegistro(400, false, 'Cédula ecuatoriana inválida.');
    }

// Validar pasaporte
} elseif ($tipoIdentificacion === 'pasaporte') {

    if (!preg_match(
        '/^[A-Za-z0-9][A-Za-z0-9-]{2,28}[A-Za-z0-9]$/D',
        $identificacionRegistro
    )) {
        responderRegistro(400, false, 'Ingrese un pasaporte válido.');
    }

} else {

    responderRegistro(
        400,
        false,
        'Seleccione un tipo de identificación válido.'
    );
}

// Validar correo electrónico
if (
    strlen($correoRegistro) > 254 ||
    !filter_var($correoRegistro, FILTER_VALIDATE_EMAIL)
) {
    responderRegistro(
        400,
        false,
        'Ingrese un correo electrónico válido.'
    );
}

// Validar longitud de contraseña
$longitudClave = preg_match_all('/./us', $claveRegistro);

if (
    $longitudClave < 8 ||
    $longitudClave > 64 ||
    strlen($claveRegistro) > 72
) {
    responderRegistro(
        400,
        false,
        'La contraseña debe tener entre 8 y 64 caracteres y no superar 72 bytes.'
    );
}

// Validar mayúscula
if (!preg_match('/\p{Lu}/u', $claveRegistro)) {
    responderRegistro(400, false, 'Incluya una letra mayúscula.');
}

// Validar minúscula
if (!preg_match('/\p{Ll}/u', $claveRegistro)) {
    responderRegistro(400, false, 'Incluya una letra minúscula.');
}

// Validar número
if (!preg_match('/[0-9]/', $claveRegistro)) {
    responderRegistro(400, false, 'Incluya un número.');
}

// Validar carácter especial
if (!preg_match('/[\p{P}\p{S}]/u', $claveRegistro)) {
    responderRegistro(400, false, 'Incluya un carácter especial.');
}

// Rechazar caracteres de control
if (preg_match('/\p{Cc}/u', $claveRegistro)) {
    responderRegistro(
        400,
        false,
        'La contraseña contiene caracteres no permitidos.'
    );
}
require_once __DIR__ . '/conexion.php';
try {
    $hashRegistro = password_hash($claveRegistro, PASSWORD_BCRYPT);
    $conexion->beginTransaction();
    // Serializa los registros para comprobar tambien los identificadores antiguos.
    $conexion->query('SELECT pg_advisory_xact_lock(728304612)');
    $duplicado = $conexion->prepare(
        'SELECT 1 FROM public.usuarios WHERE LOWER(identificador_usuario) = :correo_identificador
         OR identificador_usuario = :identificador_antiguo
         OR LOWER(correo_electronico) = :correo OR numero_identificacion = :identificacion LIMIT 1'
    );
    $duplicado->execute([
        'correo_identificador' => $correoRegistro, 'identificador_antiguo' => $identificacionRegistro,
        'correo' => $correoRegistro, 'identificacion' => $identificacionRegistro
    ]);
    if ($duplicado->fetchColumn()) {
        $conexion->rollBack();
        responderRegistro(409, false, 'Ya existe una cuenta con ese correo o identificacion.');
    }
    $consultaRegistro = $conexion->prepare(
        "INSERT INTO public.usuarios
         (identificador_usuario, contrasena_hash, id_rol, nombre_apellido, numero_identificacion, correo_electronico)
         VALUES (:identificador, :hash, (SELECT id_rol FROM public.roles WHERE nombre_rol = 'estudiante' ORDER BY id_rol LIMIT 1),
                 :nombre, :identificacion, :correo)"
    );
    $consultaRegistro->execute([
        'identificador' => $correoRegistro, 'hash' => $hashRegistro, 'nombre' => $nombreRegistro,
        'identificacion' => $identificacionRegistro, 'correo' => $correoRegistro
    ]);
    $conexion->commit();
    responderRegistro(201, true, 'Cuenta creada. Ya puedes iniciar sesion con tu correo o identificacion.');
} catch (Throwable $e) {
    if ($conexion->inTransaction()) $conexion->rollBack();
    if ($e instanceof PDOException && $e->getCode() === '23505') {
        responderRegistro(409, false, 'Ya existe una cuenta con ese correo o identificacion.');
    }
    error_log('ERROR REGISTRO: ' . $e->getMessage());
    responderRegistro(500, false, 'No fue posible crear la cuenta.');
}
