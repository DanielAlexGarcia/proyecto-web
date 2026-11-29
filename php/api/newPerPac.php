<?php
// php/api/newPerPac.php  (solo para la app Android)
// POST con X-Android-Metodo: GET se presenta como GET (consultas); un POST normal sigue siendo el alta.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && strtoupper($_SERVER['HTTP_X_ANDROID_METODO'] ?? '') === 'GET') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
}
require __DIR__ . '/../ABCC/newPerPac.php';