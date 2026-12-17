<?php
// Compara productos por pagina: catalogo local (2) vs servidor (json).
require __DIR__ . '/bootstrap.php';
cargar_controlador('Capturas');
$ci = get_instance();
$ci->load->model('captura_v1/m_catalogo');
$local = [];
foreach ($ci->m_catalogo->productos_de(2) as $p) {
    $local[(int) $p->pagina][] = $p->producto_codigo;
}
$prod = [];
foreach (json_decode(file_get_contents($argv[1]), true) as $p) {
    $prod[(int) $p['pagi']][] = $p['prod_codi'];
}
$faltan = [];
foreach ($local as $pag => $cods) {
    if (empty($prod[$pag])) {
        $faltan[] = $pag;
        echo "pag $pag: local " . count($cods) . " (" . implode(',', $cods) . "), servidor 0\n";
    }
}
echo "Paginas con productos en local y 0 en servidor: " . count($faltan) . " -> " . implode(',', $faltan) . "\n";
echo "Total local " . array_sum(array_map('count', $local)) . ", servidor " . array_sum(array_map('count', $prod)) . "\n";
