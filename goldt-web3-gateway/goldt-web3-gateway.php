<?php
/**
 * Plugin Name: Pasarela Web3 GOLDT (piloto testnet)
 * Description: Pasarela de pago WooCommerce abierta, en BSC Testnet: tokens ISO_f mapeados del ecosistema Y tokens libres que cualquier tienda declara por contrato para recibir en su propia billetera (nadie está obligado a adoptar GOLDT/GOLDVE). REGLA DEL CONSTRUCTOR: las conversiones ISO_f se cotizan SOLO en el canal de precios NO VOLÁTIL del Oráculo (matriz fija por ventana UTC de 24 h, cálculo en el Oráculo), nunca en el mercado en vivo; los tokens libres convierten a la tasa en USD que la tienda declara y que se muestra al cliente antes de pagar. Cada producto elige su moneda base (sin moneda por defecto); cada token ISO_f vale 1:1 con su unidad ISO. Verificación de pagos en cadena por RPC. Solo lectura onchain: nunca custodia claves ni firma. CADENA BASE: BSC — se estudia, desarrolla, prueba y despliega para BSC, con compatibilidad EVM/Ethereum a nivel de código; el proyecto NO se diseña para Ethereum por sus costes de gas y la base no es multichain.
 * Version: 1.8.5
 * Author: Edson Manuel Solorzano Belisario (Ecosistema GOLDVE)
 * Author URI: https://criptoinversiones.net
 * Donate link: https://paypal.me/Edson1usd
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */
if (!defined('ABSPATH')) exit;

define('G3_RPCS', [
    'https://data-seed-prebsc-1-s1.binance.org:8545',
    'https://data-seed-prebsc-2-s1.binance.org:8545',
    'https://bsc-testnet-rpc.publicnode.com',
]);
define('G3_CHAIN_ID', 97);
define('G3_GITHUB_REPO', 'edson1ve/goldt-pay-wordpress');

/**
 * Actualizador nativo contra GitHub (Fase D): este paquete se distribuye SOLO
 * desde el repositorio oficial de GitHub; WordPress consulta sus «releases»
 * para ofrecer actualizaciones, sin pasar por ningún directorio de terceros.
 */
function g3_github_latest() {
    $hit = get_transient('g3_gh_release');
    if (is_array($hit)) return $hit;
    $r = wp_remote_get('https://api.github.com/repos/' . G3_GITHUB_REPO . '/releases/latest', ['timeout' => 15, 'headers' => ['User-Agent' => 'GOLDT-Pay-WordPress']]);
    if (is_wp_error($r)) return null;
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if (!is_array($j) || empty($j['tag_name'])) return null;
    $pkg = $j['zipball_url'] ?? '';
    foreach (($j['assets'] ?? []) as $a) if (substr((string) ($a['name'] ?? ''), -4) === '.zip') $pkg = $a['browser_download_url'];
    $out = ['version' => ltrim((string) $j['tag_name'], 'v'), 'package' => $pkg, 'url' => $j['html_url'] ?? ''];
    set_transient('g3_gh_release', $out, 6 * HOUR_IN_SECONDS);
    return $out;
}
add_filter('site_transient_update_plugins', function ($transient) {
    if (empty($transient->checked)) return $transient;
    $latest = g3_github_latest();
    if (!$latest || !$latest['package']) return $transient;
    $file = plugin_basename(__FILE__);
    $current = get_plugin_data(__FILE__)['Version'] ?? '0';
    if (version_compare($latest['version'], $current, '>')) {
        $transient->response[$file] = (object) ['slug' => 'goldt-web3-gateway', 'plugin' => $file, 'new_version' => $latest['version'], 'package' => $latest['package'], 'url' => $latest['url']];
    }
    return $transient;
});
define('G3_TRANSFER_TOPIC', '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef');

function g3_rpc($method, $params) {
    $body = wp_json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    foreach (G3_RPCS as $rpc) {
        $r = wp_remote_post($rpc, ['headers' => ['Content-Type' => 'application/json'], 'body' => $body, 'timeout' => 25]);
        if (is_wp_error($r)) continue;
        $j = json_decode(wp_remote_retrieve_body($r), true);
        if (isset($j['result'])) return $j['result'];
    }
    return null;
}
function g3_block_number() { $h = g3_rpc('eth_blockNumber', []); return $h ? hexdec($h) : 0; }
/** Monto (con hasta 8 decimales, como lo entrega el Oráculo) a unidades mínimas (wei). */
function g3_to_wei($amount, $decimals = 18) {
    $s = number_format(floatval($amount), 8, '.', '');
    $parts = array_pad(explode('.', $s), 2, '');
    $frac = str_pad(substr($parts[1], 0, $decimals), $decimals, '0');
    $wei = ltrim($parts[0] . $frac, '0');
    return $wei === '' ? '0' : $wei;
}
/** URI de pago EIP-681: cualquier billetera la escanea y abre la transferencia rellenada. */
function g3_payment_uri($tokenAddress, $collector, $amount, $decimals = 18) {
    return 'ethereum:' . $tokenAddress . '@' . G3_CHAIN_ID . '/transfer?address=' . $collector . '&uint256=' . g3_to_wei($amount, $decimals);
}
/** Registro de tokens ISO_f mapeados (contratos del ecosistema). Solo estos se admiten. */
function g3_registry() {
    static $reg = null;
    if ($reg === null) {
        $f = plugin_dir_path(__FILE__) . 'isof-registry.json';
        $reg = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }
    return $reg;
}
/**
 * Cotización del CANAL FIJO NO VOLÁTIL del Oráculo: el cálculo lo hace el Oráculo
 * con su matriz congelada por ventana UTC de 24 h. Esta pasarela jamás cotiza
 * con el mercado en vivo ni calcula tasas localmente (regla del constructor).
 * Devuelve la respuesta del Oráculo o null si el canal no responde (falla cerrada).
 */
function g3_fixed_quote($gateway, $fromIso, $toIso, $amount) {
    $base = $gateway ? ($gateway->get_option('fixed_api') ?: '') : '';
    if (!$base) $base = 'https://oraculo.criptoinversiones.net/api/fixed_rates.php';
    $key = 'g3_fq_' . md5($base . $fromIso . $toIso . $amount . gmdate('Y-m-d'));
    $hit = get_transient($key);
    if (is_array($hit)) return $hit;
    $url = add_query_arg(['mode' => 'quote', 'from' => $fromIso, 'to' => $toIso, 'amount' => $amount], $base);
    $r = wp_remote_get($url, ['timeout' => 20]);
    if (is_wp_error($r)) return null;
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if (!is_array($j) || ($j['status'] ?? '') !== 'success' || ($j['channel'] ?? '') !== 'FIJO_NO_VOLATIL') return null;
    set_transient($key, $j, 300);
    return $j;
}
function g3_eth_call($to, $data) {
    $r = g3_rpc('eth_call', [['to' => $to, 'data' => $data], 'latest']);
    return is_string($r) ? $r : null;
}
function g3_contract_exists($address) {
    $c = g3_rpc('eth_getCode', [$address, 'latest']);
    return is_string($c) && strlen($c) > 2;
}
/** Símbolo y decimales leídos del propio contrato en la cadena (caché de un día). */
function g3_token_chain_meta($address) {
    $key = 'g3_tokmeta_' . strtolower($address);
    $hit = get_transient($key);
    if (is_array($hit)) return $hit;
    $meta = ['symbol' => '', 'decimals' => 18];
    $d = g3_eth_call($address, '0x313ce567');
    if ($d && strlen($d) >= 66) $meta['decimals'] = intval(hexdec(substr($d, -64)));
    $s = g3_eth_call($address, '0x95d89b41');
    if ($s && strlen($s) >= 130) {
        $len = intval(hexdec(substr($s, 66, 64)));
        if ($len > 0 && $len <= 64) {
            $raw = hex2bin(substr($s, 130, $len * 2));
            if ($raw !== false) $meta['symbol'] = trim($raw);
        }
    }
    if ($meta['symbol']) set_transient($key, $meta, DAY_IN_SECONDS);
    return $meta;
}
/**
 * TOKENS LIBRES (v1.7, orden de Edson): cualquier token de la cadena que la
 * tienda declare por contrato para recibir en SU billetera destino, a la tasa
 * en USD que la tienda declara y que se muestra al cliente antes de pagar.
 * La herramienta es abierta: no obliga a nadie a adoptar GOLDT/GOLDVE.
 * Formato del ajuste (JSON): [{"address":"0x…","manual_price_usd":1.0}]
 * (symbol/decimals opcionales: si faltan, se leen del contrato en cadena).
 */
function g3_free_tokens($gateway) {
    $raw = $gateway ? (string) ($gateway->get_option('free_tokens') ?: '') : '';
    $list = json_decode($raw, true);
    if (!is_array($list)) return [];
    $out = [];
    foreach ($list as $t) {
        if (!is_array($t)) continue;
        $addr = (string) ($t['address'] ?? '');
        if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $addr)) continue;
        $price = floatval($t['manual_price_usd'] ?? 0);
        if ($price <= 0) continue;
        $symbol = (string) ($t['symbol'] ?? '');
        $decimals = isset($t['decimals']) ? intval($t['decimals']) : null;
        if (!$symbol || $decimals === null) {
            $cm = g3_token_chain_meta($addr);
            if (!$symbol) $symbol = $cm['symbol'];
            if ($decimals === null) $decimals = $cm['decimals'];
        }
        if (!$symbol) continue;
        $out[] = ['kind' => 'free', 'address' => $addr, 'symbol' => $symbol, 'decimals' => $decimals, 'price_usd' => $price];
    }
    return $out;
}
function g3_free_token_by_address($gateway, $address) {
    foreach (g3_free_tokens($gateway) as $t) if (strcasecmp($t['address'], (string) $address) === 0) return $t;
    return null;
}
/**
 * Monedas de pago aceptadas: las elige el comerciante (campo vacío por defecto,
 * sin moneda obligatoria). Solo se admiten códigos del registro ISO_f mapeado;
 * cualquier otro código se descarta en silencio aquí y se reporta al guardar.
 */
function g3_accepted_tokens($gateway) {
    $raw = $gateway ? ($gateway->get_option('accepted_isos') ?: '') : '';
    $list = json_decode($raw, true);
    if (!is_array($list)) $list = array_filter(array_map('trim', explode(',', (string) $raw)));
    $reg = g3_registry();
    $out = [];
    foreach ($list as $code) {
        $iso = strtoupper((string) $code);
        if (isset($reg[$iso])) $out[] = ['iso' => $iso, 'symbol' => $iso . '_f', 'address' => $reg[$iso]['address'], 'decimals' => intval($reg[$iso]['decimals'] ?? 18)];
    }
    return $out;
}
/**
 * Cotiza un pedido completo: agrupa los importes por la moneda base que cada
 * producto eligió (metadato _g3_base_iso; vacío = sin moneda, y un producto
 * sin moneda base NO se puede cotizar). La base puede ser un ISO_f mapeado
 * (valor «USD») o un token libre declarado (valor «FREE:0x…»).
 * $payTarget: código ISO («USD») o descriptor de token libre (g3_free_tokens).
 * Reglas de conversión (cada tramo guarda su fuente en el pedido):
 *  - ISO_f → ISO_f: SOLO canal fijo no volátil del Oráculo (como siempre).
 *  - Mismo token libre como base y como pago: directo 1:1, sin conversión.
 *  - Con tokens libres de por medio: pivote por USD — el tramo ISO_f usa el
 *    canal fijo hasta/desde USD y el tramo libre usa la tasa declarada por
 *    la tienda (manual_price_usd), mostrada al cliente antes de pagar.
 * Devuelve [monto, cotizaciones] o [null, mensaje_de_error].
 */
