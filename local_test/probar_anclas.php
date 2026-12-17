<?php
// Prueba anclas_producto con textos OCR reales del servidor (diagnostico).
require __DIR__ . '/bootstrap.php';
cargar_controlador('Capturas');
$tu = get_instance()->texto_util;
$casos = [
    'pag158' => "NUEVOS 1… Billetera femenina Brizza Bs. 169.99 P. Regular Bs. 22999 có D. 129121. - Elaborado en cuero sintético y poliéster. 24 Reloj femenino Brízza Bs. 229. 99 P. Regular Bs. 29999 CÓD. 3738A3 - Elaborado en metal.",
    'pag148' => "Bolso co D. 831.925 - Elaborado",
    'pag160' => "1. Lentes de sol femenino Kíva UV' INCLUYE P. Regular Bs. 149.99 ESTUCHE CÓD. 3135A8 — Eloborodo",
    'normal' => "3. Set reloj más pulsera 4. Set de billetera CÓD. 689217 CÓD. 436968 metal y acero",
    'falsos' => "Dimensiones: 21 x 4. cm CODIGO de barras BOLSA 123 COD. ABCDEF y COD. 12AB",
];
foreach ($casos as $k => $t) {
    $tokens = preg_split('/\s+/u', $t);
    $datos = ['text' => $tokens, 'left' => array_fill(0, count($tokens), 0), 'width' => array_fill(0, count($tokens), 10),
        'top' => array_fill(0, count($tokens), 0), 'height' => array_fill(0, count($tokens), 10)];
    $cods = array_map(fn($a) => $a['codigo'], $tu->anclas_producto($datos));
    echo "$k: anclas=[" . implode(',', $cods) . "]";
    foreach ($cods as $c) {
        echo " | $c => " . ($tu->nombre_producto($t, $c) ?? 'NULL');
    }
    echo "\n";
}
