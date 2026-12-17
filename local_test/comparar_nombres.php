<?php
// Compara nombre_producto viejo vs nuevo en todo el catalogo local y en
// las filas bajadas del servidor (json). Uso: php comparar_nombres.php <scratch>
require __DIR__ . '/bootstrap.php';
cargar_controlador('Capturas');
$ci = get_instance();
$ci->load->model('captura_v1/m_catalogo');
$ci->load->library('texto_util');
require $argv[1] . '/Texto_util_viejo.php';
$viejo = new Texto_util_viejo();
$nuevo = $ci->texto_util;

function comparar($filas, $viejo, $nuevo, $etiqueta) {
    $por_pag = [];
    foreach ($filas as $f) {
        $por_pag[$f['pag']][] = $f['txt'];
    }
    $cambios = 0;
    foreach ($filas as $f) {
        $t = implode(' ', $por_pag[$f['pag']]);
        $a = $viejo->nombre_producto($t, $f['cod']) ?? $viejo->nombre_producto($f['txt'], $f['cod']);
        $b = $nuevo->nombre_producto($t, $f['cod']) ?? $nuevo->nombre_producto($f['txt'], $f['cod']);
        if ($a !== $b) {
            $cambios++;
            echo "[$etiqueta] pag {$f['pag']} {$f['cod']}: '" . ($a ?? 'NULL') . "' -> '" . ($b ?? 'NULL') . "' | "
                . mb_substr(preg_replace('/\s+/', ' ', $f['txt']), 0, 90) . "\n";
        }
    }
    echo "[$etiqueta] " . count($filas) . " productos, $cambios cambian\n\n";
}

$todos = $ci->m_catalogo->productos_de(2);
usort($todos, fn($a, $b) => ((int) $a->id) <=> ((int) $b->id));
comparar(array_map(fn($p) => ['pag' => (int) $p->pagina, 'cod' => $p->producto_codigo, 'txt' => $p->texto_cercano ?? ''], $todos), $viejo, $nuevo, 'local');

$prod = json_decode(file_get_contents($argv[1] . '/prod_todos.json'), true);
comparar(array_map(fn($p) => ['pag' => (int) $p['pagi'], 'cod' => $p['prod_codi'], 'txt' => $p['txt_cerc'] ?? ''], $prod), $viejo, $nuevo, 'servidor');
