<?php
// Simula la captura 34 del servidor (lentes de dama) contra el catalogo local.
require __DIR__ . '/bootstrap.php';
cargar_controlador('Capturas');
$ci = get_instance();
$captura = [
    'id' => 0, 'canal' => 'Venta Directa', 'competidor' => 'Casa In', 'categoria' => 'Hogar',
    'descripcion' => 'Lentes', 'genero' => 'Dama', 'caracteristicas' => 'lentes oficina',
    'detalle' => '', 'color' => 'lila con gris', 'campana' => 'C10 2026', 'composicion1' => '', 'composicion2' => '',
    'creada_en' => '2026-11-12T00:00:00Z', 'foto_archivo' => null,
];
$r = $ci->m_homologacion->sugerir_venta_directa((object) $captura, 'http://local.test/');
foreach ($r['sugerencias'] as $s) {
    echo "{$s['sku']} | pag {$s['pagina_catalogo']} | score {$s['score_similitud']} | {$s['descripcion']}\n";
}
if (!$r['sugerencias']) echo "(sin sugerencias) {$r['criterio']}\n";
