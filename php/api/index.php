<?php
declare(strict_types=1);

require_once __DIR__ . '/nucleo.php';

const HORARIOS = ['08:30:00', '09:30:00', '10:30:00', '11:30:00', '13:00:00', '16:00:00', '17:30:00']; // = ValidadorCitas
const SQL_COND_DOCTOR = "(LOWER(e.cargo) LIKE '%doctor%' OR LOWER(e.cargo) LIKE '%medic%')";
const SQL_PACIENTE = "SELECT p.id, p.nombres, p.primer_apellido, p.segundo_apellido, p.fecha_nacimiento,
                             p.genero, p.direccion, pa.num_seguro, pa.grupo_sanguineo, pa.alergias
                      FROM pacientes pa
                      INNER JOIN personas p ON pa.id_persona = p.id";

// ===========================================================================
// AUTH
// ===========================================================================
function datosPaciente(PDO $pdo, int $id): array|false
{
    $s = $pdo->prepare(
        "SELECT p.id, p.nombres, p.primer_apellido, p.segundo_apellido, pa.num_seguro
         FROM pacientes pa INNER JOIN personas p ON pa.id_persona = p.id
         WHERE pa.id_persona = :id LIMIT 1"
    );
    $s->execute([':id' => $id]);
    return $s->fetch(PDO::FETCH_ASSOC);
}

function datosEmpleado(PDO $pdo, int $id): array|false
{
    $s = $pdo->prepare(
        "SELECT p.id, p.nombres, p.primer_apellido, p.segundo_apellido, e.cargo, e.especializacion
         FROM empleados e INNER JOIN personas p ON e.id_persona = p.id
         WHERE e.id_persona = :id LIMIT 1"
    );
    $s->execute([':id' => $id]);
    return $s->fetch(PDO::FETCH_ASSOC);
}

function nombreCompleto(array $d): string
{
    return trim($d['nombres'] . ' ' . $d['primer_apellido'] . ' ' . ($d['segundo_apellido'] ?? ''));
}

function login(PDO $pdo): void
{
    $d    = cuerpo();
    $user = trim((string) ($d['user'] ?? ''));
    $pass = (string) ($d['password'] ?? '');
    $tipo = (string) ($d['tipo_acceso'] ?? 'paciente');

    if ($user === '' || $pass === '') {
        throw new ErrorApi('Usuario y contraseña son obligatorios.');
    }
    if (!in_array($tipo, ['paciente', 'personal'], true)) {
        throw new ErrorApi('tipo_acceso debe ser "paciente" o "personal".');
    }
    if (!captchaValido($pdo, (string) ($d['captcha_token'] ?? ''), (string) ($d['captcha'] ?? ''))) {
        throw new ErrorApi('El código de verificación (CAPTCHA) es incorrecto o expiró. Solicita uno nuevo.');
    }

    $clave = claveLogin($user);
    if (($min = loginBloqueado($pdo, $clave)) !== null) {
        throw new ErrorApi("Demasiados intentos fallidos. Intenta de nuevo en $min minuto(s).", 429);
    }

    $cred = BaseDatosFactory::usuario($pdo)->buscarPorCredenciales($user, $pass);
    if (!$cred) {
        loginFallo($pdo, $clave);
        throw new ErrorApi('Usuario o contraseña incorrectos.', 401);
    }
    loginLimpiar($pdo, $clave);

    $idPersona = (int) $cred['id_persona'];

    $emp = datosEmpleado($pdo, $idPersona);
    if ($emp && esAdminCargo($emp['cargo'])) {
        throw new ErrorApi('El administrador no puede ingresar desde la aplicación móvil.', 403);
    }

    if ($tipo === 'paciente') {
        $x = $idPersona ? datosPaciente($pdo, $idPersona) : false;
        if (!$x) {
            throw new ErrorApi('Esta cuenta no está registrada como paciente.', 403);
        }
        $claims = [
            'tipo'            => 'paciente',
            'id_persona'      => (int) $x['id'],
            'paciente_id'     => (int) $x['id'],
            'nombre_completo' => nombreCompleto($x),
            'num_seguro'      => $x['num_seguro'],
        ];
    } else {
        if (!$emp) {
            throw new ErrorApi('Esta cuenta no está registrada como personal de la clínica.', 403);
        }
        $claims = [
            'tipo'            => 'personal',
            'id_persona'      => (int) $emp['id'],
            'nombre_completo' => nombreCompleto($emp),
            'cargo'           => $emp['cargo'],
            'especializacion' => $emp['especializacion'] ?? '',
        ];
    }

    [$token, $exp] = emitirTokenApi($claims);
    salida(200, [
        'ok'         => true,
        'token'      => $token,
        'token_type' => 'Bearer',
        'expira_en'  => $exp - time(),
        'usuario'    => $claims,
    ]);
}

