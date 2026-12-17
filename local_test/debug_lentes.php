<?php
// Debug: por que los lentes del catalogo no salen como candidatos.
require __DIR__ . '/bootstrap.php';
cargar_controlador('Capturas');
$ci = get_instance();
$ci->load->model('captura_v1/m_catalogo');
$ci->load->library('texto_util');
$cat = (int) ($argv[1] ?? 2);
$desde = (int) ($argv[2] ?? 150);
$hasta = (int) ($argv[3] ?? 170);
$todos = $ci->m_catalogo->productos_de($cat);
usort($todos, fn($a, $b) => ((int) $a->id) <=> ((int) $b->id));
$por_pag = [];
foreach ($todos as $p) {
    $por_pag[(int) $p->pagina][] = $p->texto_cercano ?? '';
}
foreach ($todos as $p) {
    $pag = (int) $p->pagina;
    if ($pag < $desde || $pag > $hasta) continue;
    $nombre = $ci->texto_util->nombre_producto(implode(' ', $por_pag[$pag]), $p->producto_codigo);
    $mezcla = $ci->texto_util->texto_mezclado($p->texto_cercano) ? 'MEZCLADO' : '-';
    echo "pag {$pag} | {$p->producto_codigo} | {$mezcla} | nombre=" . ($nombre ?? 'NULL')
        . " | txt=" . mb_substr(preg_replace('/\s+/', ' ', $p->texto_cercano), 0, 150) . "\n";
}
