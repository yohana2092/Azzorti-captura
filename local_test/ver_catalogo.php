<?php
// Uso: php ver_catalogo.php <cata_id> [pag_desde] [pag_hasta] [texto_buscado]
$db = new PDO('sqlite:' . __DIR__ . '/data/local.sqlite');
$cat = (int) ($argv[1] ?? 3);
$desde = (int) ($argv[2] ?? 0);
$hasta = (int) ($argv[3] ?? 9999);
$buscar = $argv[4] ?? null;
$st = $db->prepare('SELECT pagi, prod_codi, prec, secc, txt_cerc FROM cata_prod WHERE cata_id = ? AND pagi BETWEEN ? AND ? ORDER BY id');
$st->execute([$cat, $desde, $hasta]);
$n = 0;
foreach ($st as $r) {
    $t = preg_replace('/\s+/', ' ', $r['txt_cerc'] ?? '');
    if ($buscar && stripos($t, $buscar) === false) continue;
    $n++;
    echo "p{$r['pagi']} | {$r['prod_codi']} | {$r['prec']} | {$r['secc']} | " . mb_substr($t, 0, 180) . "\n";
}
echo "($n filas)\n";
