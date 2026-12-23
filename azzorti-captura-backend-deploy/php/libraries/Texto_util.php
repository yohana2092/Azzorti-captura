<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Puerto de los helpers de texto/OCR de server.py (lineas 1330-1420 y
 * 1848-2246): tokenizacion, deteccion de ofertas por palabras clave,
 * anclas de producto por codigo/referencia, y el score de similitud de
 * texto libre usado en la homologacion de Venta Directa.
 *
 * Se carga con $this->load->library('texto_util') y se usa como
 * $this->texto_util->metodo(...).
 *
 * NOTA sobre _REF_RE: en el Python original esta regex se define DOS
 * VECES a nivel de modulo (lineas 1958 y 2146) con patrones distintos.
 * Como Python ejecuta el archivo completo antes de atender ninguna
 * peticion, en tiempo de ejecucion SIEMPRE gana la segunda definicion
 * (REF[.\-]?\s*R?\d{3,}), incluso en el codigo que aparece ANTES en el
 * archivo fuente (_anclas_producto_retail, linea 1961). Aqui se usa una
 * sola constante (REF_RE) con ese valor final para calzar el
 * comportamiento real, no el que "parece" tener el codigo fuente.
 */
class Texto_util {

    // server.py linea 1932.
    const CODIGO_RE = '/^[A-Z]?\d{3,7}$/';

    // server.py linea 2146 (valor que gana en tiempo de ejecucion - ver
    // nota de clase). Se usa tanto en _anclas_producto_retail como en
    // _texto_mezclado. "RE[FI]" (no solo "REF") tolera que el OCR lea
    // "Ref." como "ReÍ." (confusion real f/i en esta fuente, confirmada
    // en produccion) cuando el token queda pegado en uno solo.
    // "R?M?": el C-18 trae tambien referencias "Ref.RM1188" (moda).
    const REF_RE = '/RE[FI][.\-]?\s*R?M?(\d{3,})/';

    // server.py linea 2041. Dos tolerancias sobre el original, ambas
    // confirmadas en produccion:
    // 1. El separador decimal acepta tambien un espacio ("BS. 349 99"),
    //    no solo "." o "," - el punto decimal de esta fuente se lee
    //    seguido como espacio en blanco.
    // 2. La "B" de "Bs." es opcional ("B?") - el OCR a veces la pierde
    //    del todo y deja solo "s. 349.99". Se exige el "." despues de la
    //    "S" (no solo "S" sola) para no matchear cualquier "S" suelta en
    //    el texto (ej. una talla "S" de una tabla de tamaños).
    const PRECIO_RE = '/B?S\.\s*(\d+)[.,\s](\d{2})/i';

    // Paginas tipo "Twins Sets": 2+ productos comparten UN solo precio
    // impreso una sola vez ("EL QUE ELIJAS POR SOLO Bs. X",
    // "CUALQUIERA POR Bs. X", "C/U POR Bs. X") en vez de repetirlo
    // junto a cada Ref. individual. Usado como respaldo en
    // indexar_pagina_productos() cuando un producto se queda sin
    // precio propio - ver comentario ahi.
    const PRECIO_COMPARTIDO_RE = '/(?:QUE\s+ELIJAS|CUALQUIERA|C\/U)[\s\S]{0,25}?B?S\.\s*(\d+)[.,\s](\d{2})/i';

    // Productos "PAGO A CUOTAS" (Hogar: ollas, electrodomesticos): el
    // catalogo imprime el valor de cada cuota Y el precio de contado
    // ("2 Cuotas de Bs. 299.99 / 1 Cuota de Bs. 599.99"). Confirmado en
    // produccion (olla a presion P182902, C17 pag. 197): se tomaba el
    // PRIMER precio (la cuota, Bs 299.99) en vez del precio total. Ademas
    // el OCR leyo el total sin punto decimal ("Bs. 59999"), por eso aca
    // la parte decimal es opcional.
    const CUOTA_RE = '/CUOTA/i';
    const PRECIO_CUOTA_RE = '/B?S\.\s*(\d+)(?:[.,\s](\d{2}))?(?!\d)/i';

    // server.py linea 2148 ("3. ", "4. " - numeros de item de lista).
    const ITEM_NUM_RE = '/\b([1-9])\.\s/';

    // server.py linea 604.
    const CAMPANA_ESTANDAR_RE = '/^C\d{2} \d{4}$/';

    // server.py linea 1853.
    const UNIDADES_TAMANO = ['ML', 'MI', 'OZ', 'GR', 'G', 'CM', 'KG', 'FL', 'LB', 'MG'];

    // server.py lineas 1902.
    const UMBRAL_SCORE_OFERTA = 0.5;

    // server.py lineas 1835-1845.
    const STOPWORDS_OFERTA = [
        'MAS', 'DEL', 'DE', 'LA', 'EL', 'LOS', 'LAS', 'UN', 'UNA', 'Y', 'O',
        'A', 'AL', 'OFERTA', 'OFERTAS', 'EN', 'CON', 'SIN', 'POR', 'PARA',
        'QUE', 'SE', 'ES', 'SU', 'SUS', 'MUY', 'ESTE', 'ESTA', 'ESTOS',
        'ESTAS', 'LE', 'LES', 'COMO',
    ];

    // server.py linea 1330-1334.
    const FAMILIAS_SILUETA = [
        ['entallada', 'semiajustada', 'ajustada', 'ceñida'],
        ['suelta', 'oversize', 'holgada', 'amplia'],
        ['recta'],
    ];

    // server.py linea 2183 ("GAFAS" -> "LENTES").
    const SINONIMOS_PRODUCTO = ['GAFAS' => 'LENTES'];

    // server.py lineas 2132-2143.
    const CATEGORIA_VD_A_SECCION = [
        'fragancias' => ['FRAGANCIA', 'FRAGANCIAS'],
        'maquillaje' => ['BELLEZA', 'MAQUILLAJE', 'ROSTRO', 'VOGUE'],
        'rostro' => ['BELLEZA', 'MAQUILLAJE', 'ROSTRO', 'VOGUE'],
        'cabello' => ['BELLEZA', 'CABELLO', 'CUIDADO'],
        'cuidado diario' => ['BELLEZA', 'CUIDADO'],
        'joyeria' => ['JOYERIA', 'ACCESORIOS'],
        'hogar' => ['HOGAR'],
    ];

    /** Puerto de _texto (server.py lineas 591-599): solo strings reales,
     * cualquier otra cosa (None, errores de formula tipo #VALUE!) se trata
     * como vacio en vez de reventar la importacion. */
    public function texto($valor) {
        if (!is_string($valor)) {
            return '';
        }
        return trim($valor);
    }

