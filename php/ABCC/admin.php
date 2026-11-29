<?php
declare(strict_types=1);

/**
 * API del administrador único. Todas las acciones llegan por POST JSON: {"accion": "...", ...}
 *   listar_personas | crear_persona | crear_paciente | crear_empleado
 *   crear_acceso | restablecer_usuario | listar_tabla | eliminar_fila
 */
require_once __DIR__ . '/../auth/autenticacion.php';
require_once __DIR__ . '/../baseDatos/BaseDatosFactory.php';
require_once __DIR__ . '/../validaciones/validacionesPersona.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');   // las respuestas pueden traer contraseñas temporales

$u = requerirCargoApi(['administrador']);   // 401/403 en JSON si no es el administrador

class ErrorAdmin extends RuntimeException
{
    public function __construct(string $mensaje, public int $http = 422)
    {
        parent::__construct($mensaje);
    }
}

/** Lista blanca de tablas => columna que identifica la fila. Nada fuera de aquí se puede tocar. */
const TABLAS = [
    'personas'           => 'id',
    'empleados'          => 'id_persona',
    'pacientes'          => 'id_persona',
    'citas'              => 'id',
    'usuarios'           => 'id',
    'registros'          => 'id',
    'intentos_seguridad' => 'clave',
];

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------
function esCargoAdmin(?string $cargo): bool
{
    return mb_strtolower(trim((string) $cargo), 'UTF-8') === 'administrador';
}

function idsAdmin(PDO $pdo): array
{
    $r = $pdo->query("SELECT id_persona FROM empleados WHERE LOWER(TRIM(cargo)) = 'administrador'");
    return array_map('intval', $r->fetchAll(PDO::FETCH_COLUMN));
}

function escalar(PDO $pdo, string $sql, array $params = []): mixed
{
    $s = $pdo->prepare($sql);
    $s->execute($params);
    return $s->fetchColumn();
}

function passwordAleatoria(int $largo = 12): string
{
    // Sin caracteres ambiguos (0/O, 1/l/I); garantiza mayúscula, minúscula y número
    $grupos = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789'];
    $todo   = implode('', $grupos);
    $car    = [];
    foreach ($grupos as $g) {
        $car[] = $g[random_int(0, strlen($g) - 1)];
    }
    while (count($car) < $largo) {
        $car[] = $todo[random_int(0, strlen($todo) - 1)];
    }
    for ($i = count($car) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$car[$i], $car[$j]] = [$car[$j], $car[$i]];
    }
    return implode('', $car);
}

function enteroPositivo(mixed $v, string $campo): int
{
    if (is_bool($v) || filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
        throw new ErrorAdmin("'$campo' debe ser un número entero positivo.");
    }
    return (int) $v;
}

function bandera(mixed $v): bool
{
    return $v === true || $v === 1 || $v === '1' || $v === 'true';
}

function textoONull(array $d, string $k): ?string
{
    $t = trim((string) ($d[$k] ?? ''));
    return $t !== '' ? $t : null;
}