function g3_quote_order($gateway, $order, $payTarget) {
    $freeTarget = is_array($payTarget) ? $payTarget : null;
    $payIso = $freeTarget ? null : strtoupper((string) $payTarget);
    $groups = [];
    foreach ($order->get_items() as $item) {
        $rawBase = (string) get_post_meta($item->get_product_id(), '_g3_base_iso', true);
        if (!$rawBase) return [null, 'El producto «' . $item->get_name() . '» no tiene moneda base elegida: el comerciante debe fijarla en la ficha del producto (sin moneda no hay cotización).'];
        if (stripos($rawBase, 'FREE:') === 0) {
            $ft = g3_free_token_by_address($gateway, substr($rawBase, 5));
            if (!$ft) return [null, 'El token libre base del producto «' . $item->get_name() . '» ya no está declarado en los ajustes de la pasarela.'];
            $key = 'FREE:' . strtolower($ft['address']);
            if (!isset($groups[$key])) $groups[$key] = ['kind' => 'free', 'token' => $ft, 'amount' => 0.0];
            $groups[$key]['amount'] += floatval($item->get_total());
        } else {
            $base = strtoupper($rawBase);
            if (!isset(g3_registry()[$base])) return [null, 'La moneda base «' . $base . '» del producto «' . $item->get_name() . '» no es un ISO_f mapeado.'];
            $key = 'ISO:' . $base;
            if (!isset($groups[$key])) $groups[$key] = ['kind' => 'isof', 'iso' => $base, 'amount' => 0.0];
            $groups[$key]['amount'] += floatval($item->get_total());
        }
    }
    if (!$groups) return [null, 'El pedido no tiene importes que cotizar.'];
    // Mismo token libre como base y como pago: directo, sin conversión.
    if ($freeTarget && count($groups) === 1 && isset($groups['FREE:' . strtolower($freeTarget['address'])])) {
        $amt = $groups['FREE:' . strtolower($freeTarget['address'])]['amount'];
        if ($amt <= 0) return [null, 'El pedido no tiene importes que cotizar.'];
        return [$amt, [['from' => $freeTarget['symbol'], 'to' => $freeTarget['symbol'], 'amount_from' => $amt, 'amount_to' => $amt, 'channel' => 'DIRECTO_1_1', 'to_label' => $freeTarget['symbol']]]];
    }
    // ISO_f → ISO_f: canal fijo directo, comportamiento histórico intacto.
    $allIso = true;
    foreach ($groups as $g) if ($g['kind'] !== 'isof') $allIso = false;
    if (!$freeTarget && $allIso) {
        $total = 0.0; $quotes = [];
        foreach ($groups as $g) {
            if ($g['amount'] <= 0) continue;
            $q = g3_fixed_quote($gateway, $g['iso'], $payIso, $g['amount']);
            if (!$q) return [null, 'El canal fijo del Oráculo no pudo cotizar ' . $g['iso'] . ' → ' . $payIso . '_f (sin tasa en la matriz de la ventana o canal no disponible). No se usa mercado en vivo: inténtalo más tarde.'];
            $total += floatval($q['amount_to']);
            $quotes[] = $q;
        }
        return [$total, $quotes];
    }
    // Pivote por USD cuando hay tokens libres de por medio.
    $totalUsd = 0.0; $legs = [];
    foreach ($groups as $g) {
        if ($g['amount'] <= 0) continue;
        if ($g['kind'] === 'isof') {
            $q = g3_fixed_quote($gateway, $g['iso'], 'USD', $g['amount']);
            if (!$q) return [null, 'El canal fijo del Oráculo no pudo cotizar ' . $g['iso'] . ' → USD (sin tasa en la matriz de la ventana o canal no disponible). No se usa mercado en vivo: inténtalo más tarde.'];
            $q['to_label'] = 'USD';
            $legs[] = $q;
            $totalUsd += floatval($q['amount_to']);
        } else {
            $usd = $g['amount'] * floatval($g['token']['price_usd']);
            $legs[] = ['from' => $g['token']['symbol'], 'to' => 'USD', 'amount_from' => $g['amount'], 'amount_to' => $usd, 'channel' => 'TASA_DECLARADA_TIENDA', 'to_label' => 'USD'];
            $totalUsd += $usd;
        }
    }
    if (!$freeTarget) {
        $q = g3_fixed_quote($gateway, 'USD', $payIso, $totalUsd);
        if (!$q) return [null, 'El canal fijo del Oráculo no pudo cotizar USD → ' . $payIso . '_f. No se usa mercado en vivo: inténtalo más tarde.'];
        $legs[] = $q;
        return [floatval($q['amount_to']), $legs];
    }
    $amt = $totalUsd / floatval($freeTarget['price_usd']);
    $legs[] = ['from' => 'USD', 'to' => $freeTarget['symbol'], 'amount_from' => $totalUsd, 'amount_to' => $amt, 'channel' => 'TASA_DECLARADA_TIENDA', 'to_label' => $freeTarget['symbol']];
    return [$amt, $legs];
}

/**
 * Núcleo de verificación POR HASH de transacción (diseño v1.1).
 * Los RPC públicos de BSC Testnet limitan eth_getLogs incluso en ventanas de 1.000 bloques
 * (verificado en vivo), así que escanear registros no es viable: el pagador aporta su hash
 * (MetaMask lo entrega automáticamente; el pago manual lo pega) y el servidor verifica el
 * recibo en cadena: contrato, destinatario, monto, hora del bloque y confirmaciones.
 * Devuelve [estado, detalle].
 */
