<?php
// pages/registro.php
// Registro de paciente en 4 pasos:
//   1) Identidad  -> busca coincidencias en `personas`
//   2) Datos      -> género, dirección, nº de seguro, grupo sanguíneo, alergias
//   3) Acceso     -> usuario/correo + contraseña (con confirmación)
//   4) NIP        -> NIP (con confirmación)
// Al terminar crea el paciente, su usuario y su NIP, emite el JWT y redirige al dashboard.

require_once __DIR__ . '/../php/auth/autenticacion.php';
require_once __DIR__ . '/../php/baseDatos/BaseDatosFactory.php';
require_once __DIR__ . '/../php/validaciones/validacionesPersona.php';

// Si ya hay sesión válida, no tiene sentido registrarse otra vez
if ($_SERVER['REQUEST_METHOD'] === 'GET' && usuarioActual()) {
    header('Location: dashboard');
    exit;
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Limpia y ordena lo que llega del formulario. */
function normalizarRegistro(array $d): array
{
    $t = function (string $k) use ($d): string {
        return trim((string) ($d[$k] ?? ''));
    };
    $segundo = $t('segundo_apellido');

    return [
        'nombres'          => $t('nombres'),
        'primer_apellido'  => $t('primer_apellido'),
        'segundo_apellido' => $segundo !== '' ? $segundo : null,
        'fecha_nacimiento' => $t('fecha_nacimiento'),
        'genero'           => $t('genero'),
        'direccion'        => $t('direccion'),
        'sin_seguro'       => !empty($d['sin_seguro']),
        'num_seguro'       => $t('num_seguro'),
        'grupo_sanguineo'  => $t('grupo_sanguineo'),
        'alergias'         => $t('alergias'),
        'user'             => $t('user'),
        'password'         => (string) ($d['password'] ?? ''),
        'password2'        => (string) ($d['password2'] ?? ''),
        'pin'              => (string) ($d['pin'] ?? ''),
        'pin2'             => (string) ($d['pin2'] ?? ''),
    ];
}

/** Ejecuta una validación; si falla responde 422 indicando a qué paso volver. */
function validarPaso(ConexionInterface $db, int $paso, callable $fn): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        $db->responder(422, ['ok' => false, 'error' => $e->getMessage(), 'paso' => $paso]);
    }
}

/**
 * Busca en `personas` por nombres + apellidos + fecha de nacimiento (sin distinguir mayúsculas).
 * Devuelve:
 *   nuevo      -> no hay coincidencia: se creará la persona
 *   existente  -> hay una persona sin expediente de paciente ni usuario: se vincula
 *   bloqueado  -> la coincidencia ya es paciente o ya tiene usuario: no se puede registrar aquí
 */
function resolverPersona(PDO $pdo, array $x): array
{
    $sql = "SELECT per.id,
                   (SELECT COUNT(*) FROM pacientes pa WHERE pa.id_persona = per.id) AS es_paciente,
                   (SELECT COUNT(*) FROM usuarios u WHERE u.iddocpac = per.id) AS tiene_usuario
            FROM personas per
            WHERE LOWER(per.nombres) = LOWER(:n)
              AND LOWER(per.primer_apellido) = LOWER(:a1)
              AND per.fecha_nacimiento = :f";
    $params = [
        ':n'  => $x['nombres'],
        ':a1' => $x['primer_apellido'],
        ':f'  => $x['fecha_nacimiento'],
    ];

    if ($x['segundo_apellido'] === null) {
        $sql .= " AND (per.segundo_apellido IS NULL OR per.segundo_apellido = '')";
    } else {
        $sql .= " AND LOWER(per.segundo_apellido) = LOWER(:a2)";
        $params[':a2'] = $x['segundo_apellido'];
    }
    $sql .= " ORDER BY per.id";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$filas) {
        return ['estado' => 'nuevo', 'id' => null];
    }
    foreach ($filas as $f) {
        if ((int) $f['es_paciente'] === 0 && (int) $f['tiene_usuario'] === 0) {
            return ['estado' => 'existente', 'id' => (int) $f['id']];
        }
    }
    return ['estado' => 'bloqueado', 'id' => null];
}

