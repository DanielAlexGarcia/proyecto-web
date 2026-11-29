<?php
// php/api/consultas.php  (solo para la app Android)
// Android no puede enviar cuerpo en GET: manda POST con el JSON y la cabecera X-Android-Metodo: GET.
// Aquí se presenta como GET y se delega en el endpoint original, sin modificarlo.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && strtoupper($_SERVER['HTTP_X_ANDROID_METODO'] ?? '') === 'GET') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
}
require __DIR__ . '/../ABCC/consultas.php';