    /** Puerto de _numero (server.py lineas 607-612): solo numeros reales,
     * nunca inventa un 0 para una celda vacia o con error de formula. */
    public function numero($valor) {
        if (is_bool($valor)) {
            return null;
        }
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        return null;
    }

    /** Puerto de _sin_acentos (server.py lineas 1848-1850). */
    public function sin_acentos($texto) {
        $normalizado = Normalizer::normalize((string) $texto, Normalizer::FORM_D);
        return preg_replace('/\p{Mn}/u', '', $normalizado);
    }

    /** Puerto de _limpiar_palabra (server.py lineas 1927-1929): sin
     * acentos, mayusculas, solo alfanumerico. */
    public function limpiar_palabra($palabra) {
        $mayus = mb_strtoupper($this->sin_acentos((string) $palabra), 'UTF-8');
        return preg_replace('/[^A-Z0-9]/', '', $mayus);
    }

    /** Puerto de _tokens_significativos (server.py lineas 1856-1872). */
    public function tokens_significativos($texto) {
        $mayus = mb_strtoupper($this->sin_acentos((string) $texto), 'UTF-8');
        // Cualquier caracter no alfanumerico -> espacio.
        $limpio = preg_replace('/[^A-Z0-9]/u', ' ', $mayus);
        $palabras = array_values(array_filter(preg_split('/\s+/', trim($limpio))));

        $tokens = [];
        $n = count($palabras);
        for ($i = 0; $i < $n; $i++) {
            $palabra = $palabras[$i];
            if (mb_strlen($palabra) < 2) {
                continue;
            }
            if (in_array($palabra, self::STOPWORDS_OFERTA, true)) {
                continue;
            }
            if (ctype_digit($palabra) && $i + 1 < $n && in_array($palabras[$i + 1], self::UNIDADES_TAMANO, true)) {
                continue;
            }
            $tokens[$palabra] = true;
        }
        return array_keys($tokens);
    }