// ===========================================================================
// PERFIL / CUENTA
// ===========================================================================
function perfil(PDO $pdo, array $u): void
{
    if ($u['tipo'] === 'paciente') {
        exito(['tipo' => 'paciente'] + pacientePorId($pdo, (int) $u['paciente_id']));
    }
    $e = datosEmpleado($pdo, (int) $u['id_persona']);
    if (!$e) {
        throw new ErrorApi('Empleado no encontrado.', 404);
    }
    exito([
        'tipo' => 'personal', 'id' => (int) $e['id'], 'nombre_completo' => nombreCompleto($e),
        'cargo' => $e['cargo'], 'especializacion' => $e['especializacion'],
    ]);
}

function pinValido(string $p): bool  { return (bool) preg_match('/^\d{4,6}$/', $p); }
function passValida(string $p): bool { return strlen($p) >= 8 && strlen($p) <= 100; }

function recursoCuenta(PDO $pdo, array $u, string $m, ?string $sub): void
{
    $dao = BaseDatosFactory::confUser($pdo);
    $id  = (int) $u['id_persona'];

    if ($sub === null) {
        permitir($m, ['GET']);
        exito(['tiene_pin' => $dao->tienePin($id)]);
    }
    permitir($m, ['PUT']);
    $d = cuerpo();

    if ($sub === 'pin') {   // {password, pin_actual (si ya tiene), pin_nuevo}
        $pass  = (string) ($d['password'] ?? '');
        $ant   = (string) ($d['pin_actual'] ?? '');
        $nuevo = (string) ($d['pin_nuevo'] ?? '');
        $tiene = $dao->tienePin($id);

        if (!pinValido($nuevo)) throw new ErrorApi('El NIP nuevo debe tener de 4 a 6 dígitos.');
        if ($tiene && !pinValido($ant)) throw new ErrorApi('El NIP actual no es válido.');
        if ($tiene && $ant === $nuevo) throw new ErrorApi('El NIP nuevo debe ser distinto al actual.');
        if ($pass === '' || !$dao->actualizarPin($id, $pass, $ant, $nuevo)) {
            throw new ErrorApi($tiene ? 'Contraseña o NIP actual incorrectos.' : 'La contraseña es incorrecta.');
        }
        exito(null, 200, $tiene ? 'NIP actualizado correctamente.' : 'NIP creado correctamente.');
    }

    if ($sub === 'password') {   // {pin, password_actual, password_nueva}
        $pin   = (string) ($d['pin'] ?? '');
        $ant   = (string) ($d['password_actual'] ?? '');
        $nueva = (string) ($d['password_nueva'] ?? '');

        if (!$dao->tienePin($id)) throw new ErrorApi('Aún no tienes un NIP. Créalo primero en /cuenta/pin.', 409);
        if (!pinValido($pin)) throw new ErrorApi('El NIP no es válido.');
        if (!passValida($nueva)) throw new ErrorApi('La contraseña nueva debe tener entre 8 y 100 caracteres.');
        if ($nueva === $ant) throw new ErrorApi('La contraseña nueva debe ser distinta a la actual.');
        if ($ant === '' || !$dao->actualizarPassword($id, $pin, $ant, $nueva)) {
            throw new ErrorApi('NIP o contraseña actual incorrectos.');
        }
        exito(null, 200, 'Contraseña actualizada correctamente.');
    }
    fallo(404, 'Recurso no encontrado.');
}