function revertir(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

function usuarioExiste(PDO $pdo, string $user): bool
{
    $col = BaseDatosFactory::esSupabase() ? '"user"' : '`user`';
    return (bool) escalar($pdo, "SELECT 1 FROM usuarios WHERE {$col} = :u LIMIT 1", [':u' => sha1(trim($user))]);
}

function personaTieneUsuario(PDO $pdo, int $id): bool
{
    return (int) escalar($pdo, 'SELECT COUNT(*) FROM usuarios WHERE iddocpac = :id', [':id' => $id]) > 0;
}

function existePersona(PDO $pdo, int $id): bool
{
    return (bool) escalar($pdo, 'SELECT 1 FROM personas WHERE id = :id', [':id' => $id]);
}

function datosPersona(array $d): array
{
    return [
        'nombres'          => trim((string) ($d['nombres'] ?? '')),
        'primer_apellido'  => trim((string) ($d['primer_apellido'] ?? '')),
        'segundo_apellido' => textoONull($d, 'segundo_apellido'),
        'fecha_nacimiento' => trim((string) ($d['fecha_nacimiento'] ?? '')),
        'genero'           => textoONull($d, 'genero'),
        'direccion'        => textoONull($d, 'direccion'),
    ];
}

function insertarPersona(PDO $pdo, array $p): int
{
    $id = BaseDatosFactory::persona($pdo)->insertarRetornandoId(new persona(
        $p['nombres'], $p['primer_apellido'], $p['segundo_apellido'],
        $p['fecha_nacimiento'], $p['genero'], $p['direccion']
    ));
    if ($id === null) {
        throw new ErrorAdmin('No se pudo crear la persona.', 500);
    }
    return $id;
}

function tablaValida(mixed $t): string
{
    $t = strtolower(trim((string) $t));
    if (!array_key_exists($t, TABLAS)) {
        throw new ErrorAdmin('Tabla no permitida.', 400);
    }
    return $t;
}

/** Filas que pertenecen al administrador único: no se pueden borrar (evita dejar el sistema sin admin). */
function filaProtegida(string $tabla, array $fila, array $admins): bool
{
    return match ($tabla) {
        'personas'  => in_array((int) ($fila['id'] ?? 0), $admins, true),
        'empleados' => in_array((int) ($fila['id_persona'] ?? 0), $admins, true),
        'usuarios'  => in_array((int) ($fila['iddocpac'] ?? 0), $admins, true),
        default     => false,
    };
}

/**
 * Alta de paciente o empleado, con persona nueva o existente y con/sin usuario.
 * Valida todo primero y escribe dentro de una sola transacción.
 */
function altaCuenta(PDO $pdo, array $d, string $rol): array
{
    $modo       = (string) ($d['modo_persona'] ?? 'nueva');
    $conUsuario = bandera($d['con_usuario'] ?? false);
    $idExistente = null;
    $persona     = null;

    if ($modo === 'existente') {
        $idExistente = enteroPositivo($d['id_persona'] ?? null, 'id_persona');
        if (!existePersona($pdo, $idExistente)) {
            throw new ErrorAdmin('La persona indicada no existe.', 404);
        }
        $tabla = $rol === 'paciente' ? 'pacientes' : 'empleados';
        if ((int) escalar($pdo, "SELECT COUNT(*) FROM $tabla WHERE id_persona = :id", [':id' => $idExistente]) > 0) {
            throw new ErrorAdmin("Esa persona ya está registrada como $rol.", 409);
        }
    } elseif ($modo === 'nueva') {
        $persona = datosPersona($d);
        ValidadorPersonas::persona($persona);
    } else {
        throw new ErrorAdmin('Modo de persona no válido.');
    }

    if ($rol === 'paciente') {
        ValidadorPersonas::paciente($d);
    } else {
        ValidadorPersonas::empleado($d);
        if (esCargoAdmin($d['cargo'] ?? '')) {
            throw new ErrorAdmin('Solo puede existir un administrador en el sistema.', 409);
        }
    }

    $user = null;
    $password = null;
    $generada = false;
    if ($conUsuario) {
        $user     = trim((string) ($d['user'] ?? ''));
        $password = (string) ($d['password'] ?? '');
        if ($password === '') {
            $password = passwordAleatoria();
            $generada = true;
        }
        ValidadorPersonas::credenciales(['user' => $user, 'password' => $password]);
        if (usuarioExiste($pdo, $user)) {
            throw new ErrorAdmin('Ese usuario ya está en uso.', 409);
        }
        if ($idExistente !== null && personaTieneUsuario($pdo, $idExistente)) {
            throw new ErrorAdmin('Esa persona ya tiene usuario. Usa «Restablecer» en la lista de personas.', 409);
        }
    }

    $pdo->beginTransaction();
    $id = $idExistente ?? insertarPersona($pdo, $persona);

    if ($rol === 'paciente') {
        BaseDatosFactory::paciente($pdo)->insertar(new paciente(
            $id, trim((string) $d['num_seguro']), textoONull($d, 'grupo_sanguineo'), textoONull($d, 'alergias')
        ));
    } else {
        BaseDatosFactory::empleado($pdo)->insertar(new empleado(
            $id, trim((string) $d['cargo']), textoONull($d, 'especializacion'), (float) $d['salario']
        ));
    }
    if ($conUsuario) {
        BaseDatosFactory::usuario($pdo)->crear($user, $password, $id);
    }
    $pdo->commit();

    return ['id' => $id, 'usuario' => $user, 'password_generada' => $generada ? $password : null];
}

// ---------------------------------------------------------------------------
// Entrada
// ---------------------------------------------------------------------------
$db  = BaseDatosFactory::conexion();
$pdo = $db->getConexion();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $db->responder(405, ['ok' => false, 'error' => 'Método no permitido. Usa POST.']);
}
$d = $db->leerJSON();
if (!$d) {
    $db->responder(400, ['ok' => false, 'error' => 'JSON inválido o vacío.']);
}
$accion = (string) ($d['accion'] ?? '');