    /** Puerto de _coincide_token (server.py lineas 1875-1888). */
    public function coincide_token(array $ocr_tokens, $ref_token) {
        if (in_array($ref_token, $ocr_tokens, true)) {
            return true;
        }
        if (ctype_digit((string) $ref_token)) {
            $len_ref = strlen((string) $ref_token);
            foreach ($ocr_tokens as $t) {
                if (ctype_digit($t) && strpos($t, (string) $ref_token) === 0 && strlen($t) <= $len_ref + 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Puerto de _score_oferta (server.py lineas 1891-1899). */
    public function score_oferta($texto_ocr, $nombre_oferta) {
        $ref_tokens = $this->tokens_significativos($nombre_oferta);
        if (empty($ref_tokens)) {
            return 0.0;
        }
        $ocr_tokens = $this->tokens_significativos($texto_ocr);
        $encontrados = 0;
        foreach ($ref_tokens as $rt) {
            if ($this->coincide_token($ocr_tokens, $rt)) {
                $encontrados++;
            }
        }
        return $encontrados / count($ref_tokens);
    }

    /**
     * Puerto de _mejor_oferta (server.py lineas 1905-1916).
     * @return array{0: ?string, 1: float} [nombre_oferta_o_null, score]
     */
    public function mejor_oferta($texto_ocr, array $ofertas_ref) {
        $mejor_nombre = null;
        $mejor_score = 0.0;
        foreach ($ofertas_ref as $oferta) {
            $score = $this->score_oferta($texto_ocr, $oferta);
            if ($score > $mejor_score) {
                $mejor_score = $score;
                $mejor_nombre = $oferta;
            }
        }
        if ($mejor_score < self::UMBRAL_SCORE_OFERTA) {
            return [null, $mejor_score];
        }
        return [$mejor_nombre, $mejor_score];
    }

    /** Puerto de _tokens_tela (server.py lineas 1341-1343). */
    public function tokens_tela($texto) {
        $palabras = preg_split('/\s+/', trim(str_replace('+', ' ', mb_strtolower((string) $texto, 'UTF-8'))));
        $tokens = [];
        foreach ($palabras as $p) {
            if ($p === '') {
                continue;
            }
            $sin_signos = rtrim($p, '%');
            if (ctype_digit(str_replace('.', '', $sin_signos))) {
                continue;
            }
            $tokens[trim($p, "%.,")] = true;
        }
        return array_keys($tokens);
    }

    /** Puerto de _familia_silueta (server.py lineas 1346-1350). */
    public function familia_silueta($valor) {
        $valor = mb_strtolower(trim((string) $valor), 'UTF-8');
        foreach (self::FAMILIAS_SILUETA as $familia) {
            if (in_array($valor, $familia, true)) {
                return $familia;
            }
        }
        return null;
    }

    /**
     * Puerto de _variantes_palabra (server.py lineas 2183-2201): aplica
     * sinonimo si existe, y genera variantes de plural/genero para CADA
     * variante ya generada (no solo la base).
     */
    public function variantes_palabra($token) {
        $variantes = [$token];
        if (isset(self::SINONIMOS_PRODUCTO[$token])) {
            $variantes[] = self::SINONIMOS_PRODUCTO[$token];
        }
        $resultado = $variantes;
        foreach ($variantes as $v) {
            if (mb_substr($v, -1) === 'S' && mb_strlen($v) >= 4) {
                $resultado[] = mb_substr($v, 0, -1);
            }
            if (in_array(mb_substr($v, -1), ['A', 'O'], true) && mb_strlen($v) >= 5) {
                $resultado[] = mb_substr($v, 0, -1);
            }
        }
        return array_values(array_unique($resultado));
    }

    /** Puerto de _coincide_token_texto_libre (server.py lineas 2203-2208). */
    public function coincide_token_texto_libre(array $ocr_tokens, $ref_token) {
        if ($this->coincide_token($ocr_tokens, $ref_token)) {
            return true;
        }
        $variantes_ref = $this->variantes_palabra($ref_token);
        foreach ($ocr_tokens as $ocr_token) {
            $variantes_ocr = $this->variantes_palabra($ocr_token);
            if (array_intersect($variantes_ref, $variantes_ocr)) {
                return true;
            }
        }
        return false;
    }

    /** Puerto de _score_texto (server.py lineas 2210-2244). */
    public function score_texto($texto_principal, $texto_secundario, $texto_catalogo) {
        $tokens_catalogo = $this->tokens_significativos($texto_catalogo);

        $fraccion = function ($texto) use ($tokens_catalogo) {
            $tokens = $this->tokens_significativos($texto);
            if (empty($tokens)) {
                return null;
            }
            $encontrados = 0;
            foreach ($tokens as $t) {
                if ($this->coincide_token_texto_libre($tokens_catalogo, $t)) {
                    $encontrados++;
                }
            }
            return $encontrados / count($tokens);
        };

        $frac_principal = $fraccion($texto_principal);
        $frac_secundario = $fraccion($texto_secundario);

        if ($frac_principal === null) {
            return $frac_secundario ?? 0.0;
        }
        if ($frac_secundario === null) {
            return $frac_principal;
        }

        $combinado = 0.65 * $frac_principal + 0.35 * $frac_secundario;

        $tokens_secundario = $this->tokens_significativos($texto_secundario);
        if ($frac_secundario == 0.0 && count($tokens_secundario) >= 2) {
            $combinado *= 0.3;
        }
        return $combinado;
    }

    /** Puerto de _anio_de_campana (server.py lineas 1738-1748). */
    public function anio_de_campana($campana) {
        if (preg_match('/(20\d{2})/', (string) $campana, $m)) {
            return (int) $m[1];
        }
        return (int) gmdate('Y');
    }

    /**
     * Puerto de _candidato_coincide_categoria (server.py lineas 2170-2175).
     */
    public function candidato_coincide_categoria($categoria_captura, $seccion_pagina) {
        $categoria_norm = mb_strtolower(trim($this->sin_acentos((string) $categoria_captura)), 'UTF-8');
        if (!isset(self::CATEGORIA_VD_A_SECCION[$categoria_norm]) || $seccion_pagina === null) {
            return true;
        }
        $seccion_norm = mb_strtoupper($this->sin_acentos((string) $seccion_pagina), 'UTF-8');
        foreach (self::CATEGORIA_VD_A_SECCION[$categoria_norm] as $palabra) {
            if (mb_strpos($seccion_norm, $palabra) !== false) {
                return true;
            }
        }
        return false;
    }

    // Letras que el OCR del servidor pone en lugar de digitos dentro de un
    // codigo ("CÓD. 3738A3" es 373843, pag. 158).
    const CONFUSION_DIGITO = ['A' => '4', 'O' => '0', 'I' => '1', 'L' => '1', 'S' => '5', 'B' => '8', 'Z' => '2', 'G' => '6'];

    /**
     * Codigo de producto ya limpio (limpiar_palabra) o null. Acepta el
     * formato normal (CODIGO_RE) y, si no, un codigo que empieza con
     * digito y trae alguna letra confundida por el OCR, que se traduce
     * a su digito. Se exigen 4+ digitos reales para no convertir una
     * palabra cualquiera en codigo.
     */
    public function codigo_tolerante($token) {
        if (preg_match(self::CODIGO_RE, $token)) {
            return $token;
        }
        if (preg_match('/^\d[0-9AOILSBZG]{4,6}$/', $token) && preg_match_all('/\d/', $token) >= 4) {
            $traducido = strtr($token, self::CONFUSION_DIGITO);
            if (preg_match('/^\d{5,7}$/', $traducido)) {
                return $traducido;
            }
        }
        return null;
    }

    /**
     * Puerto de _anclas_producto (server.py lineas 1935-1955): busca
     * "COD. NNNNN" palabra por palabra en $datos (shape de
     * Ocr_helper::datos_ocr) y devuelve el centro (x,y) de cada codigo.
     */
    public function anclas_producto(array $datos) {
        $palabras = array_map([$this, 'limpiar_palabra'], $datos['text']);
        $anclas = [];
        $n = count($palabras);
        for ($i = 0; $i < $n; $i++) {
            $palabra = $palabras[$i];
            if (mb_strpos($palabra, 'COD') === 0 && mb_strlen($palabra) <= 5) {
                $inicio = $i + 1;
            } elseif ($palabra === 'CO' && ($palabras[$i + 1] ?? '') === 'D') {
                // El OCR del servidor (tesseract 3.04) parte "CÓD." en dos:
                // "có D." - sin esto la pagina entera quedaba sin productos
                // (pag. 158: billetera y reloj femenino Brizza).
                $inicio = $i + 2;
            } else {
                continue;
            }
            for ($j = $inicio; $j < min($inicio + 2, $n); $j++) {
                $codigo = $this->codigo_tolerante($palabras[$j]);
                if ($codigo !== null) {
                    $anclas[] = [
                        'codigo' => $codigo,
                        'x' => $datos['left'][$j] + $datos['width'][$j] / 2,
                        'y' => $datos['top'][$j] + $datos['height'][$j] / 2,
                    ];
                    break;
                }
            }
        }
        return $anclas;
    }

    /**
     * Puerto de _anclas_producto_retail (server.py lineas 1961-1977):
     * "Nombre Ref.RNNNN". Cubre dos casos:
     * 1. El OCR junta "Ref.R1411" en un solo token al limpiar el punto
     *    (caso original del Python).
     * 2. El OCR separa "Ref." y "R1411" en DOS tokens (kerning ancho o
     *    espacio real en el render, muy comun en texto chico/claro sobre
     *    foto) - sin esto esos casos no se detectaban nunca. Misma
     *    estrategia de dos tokens que ya usa anclas_producto() con
     *    "COD."/codigo. Tolera ademas que el OCR lea "Ref." como "ReÍ."
     *    (confusion real, muy chica esta letra, entre "f" e "i/í" en esta
     *    fuente) - sin esto esos productos ni generaban ancla, y todo su
     *    texto (incluido su propio codigo) terminaba absorbido por el
     *    producto vecino en la asignacion por cercania.
     */
    public function anclas_producto_retail(array $datos) {
        $anclas = [];
        $n = count($datos['text']);
        for ($i = 0; $i < $n; $i++) {
            $limpio = $this->limpiar_palabra($datos['text'][$i]);
            // El OCR del servidor (tesseract 3.04) pega el numero del
            // producto a la referencia: "1.Ref.R6817" -> "1REFR6817" (caso
            // real, C-10 pag. 34, 31 paginas sin productos). Se quita ese
            // numero delante (1-2 digitos, o "A"/"L"/"LO" mal leidos por
            // 4/1) antes de exigir que el patron empiece al principio.
            $limpio = preg_replace('/^(?:\d{1,2}|LO|[AL])(?=RE[FI])/', '', $limpio);
            // Antes exigia que TODO el token limpio fuera exactamente el
            // patron de referencia ($m[0] === $limpio) - caso real que se
            // perdia: "Ref.R4874" leido por el OCR como "Ref.R487lo" (el
            // ultimo digito confundido con 2 letras), que limpiar_palabra
            // deja como "REFR487LO" - el patron matchea "REFR487" pero el
            // "LO" sobrante rompia la igualdad exacta, asi que ese
            // producto nunca generaba ancla y se perdia de homologacion.
            // Ahora se tolera que sobren hasta 2 caracteres al final (el
            // caso real visto es "LO", 2 letras) - se sigue exigiendo que
            // el patron empiece justo al principio del token, para no
            // aceptar un codigo de referencia escondido en medio de un
            // texto largo cualquiera.
            if (preg_match(self::REF_RE, $limpio, $m)
                && strpos($limpio, $m[0]) === 0
                && mb_strlen($limpio) - mb_strlen($m[0]) <= 2) {
                $anclas[] = [
                    'codigo' => $m[1],
                    'x' => $datos['left'][$i] + $datos['width'][$i] / 2,
                    'y' => $datos['top'][$i] + $datos['height'][$i] / 2,
                ];
                continue;
            }
            if (preg_match('/^RE[FI]?$/', $limpio)) {
                for ($j = $i + 1; $j < min($i + 3, $n); $j++) {
                    $siguiente = $this->limpiar_palabra($datos['text'][$j]);
                    // Misma tolerancia que arriba, para "Ref." y el
                    // numero en tokens separados.
                    if (preg_match('/^R?M?(\d{3,})[A-Z]{0,2}$/', $siguiente, $m2)) {
                        // Se ancla en la posicion de "Ref." (token $i), no
                        // en la del numero (token $j): el numero suele
                        // quedar en el extremo derecho de la etiqueta del
                        // producto, mas cerca del producto VECINO que del
                        // propio - confirmado en produccion (el nombre del
                        // producto quedaba asignado al vecino de al lado
                        // por la asignacion a la ancla mas cercana).
                        $anclas[] = [
                            'codigo' => $m2[1],
                            'x' => $datos['left'][$i] + $datos['width'][$i] / 2,
                            'y' => $datos['top'][$i] + $datos['height'][$i] / 2,
                        ];
                        break;
                    }
                }
            }
        }
        return $anclas;
    }

    /** Puerto de _ocurrencias_token (server.py lineas 1980-1992). */
    public function ocurrencias_token(array $datos, $token) {
        $ocurrencias = [];
        $n = count($datos['text']);
        for ($i = 0; $i < $n; $i++) {
            $palabra = $this->limpiar_palabra($datos['text'][$i]);
            if ($palabra !== '' && $this->coincide_token([$palabra], $token)) {
                $ocurrencias[] = [
                    'x' => $datos['left'][$i] + $datos['width'][$i] / 2,
                    'y' => $datos['top'][$i] + $datos['height'][$i] / 2,
                ];
            }
        }
        return $ocurrencias;
    }

    /** Puerto de _producto_mas_cercano (server.py lineas 1995-1998). */
    public function producto_mas_cercano(array $anclas, $x, $y) {
        if (!$anclas) {
            return null;
        }
        $mejor = null;
        $mejor_dist = null;
        foreach ($anclas as $a) {
            $dist = ($a['x'] - $x) ** 2 + ($a['y'] - $y) ** 2;
            if ($mejor_dist === null || $dist < $mejor_dist) {
                $mejor_dist = $dist;
                $mejor = $a['codigo'];
            }
        }
        return $mejor;
    }

    /**
     * Puerto de _detectar_ofertas_en_pagina (server.py lineas 2001-2031).
     * $ofertas_ref: array de objetos/arrays con propiedad nombre_oferta.
     */
    public function detectar_ofertas_en_pagina(array $datos, array $ofertas_ref) {
        $anclas = $this->anclas_producto($datos);
        $resultados = [];
        foreach ($ofertas_ref as $ref) {
            $nombre_oferta = is_array($ref) ? $ref['nombre_oferta'] : $ref->nombre_oferta;
            $ref_tokens = $this->tokens_significativos($nombre_oferta);
            if (!$ref_tokens) {
                continue;
            }
            $ocr_tokens = $this->tokens_significativos(implode(' ', $datos['text']));
            $encontrados = array_values(array_filter($ref_tokens, fn($t) => $this->coincide_token($ocr_tokens, $t)));
            $score = count($encontrados) / count($ref_tokens);
            if ($score < self::UMBRAL_SCORE_OFERTA) {
                continue;
            }
            $posiciones = [];
            foreach ($encontrados as $t) {
                foreach ($this->ocurrencias_token($datos, $t) as $p) {
                    $posiciones[] = $p;
                }
            }
            if (!$posiciones) {
                continue;
            }
            if (!$anclas) {
                $resultados[] = ['oferta' => $nombre_oferta, 'score' => $score, 'producto_codigo' => null];
                continue;
            }
            $codigos_vistos = [];
            foreach ($posiciones as $pos) {
                $codigo = $this->producto_mas_cercano($anclas, $pos['x'], $pos['y']);
                if (!in_array($codigo, $codigos_vistos, true)) {
                    $codigos_vistos[] = $codigo;
                    $resultados[] = ['oferta' => $nombre_oferta, 'score' => $score, 'producto_codigo' => $codigo];
                }
            }
        }
        return $resultados;
    }

    /** Puerto de _seccion_de_pagina (server.py lineas 2044-2058). */
    public function seccion_de_pagina(array $datos, $alto_pagina) {
        $umbral_y = $alto_pagina * 0.92;
        $palabras = [];
        $n = count($datos['text']);
        for ($i = 0; $i < $n; $i++) {
            $t = trim($datos['text'][$i]);
            if ($t !== '' && $datos['top'][$i] >= $umbral_y && preg_match('/^\p{L}+$/u', $t) && $t === mb_strtoupper($t, 'UTF-8') && mb_strlen($t) >= 3) {
                $palabras[] = $t;
            }
        }
        return $palabras ? implode(' ', $palabras) : null;
    }

    /**
     * Adaptado de _indexar_pagina_productos (server.py lineas 2061-2123):
     * agrupa el texto OCR de la pagina por producto.
     *
     * El Python original (y la primera version de este port) usaba una
     * ventana rectangular con margenes fijos por ancla, recortada contra
     * los vecinos - pero el recorte solo llega hasta la LINEA del codigo
     * del vecino, no hasta el final real de su bloque de texto (sus
     * propias viñetas/descripcion quedan DESPUES de su codigo, en el
     * hueco entre dos anclas, y terminaban colandose en la ventana del
     * producto siguiente). Confirmado en produccion: paginas con
     * productos muy juntos (varios por fila, o descripciones largas
     * entre codigos) mezclaban texto de 2-3 productos distintos en un
     * solo texto_cercano, perdiendo la palabra clave del producto real
     * (ej. "CROP" de "Crop Top") en el proceso.
     *
     * Reemplazado por asignacion a la ancla MAS CERCANA (particion tipo
     * Voronoi): cada palabra de la pagina se asigna al codigo de
     * producto cuyo centro este mas cerca, reutilizando la misma formula
     * de distancia que ya usa producto_mas_cercano() (detectar-ofertas).
     * Sin ventanas ni margenes que ajustar a mano - separa bien
     * productos apilados, en fila, o cualquier mezcla de los dos en la
     * misma pagina.
     */
    public function indexar_pagina_productos(array $datos, $alto_pagina) {
        $anclas = array_merge($this->anclas_producto($datos), $this->anclas_producto_retail($datos));
        if (!$anclas) {
            return [];
        }
        $seccion = $this->seccion_de_pagina($datos, $alto_pagina);
        $n = count($datos['text']);

        // Agrupar palabras en "lineas" visuales (centro Y a menos de la
        // mitad de su alto de diferencia) ANTES de asignar por
        // cercania, y asignar la LINEA COMPLETA a la ancla mas cercana
        // a su centro - en vez de asignar cada palabra por separado.
        // Confirmado en produccion (pagina con 2 productos lado a lado,
        // variantes de color de un mismo estilo, compartiendo una sola
        // linea de descripcion de tela impresa entre ambos): con
        // asignacion por palabra, esa linea quedaba partida al medio
        // entre las 2 anclas vecinas ("poliester" para un producto,
        // "con spandex" para el de al lado), y NINGUNO de los dos
        // quedaba con la descripcion completa. Agrupando por linea, la
        // oracion entera va a UN solo producto (el mas cercano a su
        // centro) - el otro se queda sin esa linea, pero no con un
        // fragmento roto.
        $indices_por_top = range(0, $n - 1);
        usort($indices_por_top, fn($a, $b) => $datos['top'][$a] <=> $datos['top'][$b]);
        $lineas = [];
        foreach ($indices_por_top as $i) {
            if (trim($datos['text'][$i]) === '') {
                continue;
            }
            $wy = $datos['top'][$i] + $datos['height'][$i] / 2;
            $tolerancia = max(6, $datos['height'][$i] / 2);
            $linea_encontrada = null;
            foreach ($lineas as $li => $linea) {
                if (abs($linea['y'] - $wy) <= $tolerancia) {
                    $linea_encontrada = $li;
                    break;
                }
            }
            if ($linea_encontrada === null) {
                $lineas[] = ['idx' => [$i], 'y' => $wy];
            } else {
                $lineas[$linea_encontrada]['idx'][] = $i;
                $suma_y = 0;
                foreach ($lineas[$linea_encontrada]['idx'] as $j) {
                    $suma_y += $datos['top'][$j] + $datos['height'][$j] / 2;
                }
                $lineas[$linea_encontrada]['y'] = $suma_y / count($lineas[$linea_encontrada]['idx']);
            }
        }

        $cercanos_por_codigo = [];
        foreach ($anclas as $a) {
            $cercanos_por_codigo[$a['codigo']] = [];
        }
        foreach ($lineas as $linea) {
            $suma_x = 0;
            $suma_y = 0;
            $cnt = count($linea['idx']);
            foreach ($linea['idx'] as $i) {
                $suma_x += $datos['left'][$i] + $datos['width'][$i] / 2;
                $suma_y += $datos['top'][$i] + $datos['height'][$i] / 2;
            }
            $codigo = $this->producto_mas_cercano($anclas, $suma_x / $cnt, $suma_y / $cnt);
            // Orden de lectura izquierda-a-derecha dentro de la linea.
            $idx_ordenados = $linea['idx'];
            usort($idx_ordenados, fn($a, $b) => $datos['left'][$a] <=> $datos['left'][$b]);
            foreach ($idx_ordenados as $i) {
                $cercanos_por_codigo[$codigo][] = trim($datos['text'][$i]);
            }
        }

        $resultados = [];
        foreach ($anclas as $ancla) {
            $texto_cercano = implode(' ', $cercanos_por_codigo[$ancla['codigo']]);
            $precio = null;
            if (preg_match(self::PRECIO_RE, mb_strtoupper($this->sin_acentos($texto_cercano), 'UTF-8'), $m)) {
                $precio = (float) ($m[1] . '.' . $m[2]);
            }
            $contado = $this->precio_contado_cuotas($texto_cercano);
            if ($contado !== null) {
                $precio = $contado;
            }
            $resultados[] = [
                'producto_codigo' => $ancla['codigo'],
                'texto_cercano' => mb_substr($texto_cercano, 0, 500),
                'precio' => $precio,
                'x' => $ancla['x'],
                'y' => $ancla['y'],
                'seccion' => $seccion,
            ];
        }

        // "Precio compartido" (ver PRECIO_COMPARTIDO_RE): la asignacion
        // por linea-mas-cercana le da esa linea de precio a la ancla
        // geometricamente mas cerca de ella - el otro producto de la
        // pareja/combo se queda sin precio aunque el catalogo diga que
        // cuestan lo mismo. Solo se aplica a los productos que
        // quedaron SIN precio propio (no pisa un precio ya detectado).
        if (array_filter($resultados, fn($r) => $r['precio'] === null)) {
            // Texto de la pagina completa en orden de lectura real: por
            // LINEA (de arriba a abajo, ya agrupadas mas arriba) y
            // dentro de cada linea de izquierda a derecha - un simple
            // sort por 'top' NO alcanza (palabras de una misma fila con
            // 'top' parecido pueden quedar en cualquier orden horizontal,
            // ej. "209.99 BS." en vez de "BS. 209.99", rompiendo
            // PRECIO_COMPARTIDO_RE).
            $texto_pagina_lineas = [];
            foreach ($lineas as $linea) {
                $idx_linea = $linea['idx'];
                usort($idx_linea, fn($a, $b) => $datos['left'][$a] <=> $datos['left'][$b]);
                foreach ($idx_linea as $i) {
                    $texto_pagina_lineas[] = trim($datos['text'][$i]);
                }
            }
            $texto_pagina = implode(' ', array_filter($texto_pagina_lineas));
            $texto_pagina_norm = mb_strtoupper($this->sin_acentos($texto_pagina), 'UTF-8');
            if (preg_match(self::PRECIO_COMPARTIDO_RE, $texto_pagina_norm, $m)) {
                $precio_compartido = (float) ($m[1] . '.' . $m[2]);
                // No repartir ese precio a CUALQUIER producto sin precio
                // de la pagina (ej. una referencia "disponible en la
                // Pág. 42" que solo se menciona de pasada, mucho mas
                // abajo, NO es parte del combo). Solo se lo damos al
                // vecino INMEDIATO (siguiente hacia abajo) del producto
                // que ya tiene ese mismo precio detectado por su cuenta
                // (el que de verdad absorbio la linea "Bs. X" del
                // combo) - asi calza exactamente con el patron real
                // "1. Ref.X / 2. Ref.Y" comparten precio, sin alcanzar
                // productos no relacionados mas lejos en la pagina.
                $ordenados = $resultados;
                usort($ordenados, fn($a, $b) => $a['y'] <=> $b['y']);
                foreach ($ordenados as $pos => $r) {
                    if ($r['precio'] === $precio_compartido && isset($ordenados[$pos + 1])
                        && $ordenados[$pos + 1]['precio'] === null) {
                        $codigo_vecino = $ordenados[$pos + 1]['producto_codigo'];
                        foreach ($resultados as &$rr) {
                            if ($rr['producto_codigo'] === $codigo_vecino) {
                                $rr['precio'] = $precio_compartido;
                            }
                        }
                        unset($rr);
                    }
                }
            }
        }

        return $resultados;
    }

    /**
     * Puerto de _texto_mezclado (server.py lineas 2150-2167), AJUSTADO.
     * Antes, 2+ codigos de referencia o 2+ numeros de item ("1.", "2.")
     * en el mismo texto_cercano ya bastaba para marcarlo "mezclado" (de
     * 2+ productos sin relacion) y excluirlo de las sugerencias de
     * homologacion. Pero las paginas "combo" (2-5 variantes de color
     * comparten UN solo precio, ej. "Blusas... 1. Ref.R4272 2.
     * Ref.R6312") TAMBIEN tienen 2+ referencias y 2+ numeros de item
     * sin ser texto realmente mezclado - confirmado con un caso real
     * (SKU 4272, pagina 40) que quedaba oculto de las sugerencias por
     * esto, siendo la prenda correcta.
     *
     * La señal confiable de mezcla real (2 productos sin relacion cuyo
     * texto OCR se junto) es tener 2+ PRECIOS DISTINTOS: un combo
     * legitimo comparte un solo precio para todas sus referencias; la
     * mezcla real trae el precio de CADA producto por separado.
     */
    /**
     * Precio de CONTADO (1 cuota = precio total) de un producto "PAGO A
     * CUOTAS" (ver CUOTA_RE). Reglas, probadas contra los productos en
     * cuotas de los catalogos C17 2026 y C01 2027:
     * - Se ignora el "P. Regular Bs. X" (precio tachado de oferta, ej.
     *   parrilla A43982: contado 399.99, P. Regular 549.99).
     * - Si hay una pareja "cuota x 2 = contado" (ej. 299.99 / 599.99), el
     *   contado es el mayor de la pareja - aunque el texto traiga ademas
     *   el precio de un producto vecino (ej. chaleco R6775 junto a una
     *   camisa de 329.99).
     * - Si no hay pareja pero hay exactamente 2 precios, el mayor (el OCR
     *   a veces lee mal la cuota: "549.99" en vez de "349.99" junto a
     *   "699.99").
     * - Si hay 1 solo precio, ese.
     * Un numero sin separador decimal de 4+ cifras ("Bs. 59999") se lee
     * con las 2 ultimas cifras como centavos (los precios del catalogo
     * siempre llevan centavos). Devuelve null si el texto no es de cuotas
     * o el caso es ambiguo - el llamador se queda con el precio normal.
     */
    public function precio_contado_cuotas($texto_cercano) {
        if ($texto_cercano === null || !preg_match(self::CUOTA_RE, $texto_cercano)) {
            return null;
        }
        $texto = mb_strtoupper($this->sin_acentos($texto_cercano), 'UTF-8');
        $texto = preg_replace('/(P\.?\s*)?REGUL\p{L}*\s*B?S\.?\s*\d+(?:[.,\s]\d{2})?/iu', ' ', $texto);
        if (!preg_match_all(self::PRECIO_CUOTA_RE, $texto, $m, PREG_SET_ORDER)) {
            return null;
        }
        $precios = [];
        foreach ($m as $p) {
            if (isset($p[2]) && $p[2] !== '') {
                $valor = (float) ($p[1] . '.' . $p[2]);
            } elseif (strlen($p[1]) >= 4) {
                $valor = (float) (substr($p[1], 0, -2) . '.' . substr($p[1], -2));
            } else {
                continue;
            }
            if ($valor > 0) {
                $precios[(string) $valor] = $valor;
            }
        }
        $precios = array_values($precios);
        rsort($precios);
        foreach ($precios as $total) {
            foreach ($precios as $cuota) {
                if ($cuota < $total && abs($total - 2 * $cuota) <= 1.0) {
                    return $total;
                }
            }
        }
        if (count($precios) === 2 || count($precios) === 1) {
            return $precios[0];
        }
        return null;
    }

    public function texto_mezclado($texto_cercano) {
        if ($texto_cercano === null) {
            return false;
        }
        $es_cuotas = (bool) preg_match(self::CUOTA_RE, $texto_cercano);
        // El precio "P. Regular Bs. X" (precio tachado de una oferta) es
        // del MISMO producto - antes contaba como segundo precio y el
        // producto se descartaba como "mezclado" (confirmado: Reloj
        // femenino Brizza 373843, "Bs. 229.99 P. Regular Bs. 299.99").
        $texto_cercano = preg_replace('/(P\.?\s*)?REGUL\p{L}*\s*B?S\.?\s*\d+(?:[.,\s]\d{2})?/iu', ' ', $texto_cercano);
        preg_match_all(self::PRECIO_RE, $texto_cercano, $m_precio);
        $precios = array_unique($m_precio[0]);

        // Producto "PAGO A CUOTAS": el valor de la cuota (la mitad del
        // contado) es del MISMO producto - no cuenta como segundo precio.
        // Si aun asi quedan 2+ precios, si es texto mezclado (ej. pagina
        // de 3 forros de sofa donde solo uno va en cuotas).
        if ($es_cuotas && count($m_precio[1]) >= 2) {
            $valores = [];
            foreach ($m_precio[1] as $i => $entero) {
                $valores[(string) (float) ($entero . '.' . $m_precio[2][$i])] = (float) ($entero . '.' . $m_precio[2][$i]);
            }
            $sin_cuota = array_filter($valores, function ($v) use ($valores) {
                foreach ($valores as $w) {
                    if ($w > $v && abs($w - 2 * $v) <= 1.0) {
                        return false;
                    }
                }
                return true;
            });
            return count($sin_cuota) >= 2;
        }

        return count($precios) >= 2;
    }

    // Palabras de categoria de prenda reconocidas en el texto OCR
    // cercano a un producto, para armar una descripcion minima (nombre
    // + codigo) en vez de mostrar el bloque de texto OCR completo.
    // Pedido explicito: "SOLO muestra NOMBRE de producto y codigo, ya
    // no mas" - el intento anterior (limpiar el texto quitando ruido)
    // seguia mostrando demasiado texto de fondo (talla, tejido, etc.).
    // Ampliada revisando las 444 paginas ya indexadas del catalogo real
    // (BOL202610NAL): Camibuzo, Panty, Buzo y Leggins aparecen varias
    // veces cada una y antes caian todas en el generico "Producto".
    // "Reloj" se agrego para Venta Directa (mismo metodo, texto_cercano
    // de cata_prod) - el nombre de la constante quedo de cuando esto
    // era solo para prendas de Retail, pero la deteccion es generica.
    const CATEGORIAS_PRENDA = [
        'Blusa', 'Blusón', 'Vestido', 'Camiseta', 'Camisa', 'Polo', 'Crop Top',
        'Jean', 'Short', 'Bermuda', 'Falda', 'Pantalon', 'Twin Set', 'Conjunto',
        'Polera', 'Chaqueta', 'Saco', 'Sueter', 'Chompa', 'Enterizo',
        'Overol', 'Body', 'Camibuzo', 'Buzo', 'Panty', 'Leggins',
        'Bustier', 'Babydoll', 'Reloj',
    ];

    // Palabras que NUNCA son parte del nombre/marca de un producto,
    // aunque aparezcan justo despues de la categoria (talla, "Ref.",
    // "Bs.", "COD.", conectores y texto de tejido/silueta genericos) -
    // usadas por _nombre_extra() para saber donde cortar. Sin la
    // segunda mitad (conectores/tejido), volvia el problema original
    // que esto fue creado para evitar: "Blusa interna en tejido",
    // "Blusa en tejido de", "Blusas LA QUE ELIJAS" en vez de solo
    // "Blusa" - confirmado con casos reales. Ver descripcion_minima().
    const PALABRAS_CORTE_NOMBRE = [
        'REF', 'BS', 'COD', 'CÓD', 'CODIGO', 'CÓDIGO',
        'S', 'M', 'L', 'XL', 'XS', 'XXL', 'P', 'G',
        'EN', 'DE', 'LA', 'EL', 'LOS', 'LAS', 'QUE', 'ELIJAS', 'ELIGE',
        'CON', 'PARA', 'SIN', 'POR', 'CADA', 'UNA', 'UNO', 'MAS', 'MÁS',
        'INTERNA', 'INTERNO', 'INTERIOR', 'EXTERIOR',
        'TEJIDO', 'PUNTO', 'PLANO', 'DOBLE', 'PESADO', 'LIVIANO', 'GRUESO',
        'FINO', 'ACANALADO', 'TIPO',
        'SILUETA', 'AJUSTADA', 'AJUSTADO', 'SEMIAJUSTADA', 'SEMIAJUSTADO',
        'SUELTA', 'SUELTO', 'ENTALLADA', 'ENTALLADO',
        'POLIESTER', 'ALGODON', 'SPANDEX', 'NYLON', 'ELASTANO', 'LYCRA', 'VISCOSA',
    ];

    /**
     * Descripcion MINIMA de un candidato de homologacion: nombre de la
     * prenda/producto (Blusa/Vestido/Reloj/etc., detectado en el texto
     * OCR cercano al codigo) + hasta 3 palabras siguientes que parezcan
     * parte del nombre real (ej. "Reloj femenino Niki", "Reloj Festa")
     * + el codigo mismo - nada de texto de tejido/talla/precio.
     * $codigo es el producto_codigo ya conocido (no hace falta sacarlo
     * del texto OCR, evita mostrar un codigo mal leido).
     *
     * Antes solo devolvia la palabra de categoria sola ("Reloj"), a
     * pedido explicito de "SOLO nombre y codigo" para evitar el ruido
     * de OCR de ropa (tallas, tejido, precio mezclados). Pero para
     * productos con nombre/marca propio (relojes: "Niki", "Festa",
     * "Azzul") esa misma regla ocultaba informacion util y real - con
     * varios relojes indexados, todos se veian igual ("Reloj - Ref.
     * X"), sin forma de diferenciarlos. Se agrega la extension SOLO
     * mientras las palabras siguientes sean alfabeticas y no esten en
     * PALABRAS_CORTE_NOMBRE - se detiene apenas aparece talla/precio/
     * codigo, para no repetir el problema original.
     */
    public function descripcion_minima($texto_cercano, $codigo) {
        $nombre = null;
        if ($texto_cercano !== null) {
            foreach (self::CATEGORIAS_PRENDA as $categoria) {
                // "s?" al final: el catalogo real a veces titula la
                // seccion en plural ("Camibuzos", "Pantys", "Buzos",
                // "Blusas") en vez de repetir el nombre en singular
                // junto a cada Ref. - sin esto, esos productos caian en
                // el generico "Producto" aunque la categoria si estaba
                // en la lista.
                if (preg_match('/\b' . preg_quote($categoria, '/') . 's?\b/iu', $texto_cercano, $m, PREG_OFFSET_CAPTURE)) {
                    $fin = $m[0][1] + strlen($m[0][0]);
                    $nombre = trim($m[0][0]) . $this->_nombre_extra(substr($texto_cercano, $fin));
                    break;
                }
            }
        }
        $nombre = $nombre ?? 'Producto';
        return $codigo ? "{$nombre} - Ref. {$codigo}" : $nombre;
    }

    // Palabras que cortan un titulo de producto ("3. Bolso femenino
    // Loriet Bs. 449.99 P. Regular...") - ver nombre_producto().
    const CORTE_TITULO = ['BS', 'P', 'REF', 'COD', 'REGULAR', 'OFERTA', 'NUEVO', 'NUEVOS'];

    /**
     * Nombre real del producto tal como sale impreso en el catalogo
     * ("Bolso femenino Loriet", "Billetera femenina Brizza", "Reloj
     * Festa") para productos que NO son ropa y no estan en
     * CATEGORIAS_PRENDA - sin ninguna lista fija. Los productos de
     * Venta Directa se imprimen como "N. Titulo ... Bs. precio ...
     * COD. codigo": se juntan todos los titulos "N. Titulo" del texto
     * y todos los "COD. nnn", y al codigo k-esimo le toca el titulo
     * k-esimo (ej. "3. Set reloj mas pulsera 4. Set de billetera COD.
     * 689217 COD. 436968" -> 689217 es el 1ro = "Set reloj mas
     * pulsera"). Devuelve null si no se puede (el llamador cae a
     * descripcion_minima()).
     */
    public function nombre_producto($texto_cercano, $codigo) {
        if (!$texto_cercano || !$codigo) {
            return null;
        }
        // Simbolos sueltos que el OCR mete en medio de un titulo ("4.
        // Billetera = femenina Loriet") lo cortaban a la mitad.
        $texto_cercano = preg_replace('/[=|—_]+/u', ' ', $texto_cercano);
        // Mismas lecturas del OCR del servidor que en anclas_producto():
        // "có D. 129124", "CÓD. 3738A3", "co D. 831.925".
        if (!preg_match_all('/C\s*[OÓ]\s*D\.?\s*(\d[\dA-Za-z.]{3,8})/iu', $texto_cercano, $m_cod, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $codigos_pos = array_map(fn($c) => $c[1], $m_cod[1]);
        $codigos_leidos = array_map(function ($c) {
            $limpio = $this->limpiar_palabra($c[0]);
            return $this->codigo_tolerante($limpio) ?? $limpio;
        }, $m_cod[1]);
        $k = array_search((string) $codigo, $codigos_leidos, true);
        if ($k === false) {
            return null;
        }
        // Numero del titulo: 1-9, o como lo lee mal el OCR del servidor
        // (tesseract 3.04): "A." por "4." y "lo."/"l." por "1." - si no
        // se cuentan, falta un titulo, se corre el emparejamiento y un
        // producto se queda con el nombre del vecino (una cartera salia
        // como "Lentes de sol femenino Brizza", pag. 157).
        if (!preg_match_all('/(?<![\p{L}\d])(?:[1-9]|A|lo|l)\.\s+([\p{L}]+(?:\s+[\p{L}]+){0,4})/u', $texto_cercano, $m_tit, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $titulos = [];
        $titulos_pos = [];
        foreach ($m_tit[1] as [$crudo, $pos_titulo]) {
            $palabras = [];
            foreach (preg_split('/\s+/u', $crudo) as $palabra) {
                if (in_array(mb_strtoupper($this->sin_acentos($palabra), 'UTF-8'), self::CORTE_TITULO, true)) {
                    break;
                }
                $palabras[] = $palabra;
            }
            // Letras sueltas al final son ruido de OCR ("Billetera
            // masculina Azzul O", la "O" era la "P." de "P. Regular").
            while ($palabras && mb_strlen(end($palabras)) === 1) {
                array_pop($palabras);
            }
            // "4. cm" (de "Dimensiones: 21 x 4. cm") no es un titulo: un
            // titulo real empieza con mayuscula y una palabra de 3+ letras.
            // Si se contara, desalinearia el emparejamiento titulo<->codigo.
            if ($palabras && (mb_strlen($palabras[0]) < 3 || !preg_match('/^\p{Lu}/u', $palabras[0]))) {
                continue;
            }
            if ($palabras) {
                $titulos[] = implode(' ', $palabras);
                $titulos_pos[] = $pos_titulo;
            }
        }
        if (!$titulos) {
            return null;
        }
        return $titulos[min($k, count($titulos) - 1)];
    }

    /**
     * Nombre de un producto de Moda impreso justo ANTES de su referencia:
     * "3. Vestido Cuba Ref. R5813 4. Crop Top Ref. R6396" -> para 6396
     * devuelve "Crop Top" (antes salia "Vestido Cuba", el primer nombre de
     * la pagina). Toma las palabras que quedan entre la referencia anterior
     * y la del producto, de atras hacia adelante, hasta el numero del
     * titulo ("4.", que el OCR a veces lee "¿." o "A."). Null si no se puede.
     */
    public function nombre_por_ref($texto_cercano, $codigo) {
        if (!$texto_cercano || $codigo === null || $codigo === '') {
            return null;
        }
        $num = ltrim((string) $codigo, 'RrMm');
        if (!ctype_digit($num)) {
            return null;
        }
        $ref = 'R\s*E\s*[FIÍ1]\s*[.\-]?\s*:?\s*R?\s*M?\s*';
        if (!preg_match('/' . $ref . preg_quote($num, '/') . '(?!\d)/iu', $texto_cercano, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $antes = substr($texto_cercano, 0, $m[0][1]);
        // Se corta en la referencia anterior (la del producto vecino).
        if (preg_match_all('/' . $ref . '\d{3,}/iu', $antes, $mm, PREG_OFFSET_CAPTURE)) {
            $ultima = end($mm[0]);
            $antes = substr($antes, $ultima[1] + strlen($ultima[0]));
        }
        $tokens = preg_split('/\s+/u', trim(preg_replace('/[=|—_]+/u', ' ', $antes)));
        $palabras = [];
        for ($i = count($tokens) - 1; $i >= 0 && count($palabras) < 4; $i--) {
            if (!preg_match('/^\p{L}+$/u', $tokens[$i])) {
                break;
            }
            array_unshift($palabras, $tokens[$i]);
        }
        // Un nombre real empieza con mayuscula y una palabra de 3+ letras.
        while ($palabras && (mb_strlen($palabras[0]) < 3 || !preg_match('/^\p{Lu}/u', $palabras[0]))) {
            array_shift($palabras);
        }
        return $palabras ? implode(' ', $palabras) : null;
    }

    /**
     * Hasta 3 palabras alfabeticas que siguen INMEDIATAMENTE (separadas
     * solo por espacios) a la categoria detectada por descripcion_minima()
     * y que no son talla/precio/codigo - ver PALABRAS_CORTE_NOMBRE.
     */
    private function _nombre_extra($resto) {
        $extra = [];
        // Consume espacios en blanco entre palabras, pero si aparece
        // CUALQUIER otro caracter (numero, punto, "|") antes de la
        // siguiente palabra, ahi mismo se corta - eso significa que la
        // categoria no seguia directo con un nombre, sino con otra cosa
        // (ej. "Blusa Ref.R6844": el "." pegado a "Ref" ya corta).
        while (preg_match('/^\s+([\p{L}]+)/u', $resto, $m)) {
            $palabra_norm = mb_strtoupper($this->sin_acentos($m[1]), 'UTF-8');
            if (in_array($palabra_norm, self::PALABRAS_CORTE_NOMBRE, true) || count($extra) >= 3) {
                break;
            }
            $extra[] = $m[1];
            $resto = mb_substr($resto, mb_strlen($m[0]));
        }
        return $extra ? ' ' . implode(' ', $extra) : '';
    }
}