function g3_verify_order($order, $txid = null) {
    if ($order->get_payment_method() !== 'goldt_web3') return ['no_aplica', ''];
    if ($order->get_status() === 'processing' || $order->get_status() === 'completed') return ['ya_pagado', $order->get_meta('_g3_txid')];
    $expires = intval($order->get_meta('_g3_quote_expires'));
    if ($expires && time() > $expires) return ['cotizacion_vencida', 'La cotización venció: hay que re-cotizar antes de verificar.'];
    $tokenAddr = strtolower($order->get_meta('_g3_token_address'));
    $collector = strtolower($order->get_meta('_g3_collector'));
    $expected = floatval($order->get_meta('_g3_amount'));
    $decimals = intval($order->get_meta('_g3_decimals') ?: 18);
    $gw = new WC_Gateway_Goldt_Web3();
    $tol = floatval($gw->get_option('tolerance') ?: 0.5) / 100;
    $needConf = intval($gw->get_option('confirmations') ?: 3);
    if (!$tokenAddr || !$collector || $expected <= 0) return ['sin_cotizacion', ''];
    $txid = $txid ?: $order->get_meta('_g3_txid_candidate');
    if (!$txid || !preg_match('/^0x[0-9a-fA-F]{64}$/', $txid)) return ['sin_hash', 'Falta el hash de la transacción: págalo con MetaMask o pega el hash de tu transferencia.'];
    $txid = strtolower($txid);
    // Idempotencia: un hash solo paga un pedido (compatible con HPOS).
    $usado = wc_get_orders(['limit' => 1, 'exclude' => [$order->get_id()], 'meta_query' => [['key' => '_g3_txid', 'value' => $txid, 'compare' => '=']]]);
    if ($usado) return ['hash_reutilizado', 'Este hash ya pagó otro pedido.'];
    $receipt = g3_rpc('eth_getTransactionReceipt', [$txid]);
    if (!is_array($receipt)) return ['sin_pago', 'La transacción aún no aparece en la cadena.'];
    if (($receipt['status'] ?? '') !== '0x1') return ['tx_fallida', 'La transacción consta como fallida en la cadena.'];
    $blockNum = hexdec($receipt['blockNumber']);
    $block = g3_rpc('eth_getBlockByNumber', ['0x' . dechex($blockNum), false]);
    $blockTs = is_array($block) ? hexdec($block['timestamp']) : 0;
    if ($expires && $blockTs && $blockTs > $expires) return ['cotizacion_vencida', 'El pago llegó después de vencer la cotización.'];
    $topicTo = '0x' . str_pad(substr($collector, 2), 64, '0', STR_PAD_LEFT);
    $payer = strtolower((string) $order->get_meta('_g3_payer'));
    $topicPayer = $payer !== '' ? '0x' . str_pad(substr($payer, 2), 64, '0', STR_PAD_LEFT) : '';
    foreach (($receipt['logs'] ?? []) as $log) {
        if (strtolower($log['address']) !== $tokenAddr) continue;
        if (($log['topics'][0] ?? '') !== G3_TRANSFER_TOPIC) continue;
        if (strtolower($log['topics'][2] ?? '') !== $topicTo) continue;
        // Método antifraude n.º 2: con billetera declarada, el origen de la
        // transferencia debe ser esa billetera. El hash es público y se
        // puede «secuestrar» pegándolo en otro pedido; el from, no.
        if ($topicPayer !== '' && strtolower($log['topics'][1] ?? '') !== $topicPayer) {
            $order->add_order_note('Verificación rechazada (pagador distinto): la transferencia ' . $txid . ' no salió de la billetera declarada ' . $payer . '. Posible intento de reclamo de un hash ajeno.');
            $order->save();
            return ['pagador_distinto', 'La transferencia no salió de la billetera declarada para este pedido (' . $payer . '). Si pagaste desde otra billetera, escribe a la tienda con tu hash.'];
        }
        $amount = hexdec(substr($log['data'], 2, 64)) / (10 ** $decimals);
        if ($amount < $expected * (1 - $tol) || $amount > $expected * (1 + $tol)) return ['monto_distinto', 'La transferencia es de ' . $amount . ' y el pedido espera ' . $expected . '.'];
        $conf = g3_block_number() - $blockNum + 1;
        if ($conf < $needConf) return ['sin_confirmaciones', "La transacción tiene $conf de $needConf confirmaciones."];
        $order->update_meta_data('_g3_txid', $txid);
        $order->add_order_note('Pago Web3 verificado en cadena (BSC Testnet): ' . $amount . ' ' . $order->get_meta('_g3_token') . ' · tx ' . $txid);
        $order->payment_complete($txid);
        $order->save();
        return ['pagado', $txid];
    }
    return ['sin_pago', 'Esa transacción no contiene una transferencia del token a la billetera recaudadora.'];
}

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) return;
    class WC_Gateway_Goldt_Web3 extends WC_Payment_Gateway {
        public function __construct() {
            $this->id = 'goldt_web3';
            $this->method_title = 'Web3 — Tokens del ecosistema GOLDVE';
            $this->method_description = 'Cobro en tokens ISO_f mapeados (BSC Testnet, piloto). Cotización SOLO desde el canal fijo no volátil del Oráculo (ventana UTC de 24 h); por diseño nunca usa el mercado en vivo. Cada producto elige su moneda base; sin moneda por defecto. Verificación en cadena por RPC. Sin custodia de claves.';
            $this->has_fields = true;
            $this->init_form_fields();
            $this->init_settings();
            $this->title = $this->get_option('title', 'Pagar con tokens del ecosistema (Web3)');
            $this->description = $this->get_option('description', 'Paga con MetaMask en BSC Testnet usando tokens del ecosistema GOLDVE.');
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        }
        public function init_form_fields() {
            $this->form_fields = [
                'enabled' => ['title' => 'Activar', 'type' => 'checkbox', 'label' => 'Activar la pasarela Web3', 'default' => 'yes'],
                'title' => ['title' => 'Título', 'type' => 'text', 'default' => 'Pagar con tokens del ecosistema (Web3)'],
                'description' => ['title' => 'Descripción', 'type' => 'textarea', 'default' => 'Paga con MetaMask en BSC Testnet usando tokens del ecosistema GOLDVE. Piloto: red de pruebas, sin valor real.'],
                'collector' => ['title' => 'Billetera recaudadora', 'type' => 'text', 'default' => '0x1C59F50EF273f4C940Fd184097C19aDE92433F49', 'description' => 'Dirección que recibe los pagos. El plugin solo la lee: jamás firma con ella.'],
                'confirmations' => ['title' => 'Confirmaciones requeridas', 'type' => 'number', 'default' => 3],
                'ttl_minutes' => ['title' => 'TTL de cotización (min)', 'type' => 'number', 'default' => 10],
                'tolerance' => ['title' => 'Tolerancia de monto (%)', 'type' => 'text', 'default' => '0.5'],
                'payer_mode' => ['title' => 'Billetera pagadora declarada (antifraude)', 'type' => 'select', 'default' => 'opcional', 'options' => ['no' => 'No usar', 'opcional' => 'Opcional: si el cliente la declara, el pago solo vale si sale de esa billetera', 'obligatoria' => 'Obligatoria: sin billetera declarada no se puede confirmar el pedido'], 'description' => 'Método antifraude n.º 2 (v1.8.5): el hash de una transferencia es público y cualquiera puede pegarlo; en cambio, el origen (from) de la transferencia no se puede falsificar. Si el pedido tiene billetera declarada, la verificación exige que el pago haya salido de ella y rechaza el resto como «pagador distinto».'],
                'accepted_isos' => ['title' => 'Monedas de pago aceptadas (ISO)', 'type' => 'textarea', 'description' => 'Códigos ISO en JSON que eliges aceptar, p. ej. ["USD","EUR","VES"]. Solo se admiten los ISO_f mapeados del ecosistema; cualquier otro código se descarta. Vacío = ninguna moneda habilitada: no hay moneda por defecto ni obligatoria, la elección es del comerciante.', 'default' => ''],
                'fixed_api' => ['title' => 'Canal fijo del Oráculo (URL)', 'type' => 'text', 'default' => 'https://oraculo.criptoinversiones.net/api/fixed_rates.php', 'description' => 'Endpoint del canal de precios NO VOLÁTIL (matriz fija por ventana UTC de 24 h). La pasarela cotiza solo contra este canal; nunca contra el mercado en vivo.'],
                'free_tokens' => ['title' => 'Tokens libres aceptados (JSON)', 'type' => 'textarea', 'default' => '', 'description' => 'Tokens CUALESQUIERA de la cadena que tu tienda acepta y recibe en tu billetera recaudadora, sin obligación de usar el ecosistema GOLDT/GOLDVE. Formato: [{"address":"0x…","manual_price_usd":1.0}] — la tasa en USD la declaras TÚ y se muestra al cliente antes de pagar; symbol y decimals son opcionales (se leen del contrato). Al guardar se verifica que cada contrato exista en la cadena. Vacío = ninguno.'],
                'require_2fa' => ['title' => 'Exigir autenticador (2FA)', 'type' => 'checkbox', 'label' => 'Exigir autenticador activo como requisito de acceso a la plataforma (no del pago)', 'default' => 'yes', 'description' => 'Modelo de acceso de la casa (v1.8): la persona se registra/ingresa con Google y, validada, activa su autenticador en el móvil ANTES de usar la tienda; cumplido eso, el pago es directo y no se le pide ningún paso extra (ningún código en el checkout ni en la página de pago: pedirlo ahí solo abriría ventanas de phishing). El autenticador es un control de seguridad de la tienda para clientes, administradores y gestores; no firma transacciones (firmar es de la billetera).'],
                'admin_totp' => ['title' => 'Tu código 2FA (solo cambios críticos)', 'type' => 'text', 'default' => '', 'description' => 'Los cambios de billetera recaudadora, monedas aceptadas, canal fijo, tokens libres y credenciales de Google exigen tu autenticador activo y tu código de 6 dígitos (o uno de respaldo). Sin autenticador activo, esos cambios no se aplican. El código no se guarda.'],
                'google_auth' => ['title' => 'Registro e ingreso con Google', 'type' => 'checkbox', 'label' => 'El registro e ingreso de clientes es con su cuenta de Google (vía predeterminada)', 'default' => 'yes', 'description' => 'Con las credenciales de abajo configuradas, el registro clásico con contraseña queda sustituido por «Continuar con Google» en la tienda (los administradores siguen pudiendo crear cuentas desde el panel). La URI de redirección que debes registrar en Google Cloud es: ' . home_url('/?g3_google_callback=1')],
                'google_client_id' => ['title' => 'Google Client ID', 'type' => 'text', 'default' => '', 'description' => 'Client ID de OAuth 2.0 de tu proyecto en Google Cloud Console (APIs y servicios → Credenciales). Es SOLO para el registro/ingreso con Google; no tiene nada que ver con el Project ID de WalletConnect.'],
                'google_client_secret' => ['title' => 'Google Client Secret', 'type' => 'password', 'default' => '', 'description' => 'Secreto del mismo cliente OAuth de Google. Vive solo en el servidor: jamás se muestra al cliente ni sale hacia su navegador.'],
                'google_gmail_only' => ['title' => 'Solo cuentas @gmail.com', 'type' => 'checkbox', 'label' => 'Aceptar solo cuentas de Google con dirección @gmail.com', 'default' => 'yes', 'description' => 'La casa registra vía gmail.com. Desactívalo si un día aceptas cuentas Google de dominios propios (Workspace).'],
                'wc_project_id' => ['title' => 'WalletConnect Project ID', 'type' => 'text', 'default' => '', 'description' => 'Opcional. NO es de Google: es el identificador gratuito que Reown (la empresa detrás de WalletConnect) asigna a tu aplicación en cloud.reown.com para autorizarla a usar su repetidor (relay), el puente que lleva la solicitud de firma desde la página hasta la billetera del teléfono. Con él, el cliente escanea un QR, firma en su móvil y el hash vuelve solo. Vacío = vía WalletConnect desactivada; quedan MetaMask, el QR EIP-681 y la vía manual. Es un identificador público de aplicación, no una clave secreta.'],
            ];
        }
        public function process_admin_options() {
            $posted = isset($_POST['woocommerce_goldt_web3_accepted_isos']) ? (string) wp_unslash($_POST['woocommerce_goldt_web3_accepted_isos']) : '';
            $list = json_decode($posted, true);
            if (!is_array($list)) $list = array_filter(array_map('trim', explode(',', $posted)));
            $reg = g3_registry();
            $bad = [];
            foreach ($list as $c) if (!isset($reg[strtoupper((string) $c)])) $bad[] = $c;
            // Tokens libres: se verifica en cadena que cada contrato exista y que la tasa sea válida.
            $postedFree = isset($_POST['woocommerce_goldt_web3_free_tokens']) ? (string) wp_unslash($_POST['woocommerce_goldt_web3_free_tokens']) : '';
            $freeList = json_decode($postedFree, true);
            $badFree = [];
            if (is_array($freeList)) foreach ($freeList as $t) {
                $a = is_array($t) ? (string) ($t['address'] ?? '') : '';
                if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $a) || floatval($t['manual_price_usd'] ?? 0) <= 0 || !g3_contract_exists($a)) $badFree[] = $a ?: '(entrada inválida)';
            } elseif (trim($postedFree) !== '') $badFree[] = '(JSON no válido)';
            // Step-up 2FA: cambios críticos con el autenticador del propio administrador.
            // El autenticador también es requisito para administradores y gestores:
            // sin autenticador activo, los cambios críticos ni siquiera se intentan.
            $uid = get_current_user_id();
            $criticos = ['collector', 'accepted_isos', 'fixed_api', 'free_tokens', 'google_client_id', 'google_client_secret'];
            $cambiaCritico = false;
            foreach ($criticos as $k) {
                $nuevo = isset($_POST['woocommerce_goldt_web3_' . $k]) ? (string) wp_unslash($_POST['woocommerce_goldt_web3_' . $k]) : null;
                if ($nuevo !== null && $nuevo !== (string) $this->get_option($k)) $cambiaCritico = true;
            }
            if ($cambiaCritico && !g3_2fa_active($uid) && ($this->get_option('require_2fa') ?: 'yes') === 'yes') {
                foreach ($criticos as $k) $_POST['woocommerce_goldt_web3_' . $k] = (string) $this->get_option($k);
                if (class_exists('WC_Admin_Settings')) WC_Admin_Settings::add_error('Cambios críticos NO aplicados: primero activa tu autenticador en Mi cuenta → Seguridad 2FA (GOLDT Pay). El autenticador es requisito también para administradores y gestores.');
            } elseif ($cambiaCritico && g3_2fa_active($uid)) {
                $code = isset($_POST['woocommerce_goldt_web3_admin_totp']) ? sanitize_text_field(wp_unslash($_POST['woocommerce_goldt_web3_admin_totp'])) : '';
                if (!g3_2fa_check_user_code($uid, $code)) {
                    foreach ($criticos as $k) $_POST['woocommerce_goldt_web3_' . $k] = (string) $this->get_option($k);
                    if (class_exists('WC_Admin_Settings')) WC_Admin_Settings::add_error('Cambios críticos NO aplicados: falta tu código 2FA válido (billetera recaudadora, monedas aceptadas, canal fijo, tokens libres y credenciales de Google quedaron como estaban).');
                }
            }
            $_POST['woocommerce_goldt_web3_admin_totp'] = ''; // el código jamás se guarda
            parent::process_admin_options();
            if ($bad && class_exists('WC_Admin_Settings')) WC_Admin_Settings::add_error('Códigos descartados por no ser ISO_f mapeados: ' . implode(', ', $bad));
            if ($badFree && class_exists('WC_Admin_Settings')) WC_Admin_Settings::add_error('Tokens libres no verificados (sin contrato en la cadena, sin tasa válida o JSON inválido): ' . implode(', ', $badFree));
        }
        public function payment_fields() {
            echo '<p>' . esc_html($this->description) . '</p>';
            $tokens = g3_accepted_tokens($this);
            $free = g3_free_tokens($this);
            if (!$tokens && !$free) {
                echo '<p><strong>La tienda aún no habilita monedas de pago:</strong> el comerciante debe elegirlas en los ajustes de esta pasarela. No hay moneda por defecto.</p>';
                return;
            }
            echo '<label>Moneda de pago <select name="g3_token" style="width:100%">';
            foreach ($tokens as $t) {
                echo '<option value="ISO:' . esc_attr($t['iso']) . '">' . esc_html($t['symbol'] . ' — token ISO_f, 1:1 con su unidad ' . $t['iso']) . '</option>';
            }
            foreach ($free as $t) {
                echo '<option value="FREE:' . esc_attr($t['address']) . '">' . esc_html($t['symbol'] . ' — token libre (tasa declarada por la tienda: $' . rtrim(rtrim(number_format($t['price_usd'], 8, '.', ''), '0'), '.') . ' por token)') . '</option>';
            }
            echo '</select></label>';
            echo '<p style="font-size:.85em;opacity:.8">El monto exacto se calcula al confirmar el pedido. Los ISO_f cotizan con la matriz del canal fijo no volátil del Oráculo (ventana UTC de 24 h): la tasa no cambia durante el día y no se usa el mercado en vivo. Los tokens libres convierten a la tasa en USD que la tienda declara arriba.</p>';
            $payerMode = $this->get_option('payer_mode') ?: 'opcional';
            if ($payerMode !== 'no') {
                echo '<p><label>Tu billetera pagadora (0x…) ' . ($payerMode === 'obligatoria' ? '<strong>— obligatoria</strong>' : '(opcional, recomendado)') . '<br><input type="text" name="g3_payer" placeholder="0x…" style="width:100%;font-family:monospace" autocomplete="off"></label></p>';
                echo '<p style="font-size:.85em;opacity:.8">Antifraude: si declaras tu billetera, el pago <strong>solo vale si sale de esa billetera</strong>. El hash de una transferencia es público y cualquiera podría intentar reclamarlo; el origen de la transferencia, en cambio, no se puede falsificar. Paga exactamente desde la dirección que declares aquí.</p>';
            }
        }
        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            $sel = isset($_POST['g3_token']) ? sanitize_text_field(wp_unslash($_POST['g3_token'])) : '';
            $token = null; $payTarget = null; $payKind = '';
            if (stripos($sel, 'FREE:') === 0) {
                $ft = g3_free_token_by_address($this, substr($sel, 5));
                if ($ft) { $token = $ft; $payTarget = $ft; $payKind = 'free'; }
            } else {
                $iso = strtoupper(preg_replace('/^ISO:/i', '', $sel));
                foreach (g3_accepted_tokens($this) as $t) if ($t['iso'] === $iso) { $token = $t; $payTarget = $t['iso']; $payKind = 'isof'; }
            }
            if (!$token) {
                wc_add_notice('Elige una moneda de pago válida entre las aceptadas por la tienda.', 'error');
                return ['result' => 'failure'];
            }
            // Billetera pagadora declarada (método antifraude n.º 2, v1.8.5).
            $payerMode = $this->get_option('payer_mode') ?: 'opcional';
            $payer = isset($_POST['g3_payer']) ? strtolower(trim(sanitize_text_field(wp_unslash($_POST['g3_payer'])))) : '';
            if ($payerMode !== 'no') {
                if ($payer !== '' && !preg_match('/^0x[0-9a-f]{40}$/', $payer)) {
                    wc_add_notice('La billetera pagadora declarada no es una dirección válida (0x…). Corríjala o déjela vacía.', 'error');
                    return ['result' => 'failure'];
                }
                if ($payerMode === 'obligatoria' && $payer === '') {
                    wc_add_notice('Esta tienda exige declarar tu billetera pagadora: el pago solo valdrá si sale de esa billetera.', 'error');
                    return ['result' => 'failure'];
                }
            } else { $payer = ''; }
            // Modelo v1.8: los requisitos (registro con Google + autenticador) se
            // cumplen UNA vez, en el acceso a la plataforma — la puerta de acceso
            // (template_redirect) ni siquiera deja llegar al checkout sin ellos.
            // Aquí, en el pago, NO se pide ningún paso extra: pedir códigos en el
            // momento de pagar solo confunde y abre ventanas de phishing.
            if (($this->get_option('require_2fa') ?: 'yes') === 'yes' && !is_user_logged_in()) {
                wc_add_notice('Para pagar con tokens necesitas tu cuenta de la tienda: regístrate con Google e inicia sesión. El pago, una vez dentro, es directo.', 'error');
                return ['result' => 'failure'];
            }
            [$amount, $quotes] = g3_quote_order($this, $order, $payTarget);
            if ($amount === null) {
                wc_add_notice(is_string($quotes) ? $quotes : 'No se pudo cotizar el pedido.', 'error');
                return ['result' => 'failure'];
            }
            $channels = array_values(array_unique(array_filter(array_map(function ($q) { return is_array($q) ? ($q['channel'] ?? '') : ''; }, $quotes))));
            $windowEnd = '';
            foreach ($quotes as $q) if (is_array($q) && !empty($q['window_end'])) { $windowEnd = $q['window_end']; break; }
            $order->update_meta_data('_g3_token', $token['symbol']);
            $order->update_meta_data('_g3_pay_iso', $payKind === 'isof' ? $token['iso'] : '');
            $order->update_meta_data('_g3_pay_kind', $payKind);
            $order->update_meta_data('_g3_token_address', $token['address']);
            $order->update_meta_data('_g3_decimals', $token['decimals']);
            $order->update_meta_data('_g3_amount', $amount);
            $order->update_meta_data('_g3_channel', implode('+', $channels));
            $order->update_meta_data('_g3_quotes', wp_json_encode($quotes));
            $order->update_meta_data('_g3_window_end', $windowEnd);
            $order->update_meta_data('_g3_collector', $this->get_option('collector'));
            $order->update_meta_data('_g3_quote_expires', time() + intval($this->get_option('ttl_minutes') ?: 10) * 60);
            $order->update_meta_data('_g3_from_block', g3_block_number());
            if ($payer !== '') $order->update_meta_data('_g3_payer', $payer);
            $order->update_status('on-hold', 'Esperando pago Web3 en ' . $token['symbol'] . ' (cotización del canal fijo).' . ($payer !== '' ? ' Billetera pagadora declarada: ' . $payer . ' — el pago solo vale si sale de ella.' : ''));
            $order->save();
            WC()->cart->empty_cart();
            // A la página de gracias (donde viven las instrucciones de pago), NO a
            // order-pay: WooCommerce muestra allí «on hold — cannot be paid for»
            // y confunde al cliente aunque el pago Web3 sí procede.
            return ['result' => 'success', 'redirect' => $order->get_checkout_order_received_url()];
        }
    }
    add_filter('woocommerce_payment_gateways', function ($g) { $g[] = 'WC_Gateway_Goldt_Web3'; return $g; });
});

