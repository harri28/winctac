<?php
// ============================================================
// IDENTIDAD — Funciones puras: DNI de archivo y coincidencia de nombre
// ============================================================
require_once __DIR__ . '/puntos.php';

// DNI tal como viene en el archivo del CRM. Los numéricos de 6–7 dígitos
// (Excel pierde el cero inicial) se completan a 8. Devuelve null si es inválido.
function crmNormalizarDniArchivo(string $raw): ?array {
    $dni = normalizarDocumento($raw);
    $completado = false;
    if (preg_match('/^\d{6,7}$/', $dni)) {
        $dni = str_pad($dni, 8, '0', STR_PAD_LEFT);
        $completado = true;
    }
    if (!documentoValido($dni)) return null;
    return ['dni' => $dni, 'completado' => $completado];
}

// Palabras únicas del nombre: mayúsculas, sin tildes, solo alfanuméricos.
function nombrePalabras(string $nombre): array {
    $n = mb_strtoupper($nombre, 'UTF-8');
    $n = strtr($n, [
        'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A',
        'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
        'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
        'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O',
        'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
        'Ñ' => 'N',
    ]);
    $n = preg_replace('/[^A-Z0-9]+/', ' ', $n);
    $palabras = preg_split('/\s+/', trim($n), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique($palabras));
}

// Coincide si comparten al menos 2 palabras y cubren >= 60% de las del CRM.
function coincidenciaNombre(string $nombreWeb, string $nombreCrm): array {
    $web = nombrePalabras($nombreWeb);
    $crm = nombrePalabras($nombreCrm);
    if (!$crm) return ['puntaje' => 0, 'coincide' => false];
    $compartidas = count(array_intersect($web, $crm));
    $puntaje = (int) round($compartidas / count($crm) * 100);
    return ['puntaje' => $puntaje, 'coincide' => $compartidas >= 2 && $puntaje >= 60];
}