// ===========================================================================
// DOCTORES
// ===========================================================================
function recursoDoctores(PDO $pdo, string $m, ?string $idStr, ?string $sub): void
{
    permitir($m, ['GET']);

    if ($idStr === null) {
        $filas = $pdo->query(
            "SELECT p.id AS doctor_id,
                    TRIM(CONCAT_WS(' ', p.nombres, p.primer_apellido, p.segundo_apellido)) AS nombre_doctor,
                    COALESCE(e.especializacion, e.cargo) AS especialidad
             FROM empleados e INNER JOIN personas p ON e.id_persona = p.id
             WHERE " . SQL_COND_DOCTOR . "
             ORDER BY especialidad ASC, nombre_doctor ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($filas as &$f) {
            $f['doctor_id'] = (int) $f['doctor_id'];
        }
        exito($filas);
    }

    // GET /doctores/{id}/disponibilidad?fecha=YYYY-MM-DD
    $doc = idRuta($idStr);
    if ($sub !== 'disponibilidad') {
        fallo(404, 'Recurso no encontrado.');
    }
    if (!esDoctor($pdo, $doc)) {
        throw new ErrorApi('Médico no encontrado.', 404);
    }
    $fecha = fechaYmd((string) ($_GET['fecha'] ?? ''));
    $hoy   = date('Y-m-d');

    $libres = [];
    if ($fecha >= $hoy) {
        $s = $pdo->prepare(
            "SELECT fecha_hora FROM citas
             WHERE doctor_id = :d AND LOWER(estado) <> 'cancelada'
               AND fecha_hora >= :a AND fecha_hora < :b"
        );
        $s->execute([
            ':d' => $doc,
            ':a' => $fecha . ' 00:00:00',
            ':b' => date('Y-m-d', strtotime($fecha . ' +1 day')) . ' 00:00:00',
        ]);
        $ocupadas = array_map(fn($x) => substr((string) $x, 11, 8), $s->fetchAll(PDO::FETCH_COLUMN));
        $ahora = date('H:i:s');
        foreach (HORARIOS as $h) {
            if (!in_array($h, $ocupadas, true) && ($fecha > $hoy || $h > $ahora)) {
                $libres[] = $h;
            }
        }
    }
    exito(['doctor_id' => $doc, 'fecha' => $fecha, 'horarios_libres' => $libres]);
}

function esDoctor(PDO $pdo, int $id): bool
{
    $s = $pdo->prepare("SELECT 1 FROM empleados e WHERE e.id_persona = :i AND " . SQL_COND_DOCTOR);
    $s->execute([':i' => $id]);
    return (bool) $s->fetchColumn();
}

// ===========================================================================
// CITAS
// ===========================================================================
function sqlCitas(): string
{
    return "SELECT c.id, c.fecha_hora, c.motivo, c.estado, c.paciente_id, c.doctor_id,
                   TRIM(CONCAT_WS(' ', pp.nombres, pp.primer_apellido, pp.segundo_apellido)) AS paciente_nombre,
                   TRIM(CONCAT_WS(' ', pd.nombres, pd.primer_apellido, pd.segundo_apellido)) AS doctor_nombre,
                   COALESCE(e.especializacion, e.cargo) AS especialidad
            FROM citas c
            INNER JOIN personas pp ON pp.id = c.paciente_id
            INNER JOIN empleados e ON e.id_persona = c.doctor_id
            INNER JOIN personas pd ON pd.id = e.id_persona";
}

function citaFila(array $f): array
{
    $f['id']          = (int) $f['id'];
    $f['paciente_id'] = (int) $f['paciente_id'];
    $f['doctor_id']   = (int) $f['doctor_id'];
    return $f;
}

/** 404 si no existe o (siendo paciente) no es suya: no revela si existe. */
function citaPorId(PDO $pdo, int $id, array $u): array
{
    $s = $pdo->prepare(sqlCitas() . ' WHERE c.id = :id');
    $s->execute([':id' => $id]);
    $f = $s->fetch(PDO::FETCH_ASSOC);
    if (!$f || ($u['tipo'] === 'paciente' && (int) $f['paciente_id'] !== (int) $u['paciente_id'])) {
        throw new ErrorApi('Cita no encontrada.', 404);
    }
    return citaFila($f);
}

function listarCitas(PDO $pdo, array $u): void
{
    $w = [];
    $p = [];
    if ($u['tipo'] === 'paciente') {
        $w[] = 'c.paciente_id = :pac';
        $p[':pac'] = (int) $u['paciente_id'];
    } elseif (isset($_GET['paciente_id'])) {
        $w[] = 'c.paciente_id = :pac';
        $p[':pac'] = idRuta((string) $_GET['paciente_id']);
    }
    if (isset($_GET['doctor_id'])) {
        $w[] = 'c.doctor_id = :doc';
        $p[':doc'] = idRuta((string) $_GET['doctor_id']);
    }
    if (!empty($_GET['estado'])) {
        $w[] = 'LOWER(c.estado) = :est';
        $p[':est'] = mb_strtolower((string) $_GET['estado'], 'UTF-8');
    }
    if (!empty($_GET['desde'])) {
        $w[] = 'c.fecha_hora >= :desde';
        $p[':desde'] = fechaYmd((string) $_GET['desde']) . ' 00:00:00';
    }
    if (!empty($_GET['hasta'])) {
        $w[] = 'c.fecha_hora <= :hasta';
        $p[':hasta'] = fechaYmd((string) $_GET['hasta']) . ' 23:59:59';
    }

    [$lim, $pag, $off] = paginacion();
    $sql = sqlCitas() . ($w ? ' WHERE ' . implode(' AND ', $w) : '')
         . " ORDER BY c.fecha_hora ASC LIMIT $lim OFFSET $off";
    $s = $pdo->prepare($sql);
    $s->execute($p);

    salida(200, [
        'ok' => true, 'pagina' => $pag, 'limite' => $lim,
        'data' => array_map('citaFila', $s->fetchAll(PDO::FETCH_ASSOC)),
    ]);
}

function crearCita(PDO $pdo, array $u): void
{
    $d       = cuerpo();
    $esPac   = $u['tipo'] === 'paciente';
    $pacId   = $esPac ? (int) $u['paciente_id'] : entero($d['paciente_id'] ?? null, 'paciente_id');
    $estado  = $esPac ? 'Pendiente' : ValidadorCitas::validarEstado($d['estado'] ?? 'Pendiente');
    $fh      = ValidadorCitas::validarFechaHora($d['fecha_hora'] ?? null, false, $esPac);
    $motivo  = ValidadorCitas::validarMotivo($d['motivo'] ?? null);
    $docId   = entero($d['doctor_id'] ?? null, 'doctor_id');

    if ($esPac && !esDoctor($pdo, $docId)) {
        throw new ErrorApi('Selecciona un médico válido.');
    }

    $id = BaseDatosFactory::cita($pdo)->guardarSinChoque(new Cita($fh, $motivo, $estado, $pacId, $docId));
    if ($id === null) {
        throw new ErrorApi('Ese médico ya tiene una cita en ese horario.', 409);
    }
    exito(citaPorId($pdo, $id, $u), 201, 'Cita registrada.');
}

/** PUT (completo) y PATCH (parcial). Campos: fecha_hora, motivo, doctor_id, estado. */
function actualizarCita(PDO $pdo, array $u, int $id, array $d, bool $parcial): void
{
    $actual = citaPorId($pdo, $id, $u);
    $campos = ['fecha_hora', 'motivo', 'doctor_id', 'estado'];

    $extra = array_diff(array_keys($d), $campos);
    if ($extra) {
        throw new ErrorApi('Campos no permitidos: ' . implode(', ', $extra), 400);
    }
    if ($parcial && !$d) {
        throw new ErrorApi('Envía al menos un campo a modificar.', 400);
    }
    if (!$parcial && ($faltan = array_diff($campos, array_keys($d)))) {
        throw new ErrorApi('Faltan campos: ' . implode(', ', $faltan) . '.');
    }

    $n = [];
    foreach ($campos as $c) {
        $n[$c] = array_key_exists($c, $d) ? $d[$c] : $actual[$c];
    }

    $esPac = $u['tipo'] === 'paciente';
    if ($esPac) {
        if (strtolower($actual['estado']) === 'cancelada') {
            throw new ErrorApi('La cita ya está cancelada.', 409);
        }
        if ($n['estado'] !== $actual['estado'] && $n['estado'] !== 'Cancelada') {
            throw new ErrorApi('Estado no permitido.', 403);
        }
    }

    if ($esPac && $n['estado'] === 'Cancelada') {
        // Al cancelar no se altera nada más
        $fh = $actual['fecha_hora'];
        $motivo = $actual['motivo'];
        $docId = $actual['doctor_id'];
        $estado = 'Cancelada';
    } else {
        $fh     = ValidadorCitas::validarFechaHora($n['fecha_hora'], !$esPac, $esPac);
        $motivo = ValidadorCitas::validarMotivo($n['motivo']);
        $docId  = entero($n['doctor_id'], 'doctor_id');
        $estado = $n['estado'] === $actual['estado'] ? $actual['estado'] : ValidadorCitas::validarEstado($n['estado']);
        if ($esPac && $docId !== $actual['doctor_id'] && !esDoctor($pdo, $docId)) {
            throw new ErrorApi('Selecciona un médico válido.');
        }
    }

    $res = BaseDatosFactory::cita($pdo)->guardarSinChoque(
        new Cita($fh, $motivo, $estado, $actual['paciente_id'], $docId), $id
    );
    if ($res === null) {
        throw new ErrorApi('Ese médico ya tiene una cita en ese horario.', 409);
    }
    exito(citaPorId($pdo, $id, $u), 200, 'Cita actualizada.');
}

function recursoCitas(PDO $pdo, array $u, string $m, ?string $idStr): void
{
    if ($idStr === null) {
        permitir($m, ['GET', 'POST']);
        if ($m === 'GET') {
            listarCitas($pdo, $u);
        }
        crearCita($pdo, $u);
    }

    permitir($m, ['GET', 'PUT', 'PATCH', 'DELETE']);
    $id = idRuta($idStr);

    if ($m === 'GET') {
        exito(citaPorId($pdo, $id, $u));
    }
    if ($m === 'DELETE') {   // cancelar (no borra físicamente)
        $actual = citaPorId($pdo, $id, $u);
        if (strtolower($actual['estado']) === 'cancelada') {
            throw new ErrorApi('La cita ya está cancelada.', 409);
        }
        actualizarCita($pdo, $u, $id, ['estado' => 'Cancelada'], true);
    }
    actualizarCita($pdo, $u, $id, cuerpo(), $m === 'PATCH');
}

// ===========================================================================
// PACIENTES (solo personal)
// ===========================================================================
function pacientePorId(PDO $pdo, int $id): array
{
    $s = $pdo->prepare(SQL_PACIENTE . ' WHERE pa.id_persona = :id');
    $s->execute([':id' => $id]);
    $f = $s->fetch(PDO::FETCH_ASSOC);
    if (!$f) {
        throw new ErrorApi('Paciente no encontrado.', 404);
    }
    $f['id'] = (int) $f['id'];
    return $f;
}

function listarPacientes(PDO $pdo): void
{
    $where = '';
    $p = [];
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where = " WHERE LOWER(CONCAT_WS(' ', p.nombres, p.primer_apellido, p.segundo_apellido)) LIKE :q1
                      OR LOWER(pa.num_seguro) LIKE :q2";
        $like = '%' . mb_strtolower($q, 'UTF-8') . '%';
        $p = [':q1' => $like, ':q2' => $like];
    }
    [$lim, $pag, $off] = paginacion();
    $s = $pdo->prepare(SQL_PACIENTE . $where . " ORDER BY p.primer_apellido ASC, p.id ASC LIMIT $lim OFFSET $off");
    $s->execute($p);
    $filas = $s->fetchAll(PDO::FETCH_ASSOC);
    foreach ($filas as &$f) {
        $f['id'] = (int) $f['id'];
    }
    salida(200, ['ok' => true, 'pagina' => $pag, 'limite' => $lim, 'data' => $filas]);
}

