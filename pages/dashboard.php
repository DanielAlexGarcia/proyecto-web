<?php
require_once __DIR__ . '/../php/auth/autenticacion.php';

$usuario = usuarioActual();

if (!$usuario || !isset($usuario['tipo'])) {
    header('Location: login');
    exit;
}

if ($usuario['tipo'] === 'paciente') {
    require __DIR__ . '/homePaciente.php';
} elseif ($usuario['tipo'] === 'personal') {
    $esAdmin = mb_strtolower(trim($usuario['cargo'] ?? ''), 'UTF-8') === 'administrador';
    require __DIR__ . ($esAdmin ? '/homeAdmin.php' : '/homePersonal.php');
} else {
    header('Location: login');
    exit;
}