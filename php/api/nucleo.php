<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/autenticacion.php';
require_once __DIR__ . '/../baseDatos/BaseDatosFactory.php';
require_once __DIR__ . '/../validacionesCita.php';
require_once __DIR__ . '/../validaciones/validacionesPersona.php';

ValidadorCitas::$lanzarExcepcion = true;   // los validadores lanzan excepción en vez de hacer exit
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

class ErrorApi extends RuntimeException
{
    public function __construct(string $mensaje, public int $http = 422)
    {
        parent::__construct($mensaje);
    }
}

// ---------------------------------------------------------------------------
// Respuestas
// ---------------------------------------------------------------------------
function salida(int $codigo, array $datos): never
{
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function exito(mixed $data = null, int $codigo = 200, ?string $mensaje = null): never
{
    $r = ['ok' => true];
    if ($mensaje !== null) {
        $r['mensaje'] = $mensaje;
    }
    if ($data !== null) {
        $r['data'] = $data;
    }
    salida($codigo, $r);
}

function fallo(int $codigo, string $mensaje): never
{
    salida($codigo, ['ok' => false, 'error' => $mensaje]);
}

function permitir(string $metodo, array $validos): void
{
    if (!in_array($metodo, $validos, true)) {
        header('Allow: ' . implode(', ', $validos));
        fallo(405, 'Método no permitido. Usa ' . implode(', ', $validos) . '.');
    }
}

function cuerpo(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        throw new ErrorApi('El cuerpo debe ser un JSON válido.', 400);
    }
    return $d;
}

// ---------------------------------------------------------------------------
// Utilidades
// ---------------------------------------------------------------------------
function esAdminCargo(?string $cargo): bool
{
    return mb_strtolower(trim((string) $cargo), 'UTF-8') === 'administrador';
}

function txt(mixed $v): ?string
{
    return $v === null ? null : trim((string) $v);
}

function nulo(mixed $v): ?string
{
    $t = txt($v);
    return ($t === null || $t === '') ? null : $t;
}

function idRuta(?string $s): int
{
    if ($s === null || !ctype_digit($s) || (int) $s < 1) {
        throw new ErrorApi('Identificador no válido.', 400);
    }
    return (int) $s;
}

function entero(mixed $v, string $campo): int
{
    return ValidadorCitas::validarEnteroPositivo($v, $campo);
}

function fechaYmd(string $f): string
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $f);
    if (!$dt || $dt->format('Y-m-d') !== $f) {
        throw new ErrorApi('La fecha debe tener formato YYYY-MM-DD.', 400);
    }
    return $f;
}

function paginacion(): array
{
    $lim = min(100, max(1, (int) ($_GET['limite'] ?? 50)));
    $pag = max(1, (int) ($_GET['pagina'] ?? 1));
    return [$lim, $pag, ($pag - 1) * $lim];
}

// ---------------------------------------------------------------------------
// Autenticación de la API (solo tokens emitidos por /api/auth/login)
// ---------------------------------------------------------------------------
function apiUsuario(): array
{
    $u = usuarioActual();   // lee el Bearer (o cookie) y valida firma/expiración
    if (!$u || ($u['origen'] ?? '') !== 'android') {
        fallo(401, 'No autenticado o token expirado.');
    }
    if (!in_array($u['tipo'] ?? '', ['paciente', 'personal'], true)) {
        fallo(403, 'No tienes permisos para esta acción.');
    }
    if ($u['tipo'] === 'personal' && esAdminCargo($u['cargo'] ?? '')) {
        fallo(403, 'El administrador no puede usar la aplicación móvil.');
    }
    return $u;
}

function soloPersonal(array $u): void
{
    if (($u['tipo'] ?? '') !== 'personal') {
        fallo(403, 'No tienes permisos para esta acción.');
    }
}

function emitirTokenApi(array $claims): array
{
    $ahora = time();
    $exp   = $ahora + JWT_TTL;
    $token = JWT::encode(array_merge($claims, [
        'origen' => 'android',
        'iat'    => $ahora,
        'exp'    => $exp,
    ]), JWT_SECRET);
    return [$token, $exp];
}

