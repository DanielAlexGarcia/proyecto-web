<?php
require_once __DIR__ . '/../php/auth/autenticacion.php';
$u = requerirSesionPagina('personal', 'login');

// Solo el administrador entra aquí; el resto del personal va a su panel
if (mb_strtolower(trim($u['cargo'] ?? ''), 'UTF-8') !== 'administrador') {
    header('Location: dashboard');
    exit;
}
$nombreAdmin = $u['nombre_completo'] ?? 'Administrador';
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel de Administración | Clínica Bienestar</title>
    <style>
        [x-cloak] { display: none !important; }

        :root {
            --primary: #0284c7;
            --primary-dark: #0369a1;
            --danger: #dc2626;
            --danger-dark: #b91c1c;
            --bg: #f1f5f9;
            --card: #ffffff;
            --text: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
        }

        * { box-sizing: border-box; }

        body { font-family: system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--text); margin: 0; }

        header {
            background: #0f172a; color: #fff; padding: 1rem 2rem;
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;
        }
        header h1 { margin: 0; font-size: 1.25rem; }
        .user-badge { font-size: .9rem; color: #cbd5e1; display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; }
        .hbtn {
            background: #475569; color: #fff; text-decoration: none; padding: .45rem .9rem; border: 0;
            border-radius: 6px; font-size: .85rem; font-weight: 600; cursor: pointer;
        }
        .hbtn.out { background: #ef4444; }

        .container { max-width: 1280px; margin: 1.5rem auto; padding: 0 1rem; }

        .alert { padding: 1rem; border-radius: 8px; margin-bottom: 1.25rem; font-weight: 500; }
        .alert.success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .alert.error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }

        .tabs { display: flex; gap: .5rem; margin-bottom: 1.25rem; border-bottom: 2px solid var(--border); padding-bottom: .5rem; flex-wrap: wrap; }
        .tab-btn { background: transparent; border: none; padding: .65rem 1.2rem; font-size: .95rem; font-weight: 600; color: var(--muted); cursor: pointer; border-radius: 8px; }
        .tab-btn.active { background: var(--primary); color: #fff; }

        .card { background: var(--card); border-radius: 10px; padding: 1.25rem; box-shadow: 0 2px 8px rgba(0,0,0,.04); border: 1px solid var(--border); margin-bottom: 1.25rem; }
        .card h3 { margin-top: 0; font-size: 1.05rem; color: #1e293b; border-bottom: 1px solid var(--border); padding-bottom: .6rem; }
        .card h4 { margin: 1.1rem 0 .5rem; font-size: .95rem; }

        .form-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: .75rem; margin-bottom: .75rem; }
        label { display: block; font-size: .82rem; font-weight: 600; color: #475569; margin-bottom: .25rem; }
        input, select, textarea { width: 100%; padding: .55rem; border: 1px solid #cbd5e1; border-radius: 6px; font-size: .9rem; }
        .chk { display: flex; gap: .5rem; align-items: center; font-weight: 400; margin: .4rem 0; cursor: pointer; }
        .chk input { width: auto; }
        .hint { font-size: .8rem; color: var(--muted); margin: .25rem 0 .75rem; }
        .msgerr { color: #d93025; font-size: .88rem; margin: .5rem 0 0; }

        button.btn { background: var(--primary); color: #fff; border: none; padding: .6rem 1.1rem; border-radius: 6px; font-weight: 600; cursor: pointer; font-size: .9rem; }
        button.btn:hover { background: var(--primary-dark); }
        button.btn.sec { background: #64748b; }
        button.btn.danger { background: var(--danger); }
        button.btn.danger:hover { background: var(--danger-dark); }
        button.btn-sm { padding: .35rem .7rem; font-size: .8rem; }
        button:disabled { opacity: .45; cursor: not-allowed; }

        .seg { display: inline-flex; gap: .25rem; padding: .25rem; border-radius: 8px; background: var(--border); margin-bottom: 1rem; }
        .seg button { border: 0; background: transparent; padding: .45rem 1rem; border-radius: 6px; font-weight: 600; color: var(--muted); cursor: pointer; }
        .seg button.on { background: var(--primary); color: #fff; }

        table { width: 100%; border-collapse: collapse; font-size: .88rem; }
        th, td { text-align: left; padding: .6rem .7rem; border-bottom: 1px solid var(--border); vertical-align: middle; }
        th { background: #f8fafc; font-weight: 700; color: #334155; white-space: nowrap; }
        tr:hover { background: #f8fafc; }
        td.acc { white-space: nowrap; display: flex; gap: .35rem; }
        .nulo { color: var(--muted); font-style: italic; }

        .badge { display: inline-block; padding: .2rem .55rem; border-radius: 999px; font-size: .75rem; font-weight: 600; background: #e0f2fe; color: #0369a1; margin-right: .2rem; }
        .badge.alta { background: #dcfce7; color: #166534; }
        .badge.cambio { background: #fef3c7; color: #92400e; }
        .badge.baja { background: #fee2e2; color: #991b1b; }

        .pager { display: flex; align-items: center; gap: .75rem; margin-top: .9rem; font-size: .88rem; }

        .modal-backdrop { display: none; position: fixed; inset: 0; background: rgba(15,23,42,.55); justify-content: center; align-items: center; z-index: 50; padding: 1rem; }
        .modal-backdrop.open { display: flex; }
        .modal { background: #fff; border-radius: 12px; max-width: 520px; width: 100%; max-height: 92vh; overflow-y: auto; padding: 1.5rem; box-shadow: 0 20px 35px rgba(0,0,0,.2); }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; }
        .modal-header h3 { margin: 0; }
        .close-btn { background: none; border: none; font-size: 1.4rem; cursor: pointer; color: #64748b; }
        .modal-actions { display: flex; justify-content: flex-end; gap: .5rem; margin-top: 1.1rem; }

        .secreto { display: flex; gap: .5rem; align-items: center; background: #0f172a; color: #38bdf8; border-radius: 8px; padding: .8rem 1rem; margin: .6rem 0; }
        .secreto code { flex: 1; font-size: 1.15rem; letter-spacing: .06em; word-break: break-all; }
        .aviso { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; border-radius: 8px; padding: .6rem .8rem; font-size: .85rem; }
    </style>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js"></script>
    <script src="JS/popperValidacion.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <link rel="stylesheet" href="css/tema.css">
    <script src="JS/tema.js"></script>
    <link rel="icon" type="image/png" href="images/icon.png">
</head>

<body x-data="panelAdmin()">

    <header>
        <h1>Clínica Bienestar — Administración</h1>
        <div class="user-badge">
            <strong><?= htmlspecialchars($nombreAdmin) ?></strong> | Administrador
            <a href="homePersonal" class="hbtn">Panel clínico</a>
            <a href="cambiarClaves" class="hbtn">Mi contraseña</a>
            <button type="button" class="hbtn" onclick="Tema.alternar()">🌓 Tema</button>
            <a href="close.php" class="hbtn out">Cerrar sesión</a>
        </div>
    </header>

    <div class="container">
        <div x-show="mensaje" x-cloak class="alert" :class="tipoMensaje" x-text="mensaje" role="status"></div>

        <div class="tabs">
            <button type="button" class="tab-btn" :class="{ active: tab === 'personas' }" @click="tab = 'personas'">Personas</button>
            <button type="button" class="tab-btn" :class="{ active: tab === 'alta' }" @click="tab = 'alta'">Alta de pacientes y personal</button>
            <button type="button" class="tab-btn" :class="{ active: tab === 'bd' }" @click="tab = 'bd'; cargarTabla(1)">Base de datos</button>
        </div>

        <!-- ===================== PERSONAS ===================== -->
        <section x-show="tab === 'personas'" x-cloak>
            <div class="card">
                <h3>Agregar persona</h3>
                <p class="hint">Crea solo el registro de la persona. Después puedes darla de alta como paciente o personal desde la pestaña «Alta».</p>
                <form @submit.prevent="agregarPersona()">
                    <div class="form-row">
                        <div><label for="np-n">Nombre(s)</label><input id="np-n" x-model="nueva.nombres" minlength="2" maxlength="100" required></div>
                        <div><label for="np-a1">Primer apellido</label><input id="np-a1" x-model="nueva.primer_apellido" minlength="2" maxlength="100" required></div>
                        <div><label for="np-a2">Segundo apellido</label><input id="np-a2" x-model="nueva.segundo_apellido" maxlength="100"></div>
                    </div>
                    <div class="form-row">
                        <div><label for="np-f">Fecha de nacimiento</label><input id="np-f" type="date" x-model="nueva.fecha_nacimiento" :max="hoy" required></div>
                        <div>
                            <label for="np-g">Género</label>
                            <select id="np-g" x-model="nueva.genero">
                                <option value="">Sin especificar</option>
                                <option value="M">M</option><option value="F">F</option><option value="Otro">Otro</option>
                            </select>
                        </div>
                        <div><label for="np-d">Dirección</label><input id="np-d" x-model="nueva.direccion" maxlength="255"></div>
                    </div>
                    <button type="submit" class="btn">Agregar persona</button>
                </form>
            </div>

            <div class="card">
                <h3>Personas registradas</h3>
                <div class="form-row"><div><label for="filtro">Buscar por nombre o ID</label><input id="filtro" x-model="filtro" placeholder="Ej. daniel o 12"></div></div>
                <div style="overflow-x:auto;">
                    <table>
                        <thead><tr><th>ID</th><th>Nombre</th><th>Nacimiento</th><th>Rol</th><th>Acceso</th><th>Acciones</th></tr></thead>
                        <tbody>
                            <template x-for="p in personasFiltradas" :key="p.id">
                                <tr>
                                    <td x-text="`#${p.id}`"></td>
                                    <td><strong x-text="p.nombre_completo"></strong></td>
                                    <td x-text="p.fecha_nacimiento"></td>
                                    <td>
                                        <span class="badge alta" x-show="p.es_paciente">Paciente</span>
                                        <span class="badge" x-show="p.cargo" x-text="p.cargo"></span>
                                        <span class="nulo" x-show="!p.es_paciente && !p.cargo">Sin rol</span>
                                    </td>
                                    <td x-text="p.tiene_usuario ? 'Con usuario' : 'Sin usuario'"></td>
                                    <td class="acc">
                                        <button type="button" class="btn btn-sm" x-show="p.tiene_usuario" @click="pedirReset(p)">Restablecer contraseña</button>
                                        <button type="button" class="btn btn-sm" x-show="!p.tiene_usuario && (p.es_paciente || p.cargo)" @click="pedirAcceso(p)">Crear acceso</button>
                                        <button type="button" class="btn btn-sm danger" :disabled="p.es_admin" :title="p.es_admin ? 'El administrador único no se puede eliminar' : ''" @click="pedirEliminarPersona(p)">Eliminar</button>
                                    </td>
                                </tr>
                            </template>
                            <tr x-show="personasFiltradas.length === 0"><td colspan="6">No hay personas que coincidan.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- ===================== ALTA ===================== -->
        <section x-show="tab === 'alta'" x-cloak>
            <div class="card">
                <h3>Alta de pacientes y personal</h3>
                <div class="seg" role="group" aria-label="Tipo de alta">
                    <button type="button" :class="{ on: alta.tipo === 'paciente' }" @click="cambiarTipo('paciente')">Paciente</button>
                    <button type="button" :class="{ on: alta.tipo === 'empleado' }" @click="cambiarTipo('empleado')">Personal</button>
                </div>

                <form @submit.prevent="enviarAlta()">
                    <h4>Persona</h4>
                    <label class="chk"><input type="radio" value="nueva" x-model="alta.modo"> Persona nueva</label>
                    <label class="chk"><input type="radio" value="existente" x-model="alta.modo"> Persona ya registrada</label>

                    <template x-if="alta.modo === 'nueva'">
                        <div>
                            <div class="form-row">
                                <div><label for="al-n">Nombre(s)</label><input id="al-n" x-model="alta.persona.nombres" minlength="2" maxlength="100" required></div>
                                <div><label for="al-a1">Primer apellido</label><input id="al-a1" x-model="alta.persona.primer_apellido" minlength="2" maxlength="100" required></div>
                                <div><label for="al-a2">Segundo apellido</label><input id="al-a2" x-model="alta.persona.segundo_apellido" maxlength="100"></div>
                            </div>
                            <div class="form-row">
                                <div><label for="al-f">Fecha de nacimiento</label><input id="al-f" type="date" x-model="alta.persona.fecha_nacimiento" :max="hoy" required></div>
                                <div>
                                    <label for="al-g">Género</label>
                                    <select id="al-g" x-model="alta.persona.genero">
                                        <option value="">Sin especificar</option>
                                        <option value="M">M</option><option value="F">F</option><option value="Otro">Otro</option>
                                    </select>
                                </div>
                                <div><label for="al-d">Dirección</label><input id="al-d" x-model="alta.persona.direccion" maxlength="255"></div>
                            </div>
                        </div>
                    </template>

                    <template x-if="alta.modo === 'existente'">
                        <div class="form-row">
                            <div>
                                <label for="al-p">Persona</label>
                                <select id="al-p" x-model="alta.id_persona" required data-mensaje="Selecciona una persona.">
                                    <option value="">-- Selecciona --</option>
                                    <template x-for="p in candidatos" :key="p.id">
                                        <option :value="p.id" x-text="`#${p.id} — ${p.nombre_completo} (${p.fecha_nacimiento})`"></option>
                                    </template>
                                </select>
                                <p class="hint" x-text="alta.tipo === 'paciente' ? 'Solo aparecen personas que aún no son pacientes.' : 'Solo aparecen personas que aún no son personal.'"></p>
                            </div>
                        </div>
                    </template>

                    <template x-if="alta.tipo === 'paciente'">
                        <div>
                            <h4>Datos del paciente</h4>
                            <div class="form-row">
                                <div><label for="al-ns">Número de seguro</label><input id="al-ns" x-model="alta.num_seguro" pattern="[A-Za-z0-9\-]{5,50}" title="De 5 a 50 caracteres (letras, números o guion)." maxlength="50" required></div>
                                <div>
                                    <label for="al-gs">Grupo sanguíneo</label>
                                    <select id="al-gs" x-model="alta.grupo_sanguineo">
                                        <option value="">No especificado</option>
                                        <?php foreach (['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'] as $g): ?>
                                            <option value="<?= $g ?>"><?= $g ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div><label for="al-al">Alergias</label><input id="al-al" x-model="alta.alergias" maxlength="500"></div>
                            </div>
                        </div>
                    </template>

                    <template x-if="alta.tipo === 'empleado'">
                        <div>
                            <h4>Datos del personal</h4>
                            <div class="form-row">
                                <div>
                                    <label for="al-c">Cargo</label>
                                    <input id="al-c" x-model="alta.cargo" list="cargos" maxlength="100" required>
                                    <datalist id="cargos">
                                        <option value="doctor"><option value="enfermero"><option value="recepcionista">
                                        <option value="partera"><option value="farmacéutico"><option value="técnico médico"><option value="contador">
                                    </datalist>
                                </div>
                                <div><label for="al-e">Especialización</label><input id="al-e" x-model="alta.especializacion" maxlength="100"></div>
                                <div><label for="al-s">Salario</label><input id="al-s" type="number" min="0.01" step="0.01" x-model="alta.salario" required></div>
                            </div>
                            <p class="hint">Para aparecer en la agenda de citas de los pacientes, el cargo debe contener «doctor» o «médico». No se puede crear otro administrador.</p>
                        </div>
                    </template>

                    <h4>Acceso al sistema</h4>
                    <label class="chk"><input type="checkbox" x-model="alta.con_usuario"> Crear usuario de acceso</label>
                    <template x-if="alta.con_usuario">
                        <div>
                            <div class="form-row">
                                <div><label for="al-u">Usuario o correo</label><input id="al-u" x-model="alta.user" minlength="3" maxlength="100" autocomplete="off" required></div>
                            </div>
                            <label class="chk"><input type="checkbox" x-model="alta.generar"> Generar contraseña aleatoria</label>
                            <template x-if="!alta.generar">
                                <div class="form-row">
                                    <div><label for="al-pw">Contraseña</label><input id="al-pw" type="password" x-model="alta.password" minlength="8" maxlength="100" autocomplete="new-password" required></div>
                                </div>
                            </template>
                        </div>
                    </template>

                    <p class="hint" x-show="!alta.con_usuario">Sin usuario, la persona no podrá iniciar sesión. Puedes crear el acceso después desde «Personas».</p>
                    <button type="submit" class="btn" :disabled="ocupado" x-text="alta.tipo === 'paciente' ? 'Registrar paciente' : 'Registrar personal'"></button>
                </form>
            </div>
        </section>

        <!-- ===================== BASE DE DATOS ===================== -->
        <section x-show="tab === 'bd'" x-cloak>
            <div class="card">
                <h3>Base de datos</h3>
                <div class="form-row">
                    <div>
                        <label for="tabla-sel">Tabla</label>
                        <select id="tabla-sel" x-model="tablaSel" @change="cargarTabla(1)">
                            <template x-for="t in tablas" :key="t"><option :value="t" x-text="t"></option></template>
                        </select>
                    </div>
                </div>
                <p class="hint">Eliminar borra la fila de forma permanente y arrastra las filas dependientes (por ejemplo, al borrar una persona se van su expediente, usuario y citas como paciente). Las contraseñas y NIP no se muestran.</p>

                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <template x-for="c in tabla.columnas" :key="c"><th x-text="c"></th></template>
                                <th>Acción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="f in tabla.filas" :key="f[tabla.pk]">
                                <tr>
                                    <template x-for="c in tabla.columnas" :key="c">
                                        <td :class="{ nulo: f[c] === null }" :title="f[c] === null ? '' : String(f[c])" x-text="celda(f[c])"></td>
                                    </template>
                                    <td>
                                        <button type="button" class="btn btn-sm danger" :disabled="f._protegida" :title="f._protegida ? 'Pertenece al administrador único' : ''" @click="pedirEliminarFila(f)">Eliminar</button>
                                    </td>
                                </tr>
                            </template>
                            <tr x-show="tabla.filas.length === 0"><td :colspan="tabla.columnas.length + 1 || 1">Sin filas en esta tabla.</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="pager">
                    <button type="button" class="btn btn-sm sec" :disabled="tabla.pagina <= 1" @click="cargarTabla(tabla.pagina - 1)">Anterior</button>
                    <span x-text="`Página ${tabla.pagina} de ${totalPaginas} · ${tabla.total} fila(s)`"></span>
                    <button type="button" class="btn btn-sm sec" :disabled="tabla.pagina >= totalPaginas" @click="cargarTabla(tabla.pagina + 1)">Siguiente</button>
                </div>
            </div>
        </section>
    </div>

    <!-- ===================== MODAL: CONFIRMAR ===================== -->
    <div class="modal-backdrop" :class="{ open: conf.open }">
        <div class="modal" role="dialog" aria-modal="true">
            <div class="modal-header"><h3 x-text="conf.titulo"></h3><button type="button" class="close-btn" @click="conf.open = false" aria-label="Cerrar">&times;</button></div>
            <p x-text="conf.texto"></p>
            <template x-if="conf.opcion">
                <label class="chk"><input type="checkbox" x-model="conf.valorOpcion"> <span x-text="conf.opcion"></span></label>
            </template>
            <div class="modal-actions">
                <button type="button" class="btn sec" @click="conf.open = false">Cancelar</button>
                <button type="button" class="btn danger" @click="confirmar()" x-text="conf.boton"></button>
            </div>
        </div>
    </div>

    <!-- ===================== MODAL: CREAR ACCESO ===================== -->
    <div class="modal-backdrop" :class="{ open: acc.open }">
        <div class="modal" role="dialog" aria-modal="true">
            <div class="modal-header"><h3>Crear acceso</h3><button type="button" class="close-btn" @click="acc.open = false" aria-label="Cerrar">&times;</button></div>
            <p x-text="acc.persona ? `Usuario de acceso para ${acc.persona.nombre_completo} (#${acc.persona.id}). La contraseña se genera automáticamente.` : ''"></p>
            <form @submit.prevent="crearAcceso()">
                <label for="acc-u">Usuario o correo</label>
                <input id="acc-u" x-model="acc.user" minlength="3" maxlength="100" autocomplete="off" required>
                <p class="msgerr" x-show="acc.error" x-text="acc.error"></p>
                <div class="modal-actions">
                    <button type="button" class="btn sec" @click="acc.open = false">Cancelar</button>
                    <button type="submit" class="btn">Crear acceso</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ===================== MODAL: CREDENCIALES ===================== -->
    <div class="modal-backdrop" :class="{ open: cred.open }">
        <div class="modal" role="dialog" aria-modal="true">
            <div class="modal-header"><h3 x-text="cred.titulo"></h3><button type="button" class="close-btn" @click="cred.open = false" aria-label="Cerrar">&times;</button></div>
            <p x-show="cred.persona" x-text="cred.persona"></p>
            <p x-show="cred.usuario">Usuario: <strong x-text="cred.usuario"></strong></p>
            <label>Contraseña temporal</label>
            <div class="secreto">
                <code x-text="cred.password"></code>
                <button type="button" class="btn btn-sm" @click="copiar(cred.password)" x-text="cred.copiado ? 'Copiada' : 'Copiar'"></button>
            </div>
            <p class="aviso">Se muestra una sola vez y no se puede volver a consultar. Entrégala a la persona y pídele que la cambie al iniciar sesión.</p>
            <div class="modal-actions"><button type="button" class="btn" @click="cred.open = false; cred.password = ''">Listo</button></div>
        </div>
    </div>

    <script>
        const hoyLocal = () => {
            const t = new Date();
            return `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, '0')}-${String(t.getDate()).padStart(2, '0')}`;
        };
        const personaVacia = () => ({ nombres: '', primer_apellido: '', segundo_apellido: '', fecha_nacimiento: '', genero: '', direccion: '' });
        const altaVacia = (tipo = 'paciente') => ({
            tipo, modo: 'nueva', id_persona: '', persona: personaVacia(),
            num_seguro: '', grupo_sanguineo: '', alergias: '',
            cargo: '', especializacion: '', salario: '',
            con_usuario: false, user: '', generar: true, password: ''
        });

        function panelAdmin() {
            return {
                tab: 'personas',
                hoy: hoyLocal(),
                mensaje: '', tipoMensaje: 'success', _tm: null,
                ocupado: false,

                personas: [], filtro: '',
                tablas: ['personas', 'empleados', 'pacientes', 'citas', 'usuarios', 'registros', 'intentos_seguridad'],
                tablaSel: 'personas',
                tabla: { columnas: [], filas: [], pk: 'id', total: 0, pagina: 1, porPagina: 50 },

                nueva: personaVacia(),
                alta: altaVacia(),

                cred: { open: false, titulo: '', usuario: '', persona: '', password: '', copiado: false },
                conf: { open: false, titulo: '', texto: '', boton: '', opcion: null, valorOpcion: false, onOk: null },
                acc: { open: false, persona: null, user: '', error: '' },

                init() {
                    this.cargarPersonas();
                    this.$nextTick(() => document.querySelectorAll('form').forEach(f => Validacion.activar(f)));
                },

                // ---------- Derivados ----------
                get personasFiltradas() {
                    const q = this.filtro.trim().toLowerCase();
                    if (!q) return this.personas;
                    return this.personas.filter(p => `${p.id} ${p.nombre_completo}`.toLowerCase().includes(q));
                },
                get candidatos() {
                    return this.personas.filter(p => this.alta.tipo === 'paciente' ? !p.es_paciente : !p.cargo);
                },
                get totalPaginas() {
                    return Math.max(1, Math.ceil(this.tabla.total / this.tabla.porPagina));
                },

                // ---------- Utilidades ----------
                aviso(texto, tipo = 'success') {
                    this.mensaje = texto;
                    this.tipoMensaje = tipo;
                    clearTimeout(this._tm);
                    this._tm = setTimeout(() => this.mensaje = '', 7000);
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                },
                celda(v) {
                    if (v === null || v === undefined) return 'NULL';
                    const s = String(v);
                    return s.length > 70 ? s.slice(0, 70) + '…' : s;
                },
                async copiar(texto) {
                    try {
                        await navigator.clipboard.writeText(texto);
                        this.cred.copiado = true;
                        setTimeout(() => this.cred.copiado = false, 1500);
                    } catch (_) { /* sin permiso de portapapeles: se puede copiar a mano */ }
                },
                mostrarCredenciales(titulo, usuario, persona, password) {
                    this.cred = { open: true, titulo, usuario: usuario || '', persona: persona || '', password, copiado: false };
                },

                async api(payload) {
                    let res;
                    try {
                        res = await fetch('php/ABCC/admin.php', {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify(payload)
                        });
                    } catch (_) {
                        return { ok: false, data: { error: 'Error de conexión con el servidor.' } };
                    }
                    if (res.status === 401) {
                        window.location.href = 'login';
                        return { ok: false, data: { error: 'Sesión expirada.' } };
                    }
                    let data;
                    try { data = await res.json(); } catch (_) { data = { error: `Respuesta no válida del servidor (HTTP ${res.status}).` }; }
                    return { ok: res.ok && !data.error && data.ok !== false, data };
                },

                // ---------- Personas ----------
                async cargarPersonas() {
                    const { ok, data } = await this.api({ accion: 'listar_personas' });
                    if (ok) this.personas = data.personas;
                    else this.aviso(data.error || 'No se pudieron cargar las personas.', 'error');
                },

                async agregarPersona() {
                    const { ok, data } = await this.api({ accion: 'crear_persona', ...this.nueva });
                    this.aviso(ok ? data.mensaje : (data.error || 'No se pudo agregar la persona.'), ok ? 'success' : 'error');
                    if (ok) { this.nueva = personaVacia(); this.cargarPersonas(); }
                },

                pedirReset(p) {
                    this.conf = {
                        open: true,
                        titulo: 'Restablecer contraseña',
                        texto: `Se generará una contraseña aleatoria nueva para ${p.nombre_completo} (#${p.id}). La contraseña actual dejará de funcionar.`,
                        boton: 'Restablecer',
                        opcion: 'Borrar también el NIP (la persona deberá crear uno nuevo)',
                        valorOpcion: false,
                        onOk: async (borrarPin) => {
                            const { ok, data } = await this.api({ accion: 'restablecer_usuario', id_persona: p.id, borrar_pin: borrarPin });
                            if (!ok) return this.aviso(data.error || 'No se pudo restablecer.', 'error');
                            this.aviso(data.mensaje);
                            this.mostrarCredenciales('Contraseña restablecida', '', p.nombre_completo, data.password_generada);
                        }
                    };
                },

                pedirAcceso(p) {
                    this.acc = { open: true, persona: p, user: '', error: '' };
                },
                async crearAcceso() {
                    const p = this.acc.persona;
                    const { ok, data } = await this.api({ accion: 'crear_acceso', id_persona: p.id, user: this.acc.user.trim() });
                    if (!ok) { this.acc.error = data.error || 'No se pudo crear el acceso.'; return; }
                    this.acc.open = false;
                    this.aviso(data.mensaje);
                    this.mostrarCredenciales('Acceso creado', data.usuario, p.nombre_completo, data.password_generada);
                    this.cargarPersonas();
                },

                pedirEliminarPersona(p) {
                    this.conf = {
                        open: true,
                        titulo: 'Eliminar persona',
                        texto: `Se eliminará PERMANENTEMENTE a ${p.nombre_completo} (#${p.id}) junto con su expediente de paciente, datos de empleado, usuario y las citas donde sea paciente. No se puede deshacer.`,
                        boton: 'Eliminar definitivamente',
                        opcion: null, valorOpcion: false,
                        onOk: async () => {
                            const { ok, data } = await this.api({ accion: 'eliminar_fila', tabla: 'personas', id: p.id });
                            this.aviso(ok ? data.mensaje : (data.error || 'No se pudo eliminar.'), ok ? 'success' : 'error');
                            if (ok) this.cargarPersonas();
                        }
                    };
                },

                // ---------- Alta ----------
                cambiarTipo(t) { this.alta = altaVacia(t); },

                async enviarAlta() {
                    const a = this.alta;
                    const payload = {
                        accion: a.tipo === 'paciente' ? 'crear_paciente' : 'crear_empleado',
                        modo_persona: a.modo,
                        con_usuario: a.con_usuario
                    };
                    if (a.modo === 'existente') payload.id_persona = Number(a.id_persona);
                    else Object.assign(payload, a.persona);

                    if (a.tipo === 'paciente') Object.assign(payload, { num_seguro: a.num_seguro, grupo_sanguineo: a.grupo_sanguineo, alergias: a.alergias });
                    else Object.assign(payload, { cargo: a.cargo, especializacion: a.especializacion, salario: a.salario });

                    if (a.con_usuario) { payload.user = a.user; payload.password = a.generar ? '' : a.password; }

                    this.ocupado = true;
                    const { ok, data } = await this.api(payload);
                    this.ocupado = false;
                    if (!ok) return this.aviso(data.error || 'No se pudo completar el alta.', 'error');

                    this.aviso(data.mensaje);
                    if (data.password_generada) this.mostrarCredenciales('Credenciales generadas', data.usuario, '', data.password_generada);
                    this.alta = altaVacia(a.tipo);
                    this.cargarPersonas();
                },

                // ---------- Base de datos ----------
                async cargarTabla(pag = 1) {
                    const { ok, data } = await this.api({ accion: 'listar_tabla', tabla: this.tablaSel, pagina: pag });
                    if (!ok) return this.aviso(data.error || 'No se pudo leer la tabla.', 'error');
                    this.tabla = { columnas: data.columnas, filas: data.filas, pk: data.pk, total: data.total, pagina: data.pagina, porPagina: data.por_pagina };
                },

                pedirEliminarFila(f) {
                    const tabla = this.tablaSel;
                    const id = f[this.tabla.pk];
                    this.conf = {
                        open: true,
                        titulo: `Eliminar fila de «${tabla}»`,
                        texto: `Se eliminará PERMANENTEMENTE la fila ${this.tabla.pk} = ${id} de «${tabla}», y las filas que dependan de ella. No se puede deshacer.`,
                        boton: 'Eliminar definitivamente',
                        opcion: null, valorOpcion: false,
                        onOk: async () => {
                            const { ok, data } = await this.api({ accion: 'eliminar_fila', tabla, id });
                            this.aviso(ok ? data.mensaje : (data.error || 'No se pudo eliminar.'), ok ? 'success' : 'error');
                            if (ok) {
                                this.cargarTabla(this.tabla.filas.length === 1 && this.tabla.pagina > 1 ? this.tabla.pagina - 1 : this.tabla.pagina);
                                this.cargarPersonas();
                            }
                        }
                    };
                },

                async confirmar() {
                    const c = this.conf;
                    this.conf.open = false;
                    if (c.onOk) await c.onOk(c.valorOpcion);
                }
            };
        }
    </script>
</body>

</html>