function crearPaciente(PDO $pdo): void
{
    $d = cuerpo();
    ValidadorPersonas::persona($d);
    ValidadorPersonas::paciente($d);
    $conUsuario = trim((string) ($d['user'] ?? '')) !== '' || (string) ($d['password'] ?? '') !== '';
    if ($conUsuario) {
        ValidadorPersonas::credenciales($d);
    }

    $pdo->beginTransaction();
    try {
        $id = BaseDatosFactory::persona($pdo)->insertarRetornandoId(new persona(
            txt($d['nombres']), txt($d['primer_apellido']), nulo($d['segundo_apellido'] ?? null),
            txt($d['fecha_nacimiento']), nulo($d['genero'] ?? null), nulo($d['direccion'] ?? null)
        ));
        if ($id === null) {
            throw new ErrorApi('No se pudo crear la persona.', 500);
        }
        BaseDatosFactory::paciente($pdo)->insertar(new paciente(
            $id, txt($d['num_seguro']), nulo($d['grupo_sanguineo'] ?? null), nulo($d['alergias'] ?? null)
        ));
        if ($conUsuario) {
            BaseDatosFactory::usuario($pdo)->crear(trim((string) $d['user']), (string) $d['password'], $id);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    exito(pacientePorId($pdo, $id), 201, 'Paciente registrado.');
}

function actualizarPaciente(PDO $pdo, int $id, array $d, bool $parcial): void
{
    $actual = pacientePorId($pdo, $id);
    $campos = ['nombres', 'primer_apellido', 'segundo_apellido', 'fecha_nacimiento', 'genero',
               'direccion', 'num_seguro', 'grupo_sanguineo', 'alergias'];

    $extra = array_diff(array_keys($d), $campos);
    if ($extra) {
        throw new ErrorApi('Campos no permitidos: ' . implode(', ', $extra), 400);
    }
    if ($parcial) {
        if (!$d) {
            throw new ErrorApi('Envía al menos un campo a modificar.', 400);
        }
        unset($actual['id']);
        $n = array_merge($actual, $d);
    } else {
        $req = ['nombres', 'primer_apellido', 'fecha_nacimiento', 'num_seguro'];
        if ($faltan = array_diff($req, array_keys($d))) {
            throw new ErrorApi('Faltan campos: ' . implode(', ', $faltan) . '.');
        }
        $n = array_merge(array_fill_keys($campos, null), $d);
    }

    ValidadorPersonas::persona($n);
    ValidadorPersonas::paciente($n);

    $pdo->beginTransaction();
    try {
        BaseDatosFactory::persona($pdo)->actualizar(new persona(
            txt($n['nombres']), txt($n['primer_apellido']), nulo($n['segundo_apellido']),
            txt($n['fecha_nacimiento']), nulo($n['genero']), nulo($n['direccion'])
        ), $id);
        BaseDatosFactory::paciente($pdo)->actualizar(new paciente(
            $id, txt($n['num_seguro']), nulo($n['grupo_sanguineo']), nulo($n['alergias'])
        ));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    exito(pacientePorId($pdo, $id), 200, 'Paciente actualizado.');
}

function recursoPacientes(PDO $pdo, string $m, ?string $idStr): void
{
    if ($idStr === null) {
        permitir($m, ['GET', 'POST']);
        if ($m === 'GET') {
            listarPacientes($pdo);
        }
        crearPaciente($pdo);
    }
    permitir($m, ['GET', 'PUT', 'PATCH']);
    $id = idRuta($idStr);
    if ($m === 'GET') {
        exito(pacientePorId($pdo, $id));
    }
    actualizarPaciente($pdo, $id, cuerpo(), $m === 'PATCH');
}

// ===========================================================================
// ENRUTADOR
// ===========================================================================
$metodo = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
// Clientes que no soportan PATCH/PUT/DELETE pueden enviar POST + X-HTTP-Method-Override
if ($metodo === 'POST' && !empty($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
    $o = strtoupper((string) $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
    if (in_array($o, ['PUT', 'PATCH', 'DELETE'], true)) {
        $metodo = $o;
    }
}

$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$pos  = strpos($ruta, '/api/');
$seg  = $pos === false ? [] : array_values(array_filter(explode('/', substr($ruta, $pos + 5)), 'strlen'));
$recurso = $seg[0] ?? '';
$id  = $seg[1] ?? null;
$sub = $seg[2] ?? null;

try {
    $pdo = BaseDatosFactory::pdo();   // también carga los modelos

    if ($recurso === 'captcha') {
        permitir($metodo, ['GET']);
        exito(captchaNuevo());
    }
    if ($recurso === 'auth' && $id === 'login') {
        permitir($metodo, ['POST']);
        login($pdo);
    }

    // Todo lo demás exige token de la app (y nunca del administrador)
    $u = apiUsuario();

    switch ($recurso) {
        case 'perfil':
            permitir($metodo, ['GET']);
            perfil($pdo, $u);
            break;
        case 'cuenta':
            recursoCuenta($pdo, $u, $metodo, $id);
            break;
        case 'doctores':
            recursoDoctores($pdo, $metodo, $id, $sub);
            break;
        case 'citas':
            recursoCitas($pdo, $u, $metodo, $id);
            break;
        case 'pacientes':
            soloPersonal($u);
            recursoPacientes($pdo, $metodo, $id);
            break;
        default:
            fallo(404, 'Recurso no encontrado.');
    }

} catch (ErrorApi $e) {
    fallo($e->http, $e->getMessage());
} catch (InvalidArgumentException $e) {
    fallo(422, $e->getMessage());
} catch (ConfUserBloqueadoException $e) {
    fallo(429, "Demasiados intentos fallidos. Intenta de nuevo en {$e->minutos} minuto(s).");
} catch (PDOException $e) {
    error_log('[api] ' . $e->getMessage());
    switch (BaseDatosFactory::tipoError($e)) {
        case 'duplicado': fallo(409, 'Registro duplicado (número de seguro o usuario ya existen).');
        case 'fk':        fallo(422, 'Referencia inválida: el paciente, médico o persona indicado no existe.');
        case 'regla':     fallo(404, BaseDatosFactory::mensajeError($e));
        case 'formato':   fallo(422, 'Formato de dato inválido.');
    }
    fallo(500, 'Error de base de datos.');
} catch (Throwable $e) {
    error_log('[api] ' . $e->getMessage());
    fallo(500, 'Error interno.');
}