// ---------------------------------------------------------------------------
// CAPTCHA sin sesión: token firmado + un solo uso
// ---------------------------------------------------------------------------
function captchaNuevo(): array
{
    $caracteres = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $codigo = '';
    for ($i = 0; $i < 5; $i++) {
        $codigo .= $caracteres[random_int(0, strlen($caracteres) - 1)];
    }

    $jti = bin2hex(random_bytes(16));
    $exp = time() + 300;
    $token = JWT::encode([
        'cap' => 1,
        'jti' => $jti,
        'h'   => hash_hmac('sha256', $jti . '|' . $codigo, JWT_SECRET),
        'exp' => $exp,
    ], JWT_SECRET);

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="46" viewBox="0 0 160 46">';
    $svg .= '<rect width="100%" height="100%" rx="6" fill="#f1f5f9"/>';
    $ruido = ['#94a3b8', '#cbd5e1', '#64748b'];
    for ($i = 0; $i < 5; $i++) {
        $svg .= sprintf(
            '<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="1.2"/>',
            random_int(0, 160), random_int(0, 46), random_int(0, 160), random_int(0, 46),
            $ruido[array_rand($ruido)]
        );
    }
    $colores = ['#0f172a', '#1e3a8a', '#0f766e', '#334155'];
    for ($i = 0; $i < 5; $i++) {
        $x = 18 + $i * 27;
        $y = random_int(29, 35);
        $svg .= sprintf(
            '<text x="%d" y="%d" fill="%s" font-family="monospace" font-size="24" font-weight="bold" transform="rotate(%d %d %d)">%s</text>',
            $x, $y, $colores[array_rand($colores)], random_int(-18, 18), $x, $y, $codigo[$i]
        );
    }
    $svg .= '</svg>';

    return [
        'captcha_token' => $token,
        'imagen'        => 'data:image/svg+xml;base64,' . base64_encode($svg),
        'formato'       => 'svg',
        'expira_en'     => 300,
    ];
}

/** Valida y CONSUME el captcha (cada token sirve una sola vez, acierte o no). */
function captchaValido(PDO $pdo, string $token, string $codigo): bool
{
    try {
        $p = JWT::decode($token, JWT_SECRET);
    } catch (Exception $e) {
        return false;
    }
    if (empty($p['cap']) || empty($p['jti']) || empty($p['h'])) {
        return false;
    }

    // Limpia captchas ya vencidos (claves que empiezan con "k")
    $pdo->prepare('DELETE FROM intentos_seguridad WHERE clave LIKE :p AND bloqueado_hasta < :t')
        ->execute([':p' => 'k%', ':t' => date('Y-m-d H:i:s')]);

    try {
        $pdo->prepare('INSERT INTO intentos_seguridad (clave, intentos, bloqueado_hasta) VALUES (:k, 1, :h)')
            ->execute([':k' => 'k' . $p['jti'], ':h' => date('Y-m-d H:i:s', (int) $p['exp'])]);
    } catch (PDOException $e) {
        if (BaseDatosFactory::tipoError($e) === 'duplicado') {
            return false;   // token ya usado
        }
        throw $e;
    }

    $esperado = hash_hmac('sha256', $p['jti'] . '|' . strtoupper(trim($codigo)), JWT_SECRET);
    return hash_equals($esperado, (string) $p['h']);
}

// ---------------------------------------------------------------------------
// Límite de intentos de login (misma tabla que ConfUserDAO)
// ---------------------------------------------------------------------------
const LOGIN_MAX_INTENTOS = 5;
const LOGIN_BLOQUEO_MIN  = 15;

function claveLogin(string $user): string
{
    return 'a' . sha1(mb_strtolower(trim($user), 'UTF-8'));   // 41 chars
}

function loginBloqueado(PDO $pdo, string $clave): ?int
{
    $s = $pdo->prepare('SELECT bloqueado_hasta FROM intentos_seguridad WHERE clave = :k');
    $s->execute([':k' => $clave]);
    $f = $s->fetch(PDO::FETCH_ASSOC);
    if ($f && $f['bloqueado_hasta'] && ($t = strtotime((string) $f['bloqueado_hasta'])) > time()) {
        return (int) ceil(($t - time()) / 60);
    }
    return null;
}

function loginFallo(PDO $pdo, string $clave): void
{
    $s = $pdo->prepare('SELECT intentos FROM intentos_seguridad WHERE clave = :k');
    $s->execute([':k' => $clave]);
    $f = $s->fetch(PDO::FETCH_ASSOC);

    $n = $f ? (int) $f['intentos'] + 1 : 1;
    $hasta = null;
    if ($n >= LOGIN_MAX_INTENTOS) {
        $n = 0;
        $hasta = date('Y-m-d H:i:s', time() + LOGIN_BLOQUEO_MIN * 60);
    }
    $sql = $f
        ? 'UPDATE intentos_seguridad SET intentos = :n, bloqueado_hasta = :h WHERE clave = :k'
        : 'INSERT INTO intentos_seguridad (clave, intentos, bloqueado_hasta) VALUES (:k, :n, :h)';
    $pdo->prepare($sql)->execute([':k' => $clave, ':n' => $n, ':h' => $hasta]);
}

function loginLimpiar(PDO $pdo, string $clave): void
{
    $pdo->prepare('DELETE FROM intentos_seguridad WHERE clave = :k')->execute([':k' => $clave]);
}