function usuarioExiste(PDO $pdo, string $user): bool
{
    $col = BaseDatosFactory::esSupabase() ? '"user"' : '`user`';
    $s = $pdo->prepare("SELECT 1 FROM usuarios WHERE {$col} = :u LIMIT 1");
    $s->execute([':u' => sha1(trim($user))]);
    return (bool) $s->fetchColumn();
}

function seguroExiste(PDO $pdo, string $numSeguro): bool
{
    $s = $pdo->prepare("SELECT 1 FROM pacientes WHERE num_seguro = :n LIMIT 1");
    $s->execute([':n' => $numSeguro]);
    return (bool) $s->fetchColumn();
}

/**
 * Genera un número de seguro interno de 9 dígitos que no exista aún.
 * Lleva el prefijo 000 para distinguirlo de los números de seguro reales.
 */
function generarNumSeguro(PDO $pdo): string
{
    for ($i = 0; $i < 20; $i++) {
        $n = '000' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        if (!seguroExiste($pdo, $n)) {
            return $n;
        }
    }
    throw new RuntimeException('No se pudo generar un número de seguro único.');
}

/**
 * Valida los pasos 1..$hasta en orden. Si algo falla, responde y termina.
 * Devuelve el resultado de la búsqueda de persona. $x se pasa por referencia
 * porque, si el paciente no tiene seguro, se completa num_seguro con uno generado.
 */
function validarHasta(ConexionInterface $db, PDO $pdo, array &$x, int $hasta): array
{
    // ---- Paso 1: identidad -------------------------------------------------
    validarPaso($db, 1, function () use ($x) {
        ValidadorPersonas::persona([
            'nombres'          => $x['nombres'],
            'primer_apellido'  => $x['primer_apellido'],
            'segundo_apellido' => $x['segundo_apellido'],
            'fecha_nacimiento' => $x['fecha_nacimiento'],
            'genero'           => '',
            'direccion'        => '',
        ]);
    });

    $m = resolverPersona($pdo, $x);
    if ($m['estado'] === 'bloqueado') {
        $db->responder(409, [
            'ok'    => false,
            'paso'  => 1,
            'error' => 'Ya existe un expediente de paciente con estos datos. Si ya tienes cuenta, inicia sesión; '
                     . 'si no, acude a la clínica para que el personal te asigne tu acceso.',
        ]);
    }
    if ($hasta < 2) {
        return $m;
    }

    // ---- Paso 2: datos faltantes ------------------------------------------
    if ($x['sin_seguro']) {
        $x['num_seguro'] = generarNumSeguro($pdo);
    }
    validarPaso($db, 2, function () use ($x) {
        if ($x['genero'] === '') {
            throw new InvalidArgumentException('Selecciona tu género.');
        }
        if ($x['direccion'] === '') {
            throw new InvalidArgumentException('La dirección es obligatoria.');
        }
        if (!preg_match('/^\d{9}$/', $x['num_seguro'])) {
            throw new InvalidArgumentException('El número de seguro debe tener exactamente 9 dígitos.');
        }
        ValidadorPersonas::persona($x);   // ya validó identidad; aquí fallaría genero/direccion
        ValidadorPersonas::paciente($x);  // num_seguro, grupo_sanguineo, alergias
    });
    if (!$x['sin_seguro'] && seguroExiste($pdo, $x['num_seguro'])) {
        $db->responder(409, ['ok' => false, 'paso' => 2, 'error' => 'Ese número de seguro ya está registrado.']);
    }
    if ($hasta < 3) {
        return $m;
    }

    // ---- Paso 3: usuario y contraseña -------------------------------------
    validarPaso($db, 3, function () use ($x) {
        ValidadorPersonas::credenciales(['user' => $x['user'], 'password' => $x['password']]);
        if ($x['password'] !== $x['password2']) {
            throw new InvalidArgumentException('Las contraseñas no coinciden.');
        }
    });
    if (usuarioExiste($pdo, $x['user'])) {
        $db->responder(409, ['ok' => false, 'paso' => 3, 'error' => 'Ese usuario o correo ya está en uso.']);
    }
    if ($hasta < 4) {
        return $m;
    }

    // ---- Paso 4: NIP -------------------------------------------------------
    validarPaso($db, 4, function () use ($x) {
        if (!preg_match('/^\d{4,6}$/', $x['pin'])) {
            throw new InvalidArgumentException('El NIP debe tener de 4 a 6 dígitos.');
        }
        if ($x['pin'] !== $x['pin2']) {
            throw new InvalidArgumentException('Los NIP no coinciden.');
        }
    });
    return $m;
}