try {
    switch ($accion) {

        case 'listar_personas':
            $filas = $pdo->query(
                "SELECT per.id, per.nombres, per.primer_apellido, per.segundo_apellido, per.fecha_nacimiento,
                        (SELECT COUNT(*) FROM pacientes pa WHERE pa.id_persona = per.id) AS es_paciente,
                        (SELECT e.cargo FROM empleados e WHERE e.id_persona = per.id) AS cargo,
                        (SELECT COUNT(*) FROM usuarios us WHERE us.iddocpac = per.id) AS n_usuarios
                 FROM personas per
                 ORDER BY per.id DESC
                 LIMIT 500"
            )->fetchAll(PDO::FETCH_ASSOC);

            $personas = array_map(fn($f) => [
                'id'               => (int) $f['id'],
                'nombre_completo'  => trim(implode(' ', array_filter(
                    [$f['nombres'], $f['primer_apellido'], $f['segundo_apellido']],
                    fn($x) => $x !== null && $x !== ''
                ))),
                'fecha_nacimiento' => $f['fecha_nacimiento'],
                'es_paciente'      => (int) $f['es_paciente'] > 0,
                'cargo'            => $f['cargo'],
                'es_admin'         => esCargoAdmin($f['cargo']),
                'tiene_usuario'    => (int) $f['n_usuarios'] > 0,
            ], $filas);

            $db->responder(200, ['ok' => true, 'personas' => $personas]);

        case 'crear_persona':
            $p = datosPersona($d);
            ValidadorPersonas::persona($p);
            $id = insertarPersona($pdo, $p);
            $db->responder(201, ['ok' => true, 'mensaje' => "Persona #$id agregada.", 'id' => $id]);

        case 'crear_paciente':
        case 'crear_empleado':
            $rol = $accion === 'crear_paciente' ? 'paciente' : 'empleado';
            $r   = altaCuenta($pdo, $d, $rol);
            $etq = $rol === 'paciente' ? 'Paciente' : 'Empleado';
            $db->responder(201, [
                'ok'      => true,
                'mensaje' => "$etq #{$r['id']} registrado " . ($r['usuario'] !== null ? 'con' : 'sin') . ' usuario de acceso.',
            ] + $r);

        case 'crear_acceso':
            $id = enteroPositivo($d['id_persona'] ?? null, 'id_persona');
            if (!existePersona($pdo, $id)) {
                throw new ErrorAdmin('La persona indicada no existe.', 404);
            }
            if (personaTieneUsuario($pdo, $id)) {
                throw new ErrorAdmin('Esa persona ya tiene usuario. Usa «Restablecer».', 409);
            }
            $user = trim((string) ($d['user'] ?? ''));
            $pass = passwordAleatoria();
            ValidadorPersonas::credenciales(['user' => $user, 'password' => $pass]);
            if (usuarioExiste($pdo, $user)) {
                throw new ErrorAdmin('Ese usuario ya está en uso.', 409);
            }
            BaseDatosFactory::usuario($pdo)->crear($user, $pass, $id);
            $db->responder(201, [
                'ok' => true, 'mensaje' => 'Acceso creado.', 'usuario' => $user, 'password_generada' => $pass,
            ]);

        case 'restablecer_usuario':
            $id        = enteroPositivo($d['id_persona'] ?? null, 'id_persona');
            $borrarPin = bandera($d['borrar_pin'] ?? false);
            if (!personaTieneUsuario($pdo, $id)) {
                throw new ErrorAdmin('Esa persona no tiene usuario. Usa «Crear acceso».', 404);
            }
            $nueva = passwordAleatoria();

            $pdo->beginTransaction();
            // sha1 en PHP (40 hex): los triggers de usuarios no lo vuelven a hashear
            $pdo->prepare('UPDATE usuarios SET password = :p' . ($borrarPin ? ', pin = NULL' : '') . ' WHERE iddocpac = :id')
                ->execute([':p' => sha1($nueva), ':id' => $id]);
            // Quita bloqueos por intentos fallidos de esa persona
            $pdo->prepare('DELETE FROM intentos_seguridad WHERE clave IN (:a, :b)')
                ->execute([':a' => "c{$id}:pw", ':b' => "c{$id}:pin"]);
            $pdo->commit();

            $db->responder(200, [
                'ok' => true, 'mensaje' => 'Contraseña restablecida.', 'password_generada' => $nueva,
            ]);

        case 'listar_tabla':
            $t   = tablaValida($d['tabla'] ?? '');
            $pk  = TABLAS[$t];
            $por = 50;
            $pag = max(1, (int) ($d['pagina'] ?? 1));
            $off = ($pag - 1) * $por;

            $total  = (int) $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
            $filas  = $pdo->query("SELECT * FROM $t ORDER BY $pk DESC LIMIT $por OFFSET $off")->fetchAll(PDO::FETCH_ASSOC);
            $admins = idsAdmin($pdo);

            $columnas = [];
            $salida   = [];
            foreach ($filas as $f) {
                $f = array_change_key_case($f, CASE_LOWER);   // MySQL devuelve idDocPac; Postgres iddocpac
                if (!$columnas) {
                    $columnas = array_keys($f);
                }
                foreach (['password', 'pin'] as $secreto) {
                    if (isset($f[$secreto]) && $f[$secreto] !== '') {
                        $f[$secreto] = '••••••';
                    }
                }
                $f['_protegida'] = filaProtegida($t, $f, $admins);
                $salida[] = $f;
            }
            $db->responder(200, [
                'ok' => true, 'pk' => $pk, 'columnas' => $columnas, 'filas' => $salida,
                'total' => $total, 'pagina' => $pag, 'por_pagina' => $por,
            ]);

        case 'eliminar_fila':
            $t  = tablaValida($d['tabla'] ?? '');
            $pk = TABLAS[$t];

            if ($pk === 'clave') {
                $id = trim((string) ($d['id'] ?? ''));
                if ($id === '' || strlen($id) > 64) {
                    throw new ErrorAdmin('Clave no válida.');
                }
                $tipo = PDO::PARAM_STR;
            } else {
                $id   = enteroPositivo($d['id'] ?? null, 'id');
                $tipo = PDO::PARAM_INT;
            }

            $fila = $t === 'usuarios'
                ? ['iddocpac' => escalar($pdo, 'SELECT iddocpac FROM usuarios WHERE id = :id', [':id' => $id])]
                : [$pk => $id];
            if (filaProtegida($t, $fila, idsAdmin($pdo))) {
                throw new ErrorAdmin('Esa fila pertenece al administrador único y no se puede eliminar.', 403);
            }

            $s = $pdo->prepare("DELETE FROM $t WHERE $pk = :id");
            $s->bindValue(':id', $id, $tipo);
            $s->execute();
            if ($s->rowCount() === 0) {
                throw new ErrorAdmin('No se encontró esa fila.', 404);
            }
            $db->responder(200, ['ok' => true, 'mensaje' => "Fila $id eliminada de «$t»."]);

        default:
            $db->responder(400, ['ok' => false, 'error' => 'Acción no válida.']);
    }

} catch (ErrorAdmin $e) {
    revertir($pdo);
    $db->responder($e->http, ['ok' => false, 'error' => $e->getMessage()]);
} catch (InvalidArgumentException $e) {
    revertir($pdo);
    $db->responder(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (PDOException $e) {
    revertir($pdo);
    error_log('[admin] ' . $e->getMessage());
    $tipo   = BaseDatosFactory::tipoError($e);
    $estado = (string) ($e->errorInfo[0] ?? '');

    if ($tipo === 'duplicado') {
        $db->responder(409, ['ok' => false, 'error' => 'Registro duplicado (usuario, número de seguro o administrador único).']);
    }
    if ($tipo === 'fk' || in_array($estado, ['23000', '23503'], true)) {
        $db->responder(409, ['ok' => false, 'error' => 'Hay filas que dependen de este registro (por ejemplo, citas de un médico) o el registro referenciado no existe. Elimina primero las dependientes.']);
    }
    if ($tipo === 'regla') {
        $db->responder(404, ['ok' => false, 'error' => BaseDatosFactory::mensajeError($e)]);
    }
    $db->responder(500, ['ok' => false, 'error' => 'Error de base de datos.']);
} catch (Throwable $e) {
    revertir($pdo);
    error_log('[admin] ' . $e->getMessage());
    $db->responder(500, ['ok' => false, 'error' => 'Error interno.']);
}