// ════════════════════════════════════════════════════════════════════════
// Módulo 2FA nativo (Fase C) — TOTP RFC 6238, sin librerías externas.
// Doctrina: el autenticador NO firma transacciones (eso lo hace la billetera);
// es la capa de AUTORIZACIÓN de la cuenta. Por defecto, sin autenticador
// activo no se puede pagar con tokens, y el comerciante confirma con su
// código los cambios críticos de la pasarela (step-up).
// ════════════════════════════════════════════════════════════════════════
function g3_base32_decode($s) {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = strtoupper(preg_replace('/[^A-Z2-7]/', '', (string) $s));
    $bits = '';
    foreach (str_split($s) as $c) $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 8) as $chunk) if (strlen($chunk) === 8) $out .= chr(bindec($chunk));
    return $out;
}
function g3_base32_encode($bytes) {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}
function g3_totp_code($secretB32, $ts = null) {
    $key = g3_base32_decode($secretB32);
    if ($key === '') return '';
    $counter = intdiv(intval($ts ?? time()), 30);
    $bin = pack('N*', 0, $counter);
    $hash = hash_hmac('sha1', $bin, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $code = ((ord($hash[$offset]) & 0x7f) << 24) | ((ord($hash[$offset + 1]) & 0xff) << 16) | ((ord($hash[$offset + 2]) & 0xff) << 8) | (ord($hash[$offset + 3]) & 0xff);
    return str_pad((string) ($code % 1000000), 6, '0', STR_PAD_LEFT);
}
function g3_totp_matched_step($secretB32, $code) {
    $code = preg_replace('/\D/', '', (string) $code);
    if (strlen($code) !== 6 || !$secretB32) return null;
    $step = intdiv(time(), 30);
    for ($w = -1; $w <= 1; $w++) if (hash_equals(g3_totp_code($secretB32, ($step + $w) * 30), $code)) return $step + $w;
    return null;
}
function g3_totp_verify($secretB32, $code) { return g3_totp_matched_step($secretB32, $code) !== null; }
function g3_2fa_active($uid) { return $uid && (bool) get_user_meta($uid, '_g3_totp_active', true); }
function g3_2fa_check_user_code($uid, $code) {
    $secret = get_user_meta($uid, '_g3_totp_secret', true);
    if ($secret) {
        $step = g3_totp_matched_step($secret, $code);
        if ($step !== null) {
            // Anti-reuso (v1.8.3): un código TOTP sirve UNA vez. Sin esto, un
            // código interceptado podía reutilizarse durante toda su ventana
            // (±30 s) para otro cambio crítico — hallazgo VULN-1 de la campaña
            // de pruebas del Asesor, confirmado en vivo el 2026-11-27.
            $last = intval(get_user_meta($uid, '_g3_totp_last_step', true) ?: -1);
            if ($step <= $last) return false;
            update_user_meta($uid, '_g3_totp_last_step', $step);
            return true;
        }
    }
    // Códigos de respaldo: un solo uso, guardados como hashes.
    $backups = get_user_meta($uid, '_g3_backup_hashes', true);
    if (is_array($backups) && $backups) {
        $h = hash('sha256', strtoupper(trim((string) $code)));
        $i = array_search($h, $backups, true);
        if ($i !== false) { unset($backups[$i]); update_user_meta($uid, '_g3_backup_hashes', array_values($backups)); return true; }
    }
    return false;
}
function g3_2fa_generate_backups($uid) {
    $codes = []; $hashes = [];
    for ($i = 0; $i < 8; $i++) {
        $c = strtoupper(bin2hex(random_bytes(4)));
        $codes[] = $c;
        $hashes[] = hash('sha256', $c);
    }
    update_user_meta($uid, '_g3_backup_hashes', $hashes);
    return $codes;
}
function g3_2fa_activate($uid, $code) {
    $pending = get_user_meta($uid, '_g3_totp_pending', true);
    if (!$pending || !g3_totp_verify($pending, $code)) return false;
    update_user_meta($uid, '_g3_totp_secret', $pending);
    update_user_meta($uid, '_g3_totp_active', 1);
    delete_user_meta($uid, '_g3_totp_pending');
    return true;
}
add_action('init', function () { add_rewrite_endpoint('goldt-2fa', EP_ROOT | EP_PAGES); });
// Al cambiar la versión del plugin, regenerar las reglas de URL una sola vez:
// sin esto, los endpoints nuevos (goldt-2fa, goldt-wallet) quedan sin regla
// cuando el plugin se actualiza copiando archivos, y la puerta de acceso
// entra en bucle de redirecciones contra una URL que aún no resuelve.
add_action('init', function () {
    if (get_option('g3_plugin_version') !== '1.8.5') { flush_rewrite_rules(false); update_option('g3_plugin_version', '1.8.5'); }
}, 20);
// Registrar los endpoints también en la lista propia de WooCommerce: sin
// esto, is_wc_endpoint_url() no los reconoce (WC usa su lista, no la de WP)
// y la puerta de acceso redirigía la propia página del autenticador en bucle.
add_filter('woocommerce_get_query_vars', function ($vars) { $vars['goldt-2fa'] = 'goldt-2fa'; $vars['goldt-wallet'] = 'goldt-wallet'; return $vars; });
add_filter('woocommerce_account_menu_items', function ($items) {
    $items['goldt-2fa'] = 'Seguridad 2FA (GOLDT Pay)';
    return $items;
});
add_action('wp_enqueue_scripts', function () {
    if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('goldt-2fa')) {
        wp_enqueue_script('g3-qrcode', plugins_url('assets/qrcode.js', __FILE__), [], '1.4.4', true);
        wp_enqueue_script('g3-pay', plugins_url('assets/pay.js', __FILE__), ['g3-qrcode'], '1.4.0', true);
    }
});
add_action('woocommerce_account_goldt-2fa_endpoint', function () {
    $uid = get_current_user_id();
    $user = wp_get_current_user();
    $msg = '';
    if (!empty($_POST['g3_2fa_action']) && isset($_POST['g3_2fa_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['g3_2fa_nonce'])), 'g3_2fa')) {
        $action = sanitize_text_field(wp_unslash($_POST['g3_2fa_action']));
        $code = sanitize_text_field(wp_unslash($_POST['g3_2fa_code'] ?? ''));
        if ($action === 'confirm') {
            if (g3_2fa_activate($uid, $code)) {
                $codes = g3_2fa_generate_backups($uid);
                $msg = '<p style="color:#2fbf8f"><strong>Autenticador activado.</strong> Guarda estos códigos de respaldo (se muestran una sola vez; cada uno sirve una vez si pierdes tu autenticador):</p><p><code>' . implode('</code> · <code>', array_map('esc_html', $codes)) . '</code></p>';
            } else $msg = '<p style="color:#e05d5d">Código incorrecto: revisa la hora de tu teléfono e inténtalo de nuevo.</p>';
        } elseif ($action === 'disable' && g3_2fa_active($uid)) {
            if (g3_2fa_check_user_code($uid, $code)) {
                delete_user_meta($uid, '_g3_totp_secret'); delete_user_meta($uid, '_g3_totp_active'); delete_user_meta($uid, '_g3_backup_hashes');
                $msg = '<p>Autenticador desactivado. Sin autenticador activo no podrás pagar con tokens.</p>';
            } else $msg = '<p style="color:#e05d5d">Código incorrecto: no se desactivó nada.</p>';
        } elseif ($action === 'regen' && g3_2fa_active($uid)) {
            if (g3_2fa_check_user_code($uid, $code)) {
                $codes = g3_2fa_generate_backups($uid);
                $msg = '<p style="color:#2fbf8f"><strong>Códigos de respaldo nuevos</strong> (los anteriores ya no sirven):</p><p><code>' . implode('</code> · <code>', array_map('esc_html', $codes)) . '</code></p>';
            } else $msg = '<p style="color:#e05d5d">Código incorrecto.</p>';
        }
    }
    echo '<h3>Seguridad 2FA — GOLDT Pay</h3>';
    echo $msg;
    if (g3_2fa_active($uid)) {
        $restantes = count(get_user_meta($uid, '_g3_backup_hashes', true) ?: []);
        echo '<p>Tu autenticador está <strong>activo</strong>: puedes pagar con tokens. Códigos de respaldo restantes: ' . $restantes . '.</p>';
        echo '<form method="post"><input type="hidden" name="g3_2fa_nonce" value="' . esc_attr(wp_create_nonce('g3_2fa')) . '">';
        echo '<p><input type="text" name="g3_2fa_code" inputmode="numeric" autocomplete="one-time-code" placeholder="Código de 6 dígitos o de respaldo" style="max-width:280px"></p>';
        echo '<p><button class="button" name="g3_2fa_action" value="regen">Regenerar códigos de respaldo</button> ';
        echo '<button class="button" name="g3_2fa_action" value="disable">Desactivar autenticador</button></p></form>';
        echo '<p style="font-size:.85em;opacity:.8">El autenticador protege tu cuenta; no firma transacciones: firmar es tarea de tu billetera.</p>';
    } else {
        $pending = get_user_meta($uid, '_g3_totp_pending', true);
        if (!$pending) {
            $pending = g3_base32_encode(random_bytes(20));
            update_user_meta($uid, '_g3_totp_pending', $pending);
        }
        $uri = 'otpauth://totp/' . rawurlencode('GOLDT Pay:' . $user->user_login) . '?secret=' . $pending . '&issuer=' . rawurlencode('GOLDT Pay') . '&digits=6&period=30';
        echo '<p>Para pagar con tokens necesitas el autenticador activo. Escanea este código con Google Authenticator (o Authy) y confirma con el código de 6 dígitos que te muestre:</p>';
        echo '<div data-qr-uri="' . esc_attr($uri) . '" style="width:220px;max-width:60vw;background:#fff;padding:6px"></div>';
        echo '<p style="font-size:.85em">¿Sin cámara? Añade la cuenta a mano con esta clave: <code>' . esc_html($pending) . '</code> (basada en tiempo).</p>';
        echo '<form method="post"><input type="hidden" name="g3_2fa_nonce" value="' . esc_attr(wp_create_nonce('g3_2fa')) . '">';
        echo '<p><input type="text" name="g3_2fa_code" inputmode="numeric" autocomplete="one-time-code" placeholder="Código de 6 dígitos" style="max-width:280px"></p>';
        echo '<p><button class="button alt" name="g3_2fa_action" value="confirm">Activar autenticador</button></p></form>';
    }
});

// ════════════════════════════════════════════════════════════════════════
// Acceso a la plataforma (v1.8, orden de Edson) — el modelo es:
//  1) La persona se REGISTRA/INGRESA con Google (vía predeterminada; la
//     tienda registra vía gmail.com). Google valida la identidad.
//  2) Ya validada, la plataforma le EXIGE el autenticador en el móvil
//     (TOTP) como control de seguridad de la tienda — para clientes,
//     administradores y gestores — ANTES de usar la tienda.
//  3) Cumplido eso, el PAGO es directo: ningún paso extra al pagar.
// El autenticador NO es la billetera ni firma pagos: es control de acceso.
// ════════════════════════════════════════════════════════════════════════
function g3_access_policy_on($gateway = null) {
    $gw = $gateway ?: (class_exists('WC_Gateway_Goldt_Web3') ? new WC_Gateway_Goldt_Web3() : null);
    return $gw && ($gw->get_option('require_2fa') ?: 'yes') === 'yes';
}
function g3_google_cfg($gateway = null) {
    $gw = $gateway ?: (class_exists('WC_Gateway_Goldt_Web3') ? new WC_Gateway_Goldt_Web3() : null);
    if (!$gw) return ['enabled' => false, 'client_id' => '', 'client_secret' => '', 'gmail_only' => true];
    return [
        'enabled' => ($gw->get_option('google_auth') ?: 'yes') === 'yes',
        'client_id' => trim((string) $gw->get_option('google_client_id')),
        'client_secret' => trim((string) $gw->get_option('google_client_secret')),
        'gmail_only' => ($gw->get_option('google_gmail_only') ?: 'yes') === 'yes',
    ];
}
function g3_google_configured($gateway = null) {
    $c = g3_google_cfg($gateway);
    return $c['enabled'] && $c['client_id'] !== '' && $c['client_secret'] !== '';
}
function g3_google_redirect_uri() { return home_url('/?g3_google_callback=1'); }
function g3_google_auth_url() {
    $c = g3_google_cfg();
    $state = wp_generate_password(24, false);
    set_transient('g3_gstate_' . $state, '1', 10 * MINUTE_IN_SECONDS);
    return add_query_arg([
        'client_id' => $c['client_id'],
        'redirect_uri' => g3_google_redirect_uri(),
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'access_type' => 'online',
        'prompt' => 'select_account',
        'state' => $state,
    ], 'https://accounts.google.com/o/oauth2/v2/auth');
}
function g3_google_email_allowed($email, $gmailOnly = true) {
    $email = strtolower(trim((string) $email));
    if (!is_email($email)) return false;
    if ($gmailOnly && substr($email, -10) !== '@gmail.com') return false;
    return true;
}
function g3_google_button_html() {
    if (!g3_google_configured()) return '';
    $err = isset($_GET['g3gerr']) ? sanitize_text_field(wp_unslash($_GET['g3gerr'])) : '';
    $msgs = [
        'estado' => 'La sesión de Google expiró o no coincide: inténtalo de nuevo.',
        'codigo' => 'Google no devolvió un código válido: inténtalo de nuevo.',
        'token' => 'No se pudo validar la respuesta de Google: inténtalo de nuevo.',
        'correo' => 'La cuenta de Google no trae un correo verificado.',
        'dominio' => 'Esta tienda registra solo cuentas @gmail.com.',
        'vinculo' => 'Esa cuenta de Google ya está vinculada a otra cuenta de la tienda.',
    ];
    $h = '<div class="g3-google-access" style="margin:1em 0;padding:1em;border:1px solid #ddd;border-radius:8px">';
    if ($err && isset($msgs[$err])) $h .= '<p style="color:#e05d5d"><strong>' . esc_html($msgs[$err]) . '</strong></p>';
    $h .= '<p style="margin-top:0"><strong>Registro e ingreso con Google</strong> — es la vía de esta tienda: te registras con tu cuenta de Gmail y Google valida tu identidad. Después, la tienda te pedirá activar tu autenticador en el móvil como control de seguridad, antes de comprar.</p>';
    $h .= '<p><a class="button alt" href="' . esc_url(g3_google_auth_url()) . '">Continuar con Google</a></p></div>';
    return $h;
}
add_action('woocommerce_before_customer_login_form', function () { echo g3_google_button_html(); });
add_action('login_form', function () { echo g3_google_button_html(); });
add_action('register_form', function () { echo g3_google_button_html(); });
// Registro clásico sustituido por Google cuando está configurado (el panel de administración no se toca).
add_filter('woocommerce_registration_errors', function ($errors) {
    if (!is_admin() && g3_google_configured()) $errors->add('g3_google_only', 'El registro en esta tienda es con tu cuenta de Google: usa el botón «Continuar con Google».');
    return $errors;
});
add_filter('registration_errors', function ($errors) {
    if (!is_admin() && g3_google_configured()) $errors->add('g3_google_only', 'El registro en esta tienda es con tu cuenta de Google: usa el botón «Continuar con Google».');
    return $errors;
}, 10);
add_action('init', function () {
    if (empty($_GET['g3_google_callback'])) return;
    $fail = function ($code) { wp_safe_redirect(add_query_arg('g3gerr', $code, wc_get_page_permalink('myaccount'))); exit; };
    $state = sanitize_text_field(wp_unslash($_GET['state'] ?? ''));
    if (!$state || !get_transient('g3_gstate_' . $state)) $fail('estado');
    delete_transient('g3_gstate_' . $state);
    $code = sanitize_text_field(wp_unslash($_GET['code'] ?? ''));
    if (!$code) $fail('codigo');
    $c = g3_google_cfg();
    $r = wp_remote_post('https://oauth2.googleapis.com/token', ['timeout' => 20, 'body' => [
        'code' => $code, 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
        'redirect_uri' => g3_google_redirect_uri(), 'grant_type' => 'authorization_code',
    ]]);
    if (is_wp_error($r)) $fail('token');
    $tok = json_decode(wp_remote_retrieve_body($r), true);
    if (empty($tok['access_token'])) $fail('token');
    $u = wp_remote_get('https://openidconnect.googleapis.com/v1/userinfo', ['timeout' => 20, 'headers' => ['Authorization' => 'Bearer ' . $tok['access_token']]]);
    if (is_wp_error($u)) $fail('token');
    $info = json_decode(wp_remote_retrieve_body($u), true);
    $email = strtolower(trim((string) ($info['email'] ?? '')));
    $sub = (string) ($info['sub'] ?? '');
    if (!$sub || empty($info['email_verified']) || !is_email($email)) $fail('correo');
    if (!g3_google_email_allowed($email, $c['gmail_only'])) $fail('dominio');
    $user = null;
    $bySub = get_users(['meta_key' => '_g3_google_sub', 'meta_value' => $sub, 'number' => 1]);
    if ($bySub) $user = $bySub[0];
    if (!$user) {
        $byEmail = get_user_by('email', $email);
        if ($byEmail) {
            $linked = get_user_meta($byEmail->ID, '_g3_google_sub', true);
            if ($linked && $linked !== $sub) $fail('vinculo');
            $user = $byEmail;
        }
    }
    if (!$user) {
        $base = sanitize_user(strstr($email, '@', true), true);
        $login = $base; $i = 1;
        while (username_exists($login)) { $i++; $login = $base . '_' . $i; }
        $uid = wp_create_user($login, wp_generate_password(32), $email);
        if (is_wp_error($uid)) $fail('correo');
        $user = get_user_by('id', $uid);
        $user->set_role('customer');
        if (!empty($info['name'])) update_user_meta($uid, 'display_name', sanitize_text_field($info['name']));
    }
    update_user_meta($user->ID, '_g3_google_sub', $sub);
    update_user_meta($user->ID, '_g3_auth_provider', 'google');
    wp_set_current_user($user->ID);
    wp_set_auth_cookie($user->ID, true);
    wp_safe_redirect(wc_get_page_permalink('myaccount'));
    exit;
});
/**
 * Puerta de acceso: con la política activa, quien tenga sesión iniciada y aún
 * no haya activado su autenticador solo puede estar en la página del
 * autenticador (y salir). Es un requisito de USO de la plataforma, previo a
 * comprar — nunca un paso dentro del pago.
 */
add_action('template_redirect', function () {
    if (!is_user_logged_in() || is_admin() || wp_doing_ajax() || wp_doing_cron()) return;
    if (!g3_access_policy_on()) return;
    $uid = get_current_user_id();
    if (g3_2fa_active($uid)) return;
    global $wp;
    $en2fa = isset($wp->query_vars['goldt-2fa']) || (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('goldt-2fa'));
    $enSalir = isset($wp->query_vars['customer-logout']) || (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('customer-logout'));
    if ($en2fa || $enSalir) return;
    if (function_exists('wc_add_notice')) wc_add_notice('Un paso de seguridad antes de usar la tienda: activa tu autenticador en el móvil. Es el control de acceso de la plataforma; después de esto, comprar y pagar es directo.', 'notice');
    wp_safe_redirect(wc_get_account_endpoint_url('goldt-2fa'));
    exit;
});
add_action('admin_notices', function () {
    if (!current_user_can('manage_woocommerce') && !current_user_can('manage_options')) return;
    if (!g3_access_policy_on()) return;
    if (g3_2fa_active(get_current_user_id())) return;
    echo '<div class="notice notice-warning"><p><strong>GOLDT Pay:</strong> tu cuenta de administrador/gestor aún no tiene el autenticador activo. Es requisito de la plataforma y sin él no podrás aplicar cambios críticos de la pasarela. <a href="' . esc_url(wc_get_account_endpoint_url('goldt-2fa')) . '">Activar mi autenticador</a></p></div>';
});

// ════════════════════════════════════════════════════════════════════════
// Web3 primero + SIWE (Fase E) — Keccak-256 propio (verificado contra los
// vectores oficiales y contra el topic de Transfer) y recuperación de firmas
// secp256k1 con GMP (verificada contra vectores generados con ethers).
// Acceso con billetera: la firma es un mensaje de verificación (sin gas,
// sin mover fondos) y solo entra si la billetera ya fue vinculada a una
// cuenta desde dentro de la sesión. Nada de esto custodia claves.
// ════════════════════════════════════════════════════════════════════════
function g3_keccak_f1600(&$st) {
    $RC = [
        [0x00000001, 0x00000000], [0x00008082, 0x00000000], [0x0000808A, 0x80000000], [0x80008000, 0x80000000],
        [0x0000808B, 0x00000000], [0x80000001, 0x00000000], [0x80008081, 0x80000000], [0x00008009, 0x80000000],
        [0x0000008A, 0x00000000], [0x00000088, 0x00000000], [0x80008009, 0x00000000], [0x8000000A, 0x00000000],
        [0x8000808B, 0x00000000], [0x0000008B, 0x80000000], [0x00008089, 0x80000000], [0x00008003, 0x80000000],
        [0x00008002, 0x80000000], [0x00000080, 0x80000000], [0x0000800A, 0x00000000], [0x8000000A, 0x80000000],
        [0x80008081, 0x80000000], [0x00008080, 0x80000000], [0x80000001, 0x00000000], [0x80008008, 0x80000000],
    ];
    $R = [[0,36,3,41,18],[1,44,10,45,2],[62,6,43,15,61],[28,55,25,21,56],[27,20,39,8,14]];
    $rot = function ($lane, $n) {
        [$lo, $hi] = $lane;
        if ($n === 0) return [$lo, $hi];
        if ($n >= 32) { [$lo, $hi] = [$hi, $lo]; $n -= 32; }
        if ($n === 0) return [$lo, $hi];
        return [(($lo << $n) | ($hi >> (32 - $n))) & 0xFFFFFFFF, (($hi << $n) | ($lo >> (32 - $n))) & 0xFFFFFFFF];
    };
    for ($round = 0; $round < 24; $round++) {
        $C = [];
        for ($x = 0; $x < 5; $x++) {
            $lo = 0; $hi = 0;
            for ($y = 0; $y < 5; $y++) { $lo ^= $st[$x + 5 * $y][0]; $hi ^= $st[$x + 5 * $y][1]; }
            $C[$x] = [$lo, $hi];
        }
        for ($x = 0; $x < 5; $x++) {
            $d = $rot($C[($x + 1) % 5], 1);
            $D = [$C[($x + 4) % 5][0] ^ $d[0], $C[($x + 4) % 5][1] ^ $d[1]];
            for ($y = 0; $y < 5; $y++) { $st[$x + 5 * $y][0] ^= $D[0]; $st[$x + 5 * $y][1] ^= $D[1]; }
        }
        $B = array_fill(0, 25, [0, 0]);
        for ($x = 0; $x < 5; $x++) for ($y = 0; $y < 5; $y++) $B[$y + 5 * ((2 * $x + 3 * $y) % 5)] = $rot($st[$x + 5 * $y], $R[$x][$y]);
        for ($x = 0; $x < 5; $x++) for ($y = 0; $y < 5; $y++) {
            $i = $x + 5 * $y; $i1 = ($x + 1) % 5 + 5 * $y; $i2 = ($x + 2) % 5 + 5 * $y;
            $st[$i] = [$B[$i][0] ^ ((~$B[$i1][0] & 0xFFFFFFFF) & $B[$i2][0]), $B[$i][1] ^ ((~$B[$i1][1] & 0xFFFFFFFF) & $B[$i2][1])];
        }
        $st[0][0] ^= $RC[$round][0];
        $st[0][1] ^= $RC[$round][1];
    }
}
function g3_keccak256($data) {
    $rate = 136;
    $st = array_fill(0, 25, [0, 0]);
    $absorb = function ($block) use (&$st) {
        $len = strlen($block);
        for ($i = 0; $i < $len; $i++) {
            $lane = intdiv($i, 8); $pos = $i % 8; $b = ord($block[$i]);
            if ($pos < 4) $st[$lane][0] ^= $b << (8 * $pos); else $st[$lane][1] ^= $b << (8 * ($pos - 4));
        }
        g3_keccak_f1600($st);
    };
    $offset = 0; $total = strlen($data);
    while ($total - $offset >= $rate) { $absorb(substr($data, $offset, $rate)); $offset += $rate; }
    $rest = substr($data, $offset);
    $last = str_pad($rest, $rate, "\0");
    $last[strlen($rest)] = chr(ord($last[strlen($rest)]) | 0x01);
    $last[$rate - 1] = chr(ord($last[$rate - 1]) | 0x80);
    $absorb($last);
    $out = '';
    for ($lane = 0; $lane < 4; $lane++) {
        for ($j = 0; $j < 4; $j++) $out .= chr(($st[$lane][0] >> (8 * $j)) & 0xFF);
        for ($j = 0; $j < 4; $j++) $out .= chr(($st[$lane][1] >> (8 * $j)) & 0xFF);
    }
    return bin2hex($out);
}
function g3_ec_add($P, $Q) {
    if ($P === null) return $Q;
    if ($Q === null) return $P;
    $p = gmp_init('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F', 16);
    [$x1, $y1] = $P; [$x2, $y2] = $Q;
    if (gmp_cmp($x1, $x2) === 0) {
        if (gmp_cmp(gmp_mod(gmp_add($y1, $y2), $p), 0) === 0) return null;
        $m = gmp_mul(gmp_invert(gmp_mod(gmp_mul(2, $y1), $p), $p), gmp_mul(3, gmp_powm($x1, 2, $p)));
    } else {
        $m = gmp_mul(gmp_invert(gmp_mod(gmp_sub($x2, $x1), $p), $p), gmp_sub($y2, $y1));
    }
    $m = gmp_mod($m, $p); if (gmp_cmp($m, 0) < 0) $m = gmp_add($m, $p);
    $x3 = gmp_mod(gmp_sub(gmp_sub(gmp_powm($m, 2, $p), $x1), $x2), $p); if (gmp_cmp($x3, 0) < 0) $x3 = gmp_add($x3, $p);
    $y3 = gmp_mod(gmp_sub(gmp_mul($m, gmp_sub($x1, $x3)), $y1), $p); if (gmp_cmp($y3, 0) < 0) $y3 = gmp_add($y3, $p);
    return [$x3, $y3];
}
function g3_ec_mul($P, $k) {
    $R = null; $bits = gmp_strval($k, 2);
    for ($i = 0; $i < strlen($bits); $i++) {
        $R = g3_ec_add($R, $R);
        if ($bits[$i] === '1') $R = g3_ec_add($R, $P);
    }
    return $R;
}
function g3_ec_recover($hashHex, $rHex, $sHex, $recid) {
    $p = gmp_init('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F', 16);
    $n = gmp_init('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141', 16);
    $G = [gmp_init('79BE667EF9DCBBAC55A06295CE870B07029BFCDB2DCE28D959F2815B16F81798', 16), gmp_init('483ADA7726A3C4655DA4FBFC0E1108A8FD17B448A68554199C47D08FFB10D4B8', 16)];
    $r = gmp_init($rHex, 16); $s = gmp_init($sHex, 16); $e = gmp_init($hashHex, 16);
    $y2 = gmp_mod(gmp_add(gmp_powm($r, 3, $p), 7), $p);
    $y = gmp_powm($y2, gmp_div_q(gmp_add($p, 1), 4), $p);
    if (intval(gmp_strval(gmp_mod($y, 2))) !== $recid) $y = gmp_sub($p, $y);
    $rInv = gmp_invert($r, $n);
    $sR = g3_ec_mul([$r, $y], $s);
    $eG = g3_ec_mul($G, $e);
    $Q = g3_ec_mul(g3_ec_add($sR, [$eG[0], gmp_sub($p, $eG[1])]), $rInv);
    if ($Q === null) return '';
    $qx = str_pad(gmp_strval($Q[0], 16), 64, '0', STR_PAD_LEFT);
    $qy = str_pad(gmp_strval($Q[1], 16), 64, '0', STR_PAD_LEFT);
    return '0x' . substr(g3_keccak256(hex2bin($qx . $qy)), -40);
}
function g3_recover_address($message, $sigHex) {
    if (!preg_match('/^0x[0-9a-fA-F]{130}$/', (string) $sigHex)) return '';
    $sig = hex2bin(substr($sigHex, 2));
    $v = ord($sig[64]); $recid = $v >= 27 ? $v - 27 : $v;
    if ($recid > 1) return '';
    $hash = g3_keccak256("\x19Ethereum Signed Message:\n" . strlen($message) . $message);
    return g3_ec_recover($hash, bin2hex(substr($sig, 0, 32)), bin2hex(substr($sig, 32, 32)), $recid);
}
function g3_siwe_message($nonce) {
    return "GOLDT Pay quiere verificar tu billetera.\n\nDominio: " . wp_parse_url(home_url(), PHP_URL_HOST) . "\nNonce: $nonce\nCadena: BSC Testnet (97)";
}
function g3_siwe_issue_nonce($purpose) {
    $nonce = wp_generate_password(16, false);
    set_transient('g3_siwe_' . $nonce, $purpose . '|' . get_current_user_id(), 5 * MINUTE_IN_SECONDS);
    return $nonce;
}
function g3_siwe_consume_nonce($nonce, $purpose) {
    $v = get_transient('g3_siwe_' . $nonce);
    if (!$v) return false;
    delete_transient('g3_siwe_' . $nonce);
    [$p, $uid] = array_pad(explode('|', (string) $v), 2, '0');
    if ($p !== $purpose) return false;
    if ($purpose === 'link' && intval($uid) !== get_current_user_id()) return false;
    return true;
}
function g3_user_by_wallet($addr) {
    $us = get_users(['meta_key' => '_g3_wallet', 'meta_value' => strtolower((string) $addr), 'number' => 1]);
    return $us ? $us[0] : null;
}
add_action('wp_ajax_g3_siwe_nonce', 'g3_ajax_siwe_nonce');
add_action('wp_ajax_nopriv_g3_siwe_nonce', 'g3_ajax_siwe_nonce');
function g3_ajax_siwe_nonce() {
    $purpose = sanitize_text_field(wp_unslash($_POST['purpose'] ?? 'login'));
    if (!in_array($purpose, ['login', 'link'], true)) wp_send_json_error(['msg' => 'Propósito no válido.']);
    if ($purpose === 'link' && !is_user_logged_in()) wp_send_json_error(['msg' => 'Inicia sesión primero.']);
    $nonce = g3_siwe_issue_nonce($purpose);
    wp_send_json_success(['nonce' => $nonce, 'message' => g3_siwe_message($nonce)]);
}
add_action('wp_ajax_g3_siwe_link', function () {
    $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
    $sig = sanitize_text_field(wp_unslash($_POST['signature'] ?? ''));
    if (!g3_siwe_consume_nonce($nonce, 'link')) wp_send_json_error(['msg' => 'El desafío expiró o no es válido: inténtalo de nuevo.']);
    $addr = g3_recover_address(g3_siwe_message($nonce), $sig);
    if (!$addr) wp_send_json_error(['msg' => 'La firma no se pudo verificar.']);
    $otro = g3_user_by_wallet($addr);
    if ($otro && $otro->ID !== get_current_user_id()) wp_send_json_error(['msg' => 'Esa billetera ya está vinculada a otra cuenta.']);
    update_user_meta(get_current_user_id(), '_g3_wallet', strtolower($addr));
    wp_send_json_success(['msg' => 'Billetera vinculada: ' . $addr, 'address' => $addr]);
});
add_action('wp_ajax_nopriv_g3_siwe_login', function () {
    $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
    $sig = sanitize_text_field(wp_unslash($_POST['signature'] ?? ''));
    if (!g3_siwe_consume_nonce($nonce, 'login')) wp_send_json_error(['msg' => 'El desafío expiró o no es válido: inténtalo de nuevo.']);
    $addr = g3_recover_address(g3_siwe_message($nonce), $sig);
    if (!$addr) wp_send_json_error(['msg' => 'La firma no se pudo verificar.']);
    $user = g3_user_by_wallet($addr);
    if (!$user) wp_send_json_error(['msg' => 'Esta billetera no está vinculada a ninguna cuenta. Entra con tu contraseña y vincúlala en Mi cuenta → Billetera Web3.']);
    wp_set_current_user($user->ID);
    wp_set_auth_cookie($user->ID, true);
    wp_send_json_success(['msg' => 'Sesión iniciada con tu billetera.', 'redirect' => wc_get_page_permalink('myaccount')]);
});
add_action('init', function () { add_rewrite_endpoint('goldt-wallet', EP_ROOT | EP_PAGES); });
add_filter('woocommerce_account_menu_items', function ($items) {
    $items['goldt-wallet'] = 'Billetera Web3';
    return $items;
});
add_action('wp_enqueue_scripts', function () {
    if (function_exists('is_account_page') && is_account_page()) {
        wp_enqueue_script('ethers', 'https://cdn.jsdelivr.net/npm/ethers@6.13.4/dist/ethers.umd.min.js', [], '6.13.4', true);
        wp_enqueue_script('g3-siwe', plugins_url('assets/siwe.js', __FILE__), ['ethers'], '1.6.0', true);
        wp_localize_script('g3-siwe', 'G3SIWE', ['ajax' => admin_url('admin-ajax.php')]);
    }
});
add_action('woocommerce_login_form_end', function () {
    echo '<p><button type="button" id="g3-siwe-login-btn" class="button" style="width:100%">Acceder con tu billetera (Web3)</button></p>';
    echo '<p id="g3-siwe-msg" style="font-size:.9em"></p>';
    echo '<p style="font-size:.8em;opacity:.75">Solo si ya vinculaste tu billetera a tu cuenta. Firmarás un mensaje de verificación: no cuesta gas ni mueve fondos.</p>';
});
add_action('woocommerce_account_goldt-wallet_endpoint', function () {
    $uid = get_current_user_id();
    if (!empty($_POST['g3_unlink']) && isset($_POST['g3_unlink_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['g3_unlink_nonce'])), 'g3_unlink')) {
        delete_user_meta($uid, '_g3_wallet');
        echo '<p>Billetera desvinculada.</p>';
    }
    $addr = get_user_meta($uid, '_g3_wallet', true);
    echo '<h3>Billetera Web3</h3>';
    if ($addr) {
        echo '<p>Tu billetera vinculada: <code>' . esc_html($addr) . '</code>. Con ella puedes acceder sin contraseña (botón «Acceder con tu billetera» en el formulario de acceso).</p>';
        echo '<form method="post"><input type="hidden" name="g3_unlink_nonce" value="' . esc_attr(wp_create_nonce('g3_unlink')) . '"><p><button class="button" name="g3_unlink" value="1">Desvincular billetera</button></p></form>';
    } else {
        echo '<p>Aún no tienes billetera vinculada. Vincularla te permite acceder firmando un mensaje con tu billetera (sin gas, sin mover fondos) y deja tu cuenta lista para el mundo Web3.</p>';
        echo '<p><button type="button" id="g3-link-btn" class="button alt">Vincular mi billetera</button></p><p id="g3-siwe-msg" style="font-size:.9em"></p>';
    }
});

// Moneda base por producto: campo VACÍO por defecto (sin moneda obligatoria).
// El comerciante elige la moneda base de cada producto; el precio que escribe
// en la ficha se entiende denominado en esa moneda y la pasarela lo cotiza
// contra el canal fijo del Oráculo en la moneda de pago que elija el cliente.
add_action('add_meta_boxes', function () {
    add_meta_box('g3_base_iso', 'Moneda base del producto', function ($post) {
        $cur = (string) get_post_meta($post->ID, '_g3_base_iso', true);
        echo '<p><select name="_g3_base_iso" style="width:100%">';
        echo '<option value="">— Sin moneda base (elegir) —</option>';
        echo '<optgroup label="Tokens ISO_f del ecosistema">';
        foreach (g3_registry() as $iso => $t) {
            echo '<option value="' . esc_attr($iso) . '"' . selected($cur, $iso, false) . '>' . esc_html($iso . '_f — ' . $iso) . '</option>';
        }
        echo '</optgroup>';
        $gwTmp = new WC_Gateway_Goldt_Web3();
        $libres = g3_free_tokens($gwTmp);
        if ($libres) {
            echo '<optgroup label="Tokens libres declarados por la tienda">';
            foreach ($libres as $t) {
                $val = 'FREE:' . $t['address'];
                echo '<option value="' . esc_attr($val) . '"' . selected($cur, $val, false) . '>' . esc_html($t['symbol'] . ' — token libre (precio en ese token)') . '</option>';
            }
            echo '</optgroup>';
        }
        echo '</select></p>';
        echo '<p style="font-size:.85em;opacity:.8">El precio de esta ficha se entiende en esta moneda. Sin moneda base, la pasarela Web3 no puede cotizar el producto. Base ISO_f: cotiza por el canal fijo del Oráculo. Base libre: el precio está denominado en ese token y convierte por la tasa declarada de la tienda.</p>';
        wp_nonce_field('g3_base_iso_save', 'g3_base_iso_nonce');
    }, 'product', 'side');
});
add_action('save_post_product', function ($post_id) {
    if (!isset($_POST['g3_base_iso_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['g3_base_iso_nonce'])), 'g3_base_iso_save')) return;
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    $val = sanitize_text_field(wp_unslash($_POST['_g3_base_iso'] ?? ''));
    if ($val && stripos($val, 'FREE:') === 0) {
        $val = preg_match('/^FREE:0x[0-9a-fA-F]{40}$/', $val) ? 'FREE:' . substr($val, 5) : '';
    } else {
        $val = strtoupper($val);
        if ($val && !isset(g3_registry()[$val])) $val = '';
    }
    update_post_meta($post_id, '_g3_base_iso', $val);
});

// Instrucciones de pago en la página del pedido (order-pay y gracias)
function g3_render_instructions($order) {
    // El hook woocommerce_thankyou_<pasarela> pasa el ID del pedido, no el
    // objeto: sin esta conversión la función moría y las instrucciones de
    // pago nunca se dibujaban (hallazgo de la campaña del Asesor, 2026-11-27).
    if (is_numeric($order)) $order = wc_get_order(intval($order));
    if (!$order || $order->get_payment_method() !== 'goldt_web3') return;
    if ($order->get_status() === 'processing' || $order->get_status() === 'completed') {
        echo '<section><h2>Pago Web3 verificado</h2><p>Transacción: <code>' . esc_html($order->get_meta('_g3_txid')) . '</code></p></section>';
        return;
    }
    $amount = floatval($order->get_meta('_g3_amount'));
    $symbol = $order->get_meta('_g3_token');
    $collector = $order->get_meta('_g3_collector');
    $expires = intval($order->get_meta('_g3_quote_expires'));
    wp_enqueue_script('ethers', 'https://cdn.jsdelivr.net/npm/ethers@6.13.4/dist/ethers.umd.min.js', [], '6.13.4', true);
    wp_enqueue_script('g3-qrcode', plugins_url('assets/qrcode.js', __FILE__), [], '1.4.4', true);
    $gwTmp = new WC_Gateway_Goldt_Web3();
    $wcId = trim((string) $gwTmp->get_option('wc_project_id'));
    if ($wcId) wp_enqueue_script('g3-wc', plugins_url('assets/wc-provider.js', __FILE__), [], '2.21.1', true);
    wp_enqueue_script('g3-pay', plugins_url('assets/pay.js', __FILE__), ['ethers', 'g3-qrcode'], '1.8.4', true);
    wp_localize_script('g3-pay', 'G3PAY', [
        'ajax' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('g3_verify'),
        'order' => $order->get_id(),
        'key' => $order->get_order_key(),
        'token' => $order->get_meta('_g3_token_address'),
        'decimals' => intval($order->get_meta('_g3_decimals') ?: 18),
        'amount' => (string) $amount,
        'collector' => $collector,
        'symbol' => $symbol,
        'wcProjectId' => $wcId,
    ]);
    echo '<section><h2>Paga con ' . esc_html($symbol) . ' (BSC Testnet)</h2>';
    echo '<p>Monto exacto: <strong>' . esc_html(number_format($amount, 6)) . ' ' . esc_html($symbol) . '</strong><br>';
    echo 'Billetera recaudadora: <code>' . esc_html($collector) . '</code><br>';
    $payerDecl = (string) $order->get_meta('_g3_payer');
    if ($payerDecl !== '') echo 'Billetera pagadora declarada: <code>' . esc_html($payerDecl) . '</code> — <strong>paga desde esa billetera</strong>: un pago desde otra no se aceptará.<br>';
    echo 'Cotización vigente hasta: <strong>' . esc_html(date_i18n('H:i:s', $expires)) . '</strong></p>';
    $quotes = json_decode((string) $order->get_meta('_g3_quotes'), true);
    if (is_array($quotes) && $quotes) {
        echo '<p style="font-size:.9em">Cotización del <strong>canal fijo no volátil</strong> del Oráculo (la tasa no cambia en toda la ventana UTC, hasta ' . esc_html($order->get_meta('_g3_window_end')) . '):<br>';
        foreach ($quotes as $q) {
            echo '· ' . esc_html(number_format(floatval($q['amount_from']), 2)) . ' ' . esc_html($q['from']) . ' → <strong>' . esc_html(number_format(floatval($q['amount_to']), 6)) . ' ' . esc_html($q['to_label'] ?? $symbol) . '</strong><br>';
        }
        echo '</p>';
    }
    $uri681 = g3_payment_uri($order->get_meta('_g3_token_address'), $collector, $amount, intval($order->get_meta('_g3_decimals') ?: 18));
    // Vías de pago SEPARADAS (v1.8): el cliente elige UNA vía y solo ve los
    // pasos de esa vía. Mezclarlas en una sola pantalla confundía y parecía
    // pedir pasos extra: cada vía es completa en sí misma.
    echo '<div class="g3-routes">';
    echo '<p><strong>Elige tu vía de pago</strong> (cada vía es completa; no se combinan):</p>';
    echo '<p style="margin:.3em 0"><label><input type="radio" name="g3_route" value="metamask" checked> <strong>Vía 1 · MetaMask</strong> — pagas aquí mismo, en este navegador, con una sola confirmación en tu billetera. La más directa.</label></p>';
    echo '<p style="margin:.3em 0"><label><input type="radio" name="g3_route" value="qr"> <strong>Vía 2 · QR de pago</strong> — escaneas un código con la billetera de tu teléfono; el pago se abre ya rellenado, firmas en el móvil y pegas el hash para verificar.</label></p>';
    if ($wcId) echo '<p style="margin:.3em 0"><label><input type="radio" name="g3_route" value="walletconnect"> <strong>Vía 3 · WalletConnect</strong> — escaneas un código de conexión con tu billetera; firmas en el móvil y el hash regresa solo, sin pegar nada.</label></p>';
    echo '<p style="margin:.3em 0"><label><input type="radio" name="g3_route" value="manual"> <strong>Vía ' . ($wcId ? '4' : '3') . ' · Manual</strong> — haces la transferencia por tu cuenta, con los datos exactos, y pegas el hash para verificar.</label></p>';
    // Panel MetaMask
    echo '<div class="g3-panel" data-route="metamask" style="border:1px solid #ddd;border-radius:8px;padding:1em;margin:.8em 0">';
    echo '<p style="font-size:.9em">Billetera: <span id="g3-wallet-addr">sin conectar</span></p>';
    echo '<p><button type="button" id="g3-pay-btn" class="button alt">Pagar con MetaMask</button></p>';
    echo '<p style="font-size:.85em;opacity:.8">Sin pasos extra: conectas, confirmas la transferencia en tu billetera y la verificación en cadena corre sola.</p></div>';
    // Panel QR EIP-681
    echo '<div class="g3-panel" data-route="qr" hidden style="border:1px solid #ddd;border-radius:8px;padding:1em;margin:.8em 0">';
    echo '<p>Escanea este código con tu billetera (MetaMask Mobile, Trust Wallet…): la transferencia se abre <strong>ya rellenada</strong> con el token, el destino y el monto exacto. La firmas en tu teléfono.</p>';
    echo '<div data-qr-uri="' . esc_attr($uri681) . '" style="width:220px;max-width:60vw;background:#fff;padding:6px"></div>';
    echo '<p style="font-size:.8em;opacity:.75;word-break:break-all">URI de pago (EIP-681): ' . esc_html($uri681) . '</p>';
    echo '<p>Después de firmar en tu teléfono, pega aquí el hash de la transacción:<br><input type="text" class="g3-txid" placeholder="0x…" style="width:100%;max-width:520px;font-family:monospace"> ';
    echo '<button type="button" class="button g3-verify-btn">Verificar en cadena</button></p></div>';
    // Panel WalletConnect
    if ($wcId) {
        echo '<div class="g3-panel" data-route="walletconnect" hidden style="border:1px solid #ddd;border-radius:8px;padding:1em;margin:.8em 0">';
        echo '<p>Al pulsar el botón se abre el código de WalletConnect: lo escaneas con tu billetera, apruebas la conexión y firmas el pago en tu teléfono. <strong>El hash regresa solo</strong> a esta página y la verificación corre automática: no tienes que pegar nada.</p>';
        echo '<p><button type="button" id="g3-wc-btn" class="button alt">Pagar con WalletConnect</button></p></div>';
    }
    // Panel manual
    echo '<div class="g3-panel" data-route="manual" hidden style="border:1px solid #ddd;border-radius:8px;padding:1em;margin:.8em 0">';
    echo '<p>Transfiere <strong>exactamente</strong> estos datos desde tu billetera:</p>';
    echo '<p style="font-family:monospace;font-size:.9em">Red: BSC Testnet (97)<br>Contrato del token: ' . esc_html($order->get_meta('_g3_token_address')) . '<br>Destino: ' . esc_html($collector) . '<br>Monto: ' . esc_html(number_format($amount, 6)) . ' ' . esc_html($symbol) . '</p>';
    echo '<p>Luego pega aquí el hash de tu transacción:<br><input type="text" class="g3-txid" placeholder="0x…" style="width:100%;max-width:520px;font-family:monospace"> ';
    echo '<button type="button" class="button g3-verify-btn">Verificar en cadena</button></p></div>';
    echo '<p id="g3-msg" style="font-size:.9em"></p>';
    echo '<p style="font-size:.85em;opacity:.8">En todas las vías, el pedido se marca pagado solo cuando el servidor confirma el recibo en la cadena (contrato, destinatario, monto y confirmaciones): nadie puede pagarlo desde el navegador.</p></div></section>';
}
add_action('woocommerce_thankyou_goldt_web3', 'g3_render_instructions');
// HALLAZGO-3 (campaña del Asesor, 2026-11-27): en temas de bloques,
// WooCommerce impone sus plantillas de bloque «page-checkout» y
// «order-confirmation», que NO ejecutan los hooks clásicos: la página de
// confirmación mostraba un «Great news!» genérico y las vías de pago de
// esta pasarela (MetaMask / QR / WalletConnect / manual) no se desplegaban
// NUNCA para el cliente. La pasarela está construida sobre el flujo
// clásico ([woocommerce_checkout] y su página de gracias), así que con la
// pasarela activa esas dos plantillas de bloque se retiran del registro y
// manda el contenido de la página de la tienda.
add_filter('get_block_templates', function ($templates) {
    if (!is_array($templates)) return $templates;
    // Las plantillas de WooCommerce se registran con el prefijo del tema
    // activo (p. ej. «tema//page-checkout»): se identifican por su slug.
    return array_values(array_filter($templates, function ($t) {
        $slug = is_object($t) ? ($t->slug ?? '') : '';
        return !in_array($slug, ['page-checkout', 'order-confirmation'], true);
    }));
}, 10);
add_filter('get_block_template', function ($template, $id) {
    $slug = is_string($id) && strpos($id, '//') !== false ? substr($id, strpos($id, '//') + 2) : $id;
    if (in_array($slug, ['page-checkout', 'order-confirmation'], true)) return null;
    return $template;
}, 10, 2);
add_action('admin_notices', function () {
    if (!current_user_can('manage_woocommerce')) return;
    $tema = wp_get_theme();
    if (!$tema || !$tema->is_block_theme()) return;
    echo '<div class="notice notice-info"><p><strong>GOLDT Pay:</strong> este tema es de bloques y WooCommerce impone ahí sus plantillas de bloque de pago y confirmación, que no muestran las vías de pago de la pasarela. Mientras la pasarela esté instalada, esas dos plantillas quedan retiradas y se usa el flujo clásico de WooCommerce (la página de pago con el shortcode <code>[woocommerce_checkout]</code>).</p></div>';
});
add_action('woocommerce_order_details_after_order_table', function ($order) {
    if (is_wc_endpoint_url('view-order') || is_checkout_pay_page()) g3_render_instructions($order);
});

// AJAX: verificar (con clave de pedido) y re-cotizar
add_action('wp_ajax_g3_verify', 'g3_ajax_verify');
add_action('wp_ajax_nopriv_g3_verify', 'g3_ajax_verify');
function g3_ajax_verify() {
    check_ajax_referer('g3_verify', 'nonce');
    $order = wc_get_order(intval($_POST['order'] ?? 0));
    if (!$order || $order->get_order_key() !== sanitize_text_field(wp_unslash($_POST['key'] ?? ''))) wp_send_json_error(['msg' => 'Pedido no válido.']);
    if (isset($_POST['requote'])) {
        if ($order->get_status() !== 'on-hold' && $order->get_status() !== 'pending') wp_send_json_error(['msg' => 'Este pedido ya no admite re-cotización.']);
        $gw = new WC_Gateway_Goldt_Web3();
        $target = (string) $order->get_meta('_g3_pay_iso');
        if ($order->get_meta('_g3_pay_kind') === 'free') {
            $ft = g3_free_token_by_address($gw, (string) $order->get_meta('_g3_token_address'));
            if (!$ft) wp_send_json_error(['msg' => 'El token libre de este pedido ya no está declarado en la pasarela: no se puede re-cotizar.']);
            $target = $ft;
        }
        [$amount, $quotes] = g3_quote_order($gw, $order, $target);
        if ($amount === null) wp_send_json_error(['msg' => is_string($quotes) ? $quotes : 'No se pudo re-cotizar contra el canal fijo.']);
        $order->update_meta_data('_g3_amount', $amount);
        $order->update_meta_data('_g3_quotes', wp_json_encode($quotes));
        $order->update_meta_data('_g3_window_end', $quotes[0]['window_end'] ?? '');
        $order->update_meta_data('_g3_quote_expires', time() + intval($gw->get_option('ttl_minutes') ?: 10) * 60);
        $order->update_meta_data('_g3_from_block', g3_block_number());
        $order->save();
        wp_send_json_success(['msg' => 'Cotización renovada. Recarga la página para ver el nuevo monto y pagar.']);
    }
    $txid = isset($_POST['txid']) ? sanitize_text_field(wp_unslash($_POST['txid'])) : '';
    if ($txid && preg_match('/^0x[0-9a-fA-F]{64}$/', $txid)) { $order->update_meta_data('_g3_txid_candidate', strtolower($txid)); $order->save(); }
    [$estado, $detalle] = g3_verify_order($order, $txid ?: null);
    if ($estado === 'pagado') wp_send_json_success(['msg' => 'Pago verificado en cadena. ¡Gracias!', 'txid' => $detalle]);
    if ($estado === 'cotizacion_vencida') wp_send_json_error(['msg' => $detalle, 'requote' => true]);
    wp_send_json_error(['msg' => $detalle ?: 'Todavía no se detecta el pago.']);
}

// Barrido por cron cada 5 minutos
add_filter('cron_schedules', function ($s) { $s['g3_5min'] = ['interval' => 300, 'display' => 'Cada 5 minutos (G3)']; return $s; });
add_action('init', function () { if (!wp_next_scheduled('g3_verify_sweep')) wp_schedule_event(time() + 300, 'g3_5min', 'g3_verify_sweep'); });
add_action('g3_verify_sweep', function () {
    $orders = wc_get_orders(['status' => 'on-hold', 'payment_method' => 'goldt_web3', 'limit' => 20]);
    foreach ($orders as $o) g3_verify_order($o);
});