// ---------------------------------------------------------------------------
// POST JSON (fetch desde esta misma página)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    try {
        $db  = BaseDatosFactory::conexion();   // también carga los modelos
        $pdo = $db->getConexion();
    } catch (Throwable $e) {
        error_log('[registro] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'No se pudo conectar a la base de datos.']);
        exit;
    }

    $d = $db->leerJSON();
    if (!$d) {
        $db->responder(400, ['ok' => false, 'error' => 'Datos JSON inválidos o vacíos.']);
    }

    $accion = (string) ($d['accion'] ?? '');
    $x      = normalizarRegistro($d);

    // Validación por paso (1 a 3): el cliente avanza solo si el servidor la acepta
    if ($accion === 'paso') {
        $n = (int) ($d['paso'] ?? 0);
        if ($n < 1 || $n > 3) {
            $db->responder(400, ['ok' => false, 'error' => 'Paso no válido.']);
        }
        try {
            $m = validarHasta($db, $pdo, $x, $n);
        } catch (Throwable $e) {
            error_log('[registro] ' . $e->getMessage());
            $db->responder(500, ['ok' => false, 'error' => 'No se pudo validar los datos.']);
        }
        $db->responder(200, ['ok' => true, 'estado' => $m['estado']]);
    }

    // Registro final
    if ($accion === 'registrar') {
        try {
            $m = validarHasta($db, $pdo, $x, 4);

            $pdo->beginTransaction();

            // 1. Persona: se vincula la existente o se crea una nueva
            $personas = BaseDatosFactory::persona($pdo);
            if ($m['estado'] === 'existente') {
                $idPersona = (int) $m['id'];
                $persona   = $personas->obtenerPorId($idPersona);
                if (!$persona) {
                    throw new RuntimeException('La persona ya no existe.');
                }
                // Solo se completan los datos vacíos; nunca se sobrescribe lo que ya había
                $cambio = false;
                if (trim((string) $persona->getGenero()) === '') {
                    $persona->setGenero($x['genero']);
                    $cambio = true;
                }
                if (trim((string) $persona->getCURP()) === '') {   // getCURP/setCURP = dirección
                    $persona->setCURP($x['direccion']);
                    $cambio = true;
                }
                if ($cambio) {
                    $personas->actualizar($persona, $idPersona);
                }
            } else {
                $idPersona = $personas->insertarRetornandoId(new persona(
                    $x['nombres'],
                    $x['primer_apellido'],
                    $x['segundo_apellido'],
                    $x['fecha_nacimiento'],
                    $x['genero'],
                    $x['direccion']
                ));
                if ($idPersona === null) {
                    throw new RuntimeException('No se pudo crear la persona.');
                }
            }

            // 2. Paciente
            BaseDatosFactory::paciente($pdo)->insertar(new paciente(
                $idPersona,
                $x['num_seguro'],
                $x['grupo_sanguineo'] !== '' ? $x['grupo_sanguineo'] : null,
                $x['alergias'] !== '' ? $x['alergias'] : null
            ));

            // 3. Usuario (user y password con sha1 calculado en PHP, igual en MySQL y Supabase)
            BaseDatosFactory::usuario($pdo)->crear($x['user'], $x['password'], $idPersona);

            // 4. NIP (primer NIP: no hay NIP anterior)
            if (!BaseDatosFactory::confUser($pdo)->actualizarPin($idPersona, $x['password'], '', $x['pin'])) {
                throw new RuntimeException('No se pudo guardar el NIP.');
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[registro] ' . $e->getMessage());
            if ($e instanceof ConfUserBloqueadoException) {
                $db->responder(429, ['ok' => false, 'error' => 'Demasiados intentos. Intenta más tarde.']);
            }
            if ($e instanceof PDOException && BaseDatosFactory::tipoError($e) === 'duplicado') {
                $db->responder(409, [
                    'ok' => false, 'paso' => 3,
                    'error' => 'Ya existe una cuenta o expediente con esos datos (usuario, número de seguro o paciente).',
                ]);
            }
            $db->responder(500, ['ok' => false, 'error' => 'No se pudo completar el registro.']);
        }

        // Autenticación inmediata: mismos claims que login.php para pacientes
        $nombreCompleto = trim($x['nombres'] . ' ' . $x['primer_apellido'] . ' ' . ($x['segundo_apellido'] ?? ''));
        emitirToken([
            'tipo'            => 'paciente',
            'id_persona'      => $idPersona,
            'paciente_id'     => $idPersona,
            'nombre_completo' => $nombreCompleto,
            'num_seguro'      => $x['num_seguro'],
        ]);

        $db->responder(201, ['ok' => true, 'mensaje' => 'Cuenta creada.', 'redirect' => 'dashboard']);
    }

    $db->responder(400, ['ok' => false, 'error' => 'Acción no válida.']);
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Registro de paciente | Clínica Bienestar</title>
  <!-- Tema claro fijo: esta página no carga tema.js ni tema.css -->
  <meta name="color-scheme" content="light">
  <link rel="stylesheet" href="css/styles.css">
  <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js"></script>
  <script src="JS/popperValidacion.js"></script>
  <style>
    :root { color-scheme: light; }
    .steps { display: grid; grid-template-columns: repeat(4, 1fr); gap: .4rem; margin: 1.2rem 0 .6rem; font-size: .8rem; text-align: center; color: var(--m); }
    .steps span { border-top: 3px solid var(--l); padding-top: .35rem; }
    .steps span.ok { border-color: var(--p); }
    .steps span.on { border-color: var(--p); color: var(--p); font-weight: 600; }
    .sec { display: none; }
    .sec.on { display: block; }
    .aviso { font-size: .88rem; color: var(--m); background: var(--bg); border: 1px solid var(--l); border-radius: 8px; padding: .6rem .8rem; margin-top: 1rem; }
    .msg { font-size: .92rem; margin-top: 1rem; display: none; }
    .msg.ok { color: #15803d; display: block; }
    .msg.err { color: #d93025; display: block; }
    .nav { display: flex; gap: .6rem; }
    .nav .btn { flex: 1; }
    .chk { display: flex; gap: .5rem; font-weight: 400; align-items: center; margin-top: .6rem; }
    .chk input { width: auto; }
  </style>
  <link rel="icon" type="image/png" href="images/icon.png">
</head>

<body>
  <main class="auth">
    <div class="card w">
      <a class="logo" href="index.html">Clínica <span>Bienestar</span></a>
      <h1>Crear cuenta de paciente</h1>
      <p class="s">Regístrate para agendar citas y consultar tu información.</p>

      <div class="steps" aria-label="Progreso del registro">
        <span class="on">Identidad</span>
        <span>Tus datos</span>
        <span>Acceso</span>
        <span>NIP</span>
      </div>

      <p id="aviso" class="aviso" style="display:none" role="status"></p>
      <p id="msg" class="msg" role="status"></p>

      <!-- ============ Paso 1: identidad ============ -->
      <form id="f1" class="sec on" novalidate>
        <div class="row">
          <div>
            <label for="n">Nombre(s)</label>
            <input id="n" autocomplete="given-name" minlength="2" maxlength="100" required>
          </div>
          <div>
            <label for="a1">Primer apellido</label>
            <input id="a1" autocomplete="family-name" minlength="2" maxlength="100" required>
          </div>
          <div>
            <label for="a2">Segundo apellido (si tienes)</label>
            <input id="a2" autocomplete="off" maxlength="100">
          </div>
          <div>
            <label for="fn">Fecha de nacimiento</label>
            <input id="fn" type="date" autocomplete="bday" required>
          </div>
        </div>
        <button class="btn" type="submit">Continuar</button>
      </form>

      <!-- ============ Paso 2: datos faltantes ============ -->
      <form id="f2" class="sec" novalidate>
        <div class="row">
          <div>
            <label for="g">Género</label>
            <select id="g" required>
              <option value="">Selecciona una opción</option>
              <option value="M">Masculino</option>
              <option value="F">Femenino</option>
              <option value="Otro">Otro</option>
            </select>
          </div>
          <div>
            <label for="gs">Grupo sanguíneo</label>
            <select id="gs">
              <option value="">No lo sé</option>
              <option>O+</option><option>O-</option>
              <option>A+</option><option>A-</option>
              <option>B+</option><option>B-</option>
              <option>AB+</option><option>AB-</option>
            </select>
          </div>
        </div>

        <label for="d">Dirección</label>
        <input id="d" autocomplete="street-address" maxlength="255" required>

        <label for="ns">Número de seguro</label>
        <input id="ns" inputmode="numeric" autocomplete="off" maxlength="9" pattern="\d{9}"
          title="El número de seguro debe tener exactamente 9 dígitos." required>
        <p class="hint">9 dígitos, solo números.</p>
        <label class="chk"><input id="ss" type="checkbox"> No tengo número de seguro (generar uno)</label>
        <p class="hint">Si no tienes, te asignaremos uno nosotros.</p>

        <label for="al">Alergias (opcional)</label>
        <input id="al" maxlength="500" placeholder="Ej. Penicilina">

        <div class="nav">
          <button class="btn o" type="button" data-atras>Atrás</button>
          <button class="btn" type="submit">Continuar</button>
        </div>
      </form>

      <!-- ============ Paso 3: usuario y contraseña ============ -->
      <form id="f3" class="sec" novalidate>
        <label for="u">Correo electrónico o nombre de usuario</label>
        <input id="u" autocomplete="username" minlength="3" maxlength="100" required>

        <div class="row">
          <div>
            <label for="p1">Contraseña</label>
            <input id="p1" type="password" autocomplete="new-password" minlength="8" maxlength="100" required>
            <p class="hint">Mínimo 8 caracteres.</p>
          </div>
          <div>
            <label for="p2">Repetir contraseña</label>
            <input id="p2" type="password" autocomplete="new-password" required>
          </div>
        </div>

        <div class="nav">
          <button class="btn o" type="button" data-atras>Atrás</button>
          <button class="btn" type="submit">Continuar</button>
        </div>
      </form>

      <!-- ============ Paso 4: NIP ============ -->
      <form id="f4" class="sec" novalidate>
        <p class="aviso" style="margin-top:0">El NIP te permitirá restablecer tu contraseña si la olvidas. Guárdalo en un lugar seguro.</p>

        <div class="row">
          <div>
            <label for="pin">NIP</label>
            <input id="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="off"
              title="El NIP debe tener de 4 a 6 dígitos." required>
            <p class="hint">De 4 a 6 dígitos.</p>
          </div>
          <div>
            <label for="pin2">Confirmar NIP</label>
            <input id="pin2" type="password" inputmode="numeric" maxlength="6" autocomplete="off" required>
          </div>
        </div>

        <label class="chk"><input id="priv" type="checkbox" required> Acepto el aviso de privacidad y el tratamiento de mis datos de salud.</label>

        <div class="nav">
          <button class="btn o" type="button" data-atras>Atrás</button>
          <button class="btn" type="submit">Crear cuenta y entrar</button>
        </div>
      </form>

      <p class="foot">
        ¿Ya tienes cuenta? <a href="login">Inicia sesión</a><br>
        <a href="index.html">← Volver al inicio</a>
      </p>
    </div>
  </main>

  <script>
    const $ = id => document.getElementById(id);
    const v = id => $(id).value.trim();
    const formularios = ['f1', 'f2', 'f3', 'f4'];
    let actual = 1;

    function hoyLocal() {
      const t = new Date();
      return `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, '0')}-${String(t.getDate()).padStart(2, '0')}`;
    }
    $('fn').max = hoyLocal();

    function mostrar(texto, ok) {
      const m = $('msg');
      m.textContent = texto || '';
      m.className = 'msg' + (texto ? (ok ? ' ok' : ' err') : '');
    }

    function aviso(texto) {
      const a = $('aviso');
      a.textContent = texto || '';
      a.style.display = texto ? 'block' : 'none';
    }

    function ir(n) {
      actual = n;
      formularios.forEach((id, i) => $(id).classList.toggle('on', i + 1 === n));
      document.querySelectorAll('.steps span').forEach((s, i) => {
        s.classList.toggle('on', i + 1 === n);
        s.classList.toggle('ok', i + 1 < n);
      });
      Validacion.limpiarTodos();
    }

    function recolectar() {
      return {
        nombres: v('n'),
        primer_apellido: v('a1'),
        segundo_apellido: v('a2'),
        fecha_nacimiento: $('fn').value,
        genero: $('g').value,
        grupo_sanguineo: $('gs').value,
        direccion: v('d'),
        sin_seguro: $('ss').checked,
        num_seguro: v('ns'),
        alergias: v('al'),
        user: v('u'),
        password: $('p1').value,
        password2: $('p2').value,
        pin: $('pin').value,
        pin2: $('pin2').value
      };
    }

    async function enviar(payload) {
      let res, data;
      try {
        res = await fetch(window.location.pathname, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
      } catch (_) {
        return { ok: false, data: { error: 'Error de conexión con el servidor.' } };
      }
      try { data = await res.json(); } catch (_) { data = { error: 'Respuesta no válida del servidor.' }; }
      return { ok: res.ok && !data.error && data.ok !== false, data };
    }

    // Valida el paso en el servidor y avanza solo si lo acepta
    async function avanzar(n, form) {
      const boton = form.querySelector('button[type=submit]');
      boton.disabled = true;
      mostrar('');
      const { ok, data } = await enviar({ accion: 'paso', paso: n, ...recolectar() });
      boton.disabled = false;

      if (!ok) {
        mostrar(data.error || 'No se pudo validar la información.', false);
        if (data.paso && data.paso !== actual) ir(data.paso);
        return;
      }
      if (n === 1) {
        aviso(data.estado === 'existente'
          ? 'Encontramos un registro tuyo en la clínica. Lo vincularemos a tu cuenta; completa los datos que faltan.'
          : 'No encontramos un registro previo. Crearemos tu expediente con estos datos.');
      }
      ir(n + 1);
    }

    // ---- Reglas de validación (Popper) -------------------------------------
    Validacion.activar($('f1'), {
      reglas: { fn: x => x > hoyLocal() ? 'La fecha no puede ser futura.' : null }
    });
    Validacion.activar($('f2'));
    Validacion.activar($('f3'), {
      reglas: { p2: x => x !== $('p1').value ? 'Las contraseñas no coinciden.' : null }
    });
    Validacion.activar($('f4'), {
      reglas: { pin2: x => x !== $('pin').value ? 'Los NIP no coinciden.' : null }
    });

    // ---- Interacciones ------------------------------------------------------
    $('ss').onchange = () => {
      const sin = $('ss').checked;
      $('ns').disabled = sin;
      $('ns').required = !sin;
      if (sin) $('ns').value = '';
      Validacion.limpiarError($('ns'));
    };

    $('ns').addEventListener('input', () => { $('ns').value = $('ns').value.replace(/\D/g, '').slice(0, 9); });

    document.querySelectorAll('[data-atras]').forEach(b => b.onclick = () => { mostrar(''); ir(actual - 1); });

    $('f1').addEventListener('submit', e => { e.preventDefault(); avanzar(1, e.target); });
    $('f2').addEventListener('submit', e => { e.preventDefault(); avanzar(2, e.target); });
    $('f3').addEventListener('submit', e => { e.preventDefault(); avanzar(3, e.target); });

    $('f4').addEventListener('submit', async e => {
      e.preventDefault();
      const boton = e.target.querySelector('button[type=submit]');
      boton.disabled = true;
      mostrar('');

      const { ok, data } = await enviar({ accion: 'registrar', ...recolectar() });
      if (ok) {
        mostrar('Cuenta creada. Entrando a tu panel…', true);
        window.location.href = data.redirect || 'dashboard';
        return;
      }
      boton.disabled = false;
      mostrar(data.error || 'No se pudo completar el registro.', false);
      if (data.paso && data.paso !== actual) ir(data.paso);
    });
  </script>
</body>

</html>