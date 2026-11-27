<?php
/**
 * Plugin Name: Pasarela Web3 GOLDT (piloto testnet)
 * Description: Pasarela de pago WooCommerce para tokens ISO_f mapeados del ecosistema, en BSC Testnet. REGLA DEL CONSTRUCTOR: la cotización se pide al canal de precios NO VOLÁTIL del Oráculo (matriz fija por ventana UTC de 24 h, cálculo en el Oráculo) y por diseño NUNCA al mercado en vivo. Cada producto elige su moneda base (sin moneda por defecto) y cada token ISO_f vale 1:1 con su unidad ISO. Verificación de pagos en cadena por RPC. Solo lectura onchain: nunca custodia claves ni firma.
 * Version: 1.4.1
 * Author: Ecosistema GOLDVE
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
 * Cotiza un pedido completo contra el canal fijo: agrupa los importes por la
 * moneda base que cada producto eligió (metadato _g3_base_iso; vacío = sin
 * moneda, y un producto sin moneda base NO se puede cotizar) y pide al Oráculo
 * la conversión de cada grupo a la moneda de pago elegida. Los tokens ISO_f
 * valen 1:1 con su unidad: el monto a pagar es el importe convertido a esa unidad.
 * Devuelve [monto, cotizaciones] o [null, mensaje_de_error].
 */
function g3_quote_order($gateway, $order, $payIso) {
    $bases = [];
    foreach ($order->get_items() as $item) {
        $base = strtoupper((string) get_post_meta($item->get_product_id(), '_g3_base_iso', true));
        if (!$base) return [null, 'El producto «' . $item->get_name() . '» no tiene moneda base elegida: el comerciante debe fijarla en la ficha del producto (sin moneda no hay cotización).'];
        if (!isset(g3_registry()[$base])) return [null, 'La moneda base «' . $base . '» del producto «' . $item->get_name() . '» no es un ISO_f mapeado.'];
        $bases[$base] = ($bases[$base] ?? 0) + floatval($item->get_total());
    }
    if (!$bases) return [null, 'El pedido no tiene importes que cotizar.'];
    $total = 0.0; $quotes = [];
    foreach ($bases as $base => $sub) {
        if ($sub <= 0) continue;
        $q = g3_fixed_quote($gateway, $base, $payIso, $sub);
        if (!$q) return [null, 'El canal fijo del Oráculo no pudo cotizar ' . $base . ' → ' . $payIso . '_f (sin tasa en la matriz de la ventana o canal no disponible). No se usa mercado en vivo: inténtalo más tarde.'];
        $total += floatval($q['amount_to']);
        $quotes[] = $q;
    }
    return [$total, $quotes];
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
    foreach (($receipt['logs'] ?? []) as $log) {
        if (strtolower($log['address']) !== $tokenAddr) continue;
        if (($log['topics'][0] ?? '') !== G3_TRANSFER_TOPIC) continue;
        if (strtolower($log['topics'][2] ?? '') !== $topicTo) continue;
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
                'accepted_isos' => ['title' => 'Monedas de pago aceptadas (ISO)', 'type' => 'textarea', 'description' => 'Códigos ISO en JSON que eliges aceptar, p. ej. ["USD","EUR","VES"]. Solo se admiten los ISO_f mapeados del ecosistema; cualquier otro código se descarta. Vacío = ninguna moneda habilitada: no hay moneda por defecto ni obligatoria, la elección es del comerciante.', 'default' => ''],
                'fixed_api' => ['title' => 'Canal fijo del Oráculo (URL)', 'type' => 'text', 'default' => 'https://oraculo.criptoinversiones.net/api/fixed_rates.php', 'description' => 'Endpoint del canal de precios NO VOLÁTIL (matriz fija por ventana UTC de 24 h). La pasarela cotiza solo contra este canal; nunca contra el mercado en vivo.'],
                'require_2fa' => ['title' => 'Exigir autenticador (2FA)', 'type' => 'checkbox', 'label' => 'Exigir cuenta con sesión iniciada y autenticador activo para pagar con tokens', 'default' => 'yes', 'description' => 'Política por defecto de la casa: el autenticador protege la cuenta (no firma transacciones; firmar es de la billetera).'],
                'admin_totp' => ['title' => 'Tu código 2FA (solo cambios críticos)', 'type' => 'text', 'default' => '', 'description' => 'Si tu cuenta de administrador tiene el autenticador activo, los cambios de billetera recaudadora, monedas aceptadas o canal fijo exigen tu código de 6 dígitos (o uno de respaldo). El código no se guarda.'],
            ];
        }
        public function process_admin_options() {
            $posted = isset($_POST['woocommerce_goldt_web3_accepted_isos']) ? (string) wp_unslash($_POST['woocommerce_goldt_web3_accepted_isos']) : '';
            $list = json_decode($posted, true);
            if (!is_array($list)) $list = array_filter(array_map('trim', explode(',', $posted)));
            $reg = g3_registry();
            $bad = [];
            foreach ($list as $c) if (!isset($reg[strtoupper((string) $c)])) $bad[] = $c;
            // Step-up 2FA: cambios críticos con el autenticador del propio administrador.
            $uid = get_current_user_id();
            $criticos = ['collector', 'accepted_isos', 'fixed_api'];
            $cambiaCritico = false;
            foreach ($criticos as $k) {
                $nuevo = isset($_POST['woocommerce_goldt_web3_' . $k]) ? (string) wp_unslash($_POST['woocommerce_goldt_web3_' . $k]) : null;
                if ($nuevo !== null && $nuevo !== (string) $this->get_option($k)) $cambiaCritico = true;
            }
            if ($cambiaCritico && g3_2fa_active($uid)) {
                $code = isset($_POST['woocommerce_goldt_web3_admin_totp']) ? sanitize_text_field(wp_unslash($_POST['woocommerce_goldt_web3_admin_totp'])) : '';
                if (!g3_2fa_check_user_code($uid, $code)) {
                    foreach ($criticos as $k) $_POST['woocommerce_goldt_web3_' . $k] = (string) $this->get_option($k);
                    if (class_exists('WC_Admin_Settings')) WC_Admin_Settings::add_error('Cambios críticos NO aplicados: falta tu código 2FA válido (billetera recaudadora, monedas aceptadas y canal fijo quedaron como estaban).');
                }
            }
            $_POST['woocommerce_goldt_web3_admin_totp'] = ''; // el código jamás se guarda
            parent::process_admin_options();
            if ($bad && class_exists('WC_Admin_Settings')) WC_Admin_Settings::add_error('Códigos descartados por no ser ISO_f mapeados: ' . implode(', ', $bad));
        }
        public function payment_fields() {
            echo '<p>' . esc_html($this->description) . '</p>';
            $tokens = g3_accepted_tokens($this);
            if (!$tokens) {
                echo '<p><strong>La tienda aún no habilita monedas de pago:</strong> el comerciante debe elegirlas en los ajustes de esta pasarela. No hay moneda por defecto.</p>';
                return;
            }
            echo '<label>Moneda de pago <select name="g3_token" style="width:100%">';
            foreach ($tokens as $t) {
                echo '<option value="' . esc_attr($t['iso']) . '">' . esc_html($t['symbol'] . ' — token ISO_f, 1:1 con su unidad ' . $t['iso']) . '</option>';
            }
            echo '</select></label>';
            echo '<p style="font-size:.85em;opacity:.8">El monto exacto lo calcula el Oráculo al confirmar el pedido, con la matriz del canal fijo no volátil (ventana UTC de 24 h): la tasa no cambia durante el día y no se usa el mercado en vivo.</p>';
        }
        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            $iso = isset($_POST['g3_token']) ? strtoupper(sanitize_text_field(wp_unslash($_POST['g3_token']))) : '';
            $token = null;
            foreach (g3_accepted_tokens($this) as $t) if ($t['iso'] === $iso) $token = $t;
            if (!$token) {
                wc_add_notice('Elige una moneda de pago válida entre las aceptadas por la tienda.', 'error');
                return ['result' => 'failure'];
            }
            if (($this->get_option('require_2fa') ?: 'yes') === 'yes') {
                if (!is_user_logged_in()) {
                    wc_add_notice('Para pagar con tokens debes iniciar sesión y tener activo tu autenticador (2FA): es la política por defecto de la tienda.', 'error');
                    return ['result' => 'failure'];
                }
                if (!g3_2fa_active(get_current_user_id())) {
                    wc_add_notice('Tu cuenta aún no tiene activo el autenticador (2FA). Actívalo en Mi cuenta → Seguridad 2FA (GOLDT Pay) y vuelve a intentarlo: sin autenticador no se puede pagar con tokens.', 'error');
                    return ['result' => 'failure'];
                }
            }
            [$amount, $quotes] = g3_quote_order($this, $order, $token['iso']);
            if ($amount === null) {
                wc_add_notice(is_string($quotes) ? $quotes : 'No se pudo cotizar el pedido.', 'error');
                return ['result' => 'failure'];
            }
            $order->update_meta_data('_g3_token', $token['symbol']);
            $order->update_meta_data('_g3_pay_iso', $token['iso']);
            $order->update_meta_data('_g3_token_address', $token['address']);
            $order->update_meta_data('_g3_decimals', $token['decimals']);
            $order->update_meta_data('_g3_amount', $amount);
            $order->update_meta_data('_g3_channel', 'FIJO_NO_VOLATIL');
            $order->update_meta_data('_g3_quotes', wp_json_encode($quotes));
            $order->update_meta_data('_g3_window_end', $quotes[0]['window_end'] ?? '');
            $order->update_meta_data('_g3_collector', $this->get_option('collector'));
            $order->update_meta_data('_g3_quote_expires', time() + intval($this->get_option('ttl_minutes') ?: 10) * 60);
            $order->update_meta_data('_g3_from_block', g3_block_number());
            $order->update_status('on-hold', 'Esperando pago Web3 en ' . $token['symbol'] . ' (cotización del canal fijo).');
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
function g3_totp_verify($secretB32, $code) {
    $code = preg_replace('/\D/', '', (string) $code);
    if (strlen($code) !== 6 || !$secretB32) return false;
    for ($w = -1; $w <= 1; $w++) if (hash_equals(g3_totp_code($secretB32, time() + $w * 30), $code)) return true;
    return false;
}
function g3_2fa_active($uid) { return $uid && (bool) get_user_meta($uid, '_g3_totp_active', true); }
function g3_2fa_check_user_code($uid, $code) {
    $secret = get_user_meta($uid, '_g3_totp_secret', true);
    if ($secret && g3_totp_verify($secret, $code)) return true;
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

// Moneda base por producto: campo VACÍO por defecto (sin moneda obligatoria).
// El comerciante elige la moneda base de cada producto; el precio que escribe
// en la ficha se entiende denominado en esa moneda y la pasarela lo cotiza
// contra el canal fijo del Oráculo en la moneda de pago que elija el cliente.
add_action('add_meta_boxes', function () {
    add_meta_box('g3_base_iso', 'Moneda base (ISO_f)', function ($post) {
        $cur = strtoupper((string) get_post_meta($post->ID, '_g3_base_iso', true));
        echo '<p><select name="_g3_base_iso" style="width:100%">';
        echo '<option value="">— Sin moneda base (elegir) —</option>';
        foreach (g3_registry() as $iso => $t) {
            echo '<option value="' . esc_attr($iso) . '"' . selected($cur, $iso, false) . '>' . esc_html($iso . '_f — ' . $iso) . '</option>';
        }
        echo '</select></p>';
        echo '<p style="font-size:.85em;opacity:.8">El precio de esta ficha se entiende en esta moneda. Sin moneda base, la pasarela Web3 no puede cotizar el producto. Solo ISO_f mapeados.</p>';
        wp_nonce_field('g3_base_iso_save', 'g3_base_iso_nonce');
    }, 'product', 'side');
});
add_action('save_post_product', function ($post_id) {
    if (!isset($_POST['g3_base_iso_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['g3_base_iso_nonce'])), 'g3_base_iso_save')) return;
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    $iso = strtoupper(sanitize_text_field(wp_unslash($_POST['_g3_base_iso'] ?? '')));
    if ($iso && !isset(g3_registry()[$iso])) $iso = '';
    update_post_meta($post_id, '_g3_base_iso', $iso);
});

// Instrucciones de pago en la página del pedido (order-pay y gracias)
function g3_render_instructions($order) {
    if ($order->get_payment_method() !== 'goldt_web3') return;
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
    wp_enqueue_script('g3-pay', plugins_url('assets/pay.js', __FILE__), ['ethers', 'g3-qrcode'], '1.3.0', true);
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
    ]);
    echo '<section><h2>Paga con ' . esc_html($symbol) . ' (BSC Testnet)</h2>';
    echo '<p>Monto exacto: <strong>' . esc_html(number_format($amount, 6)) . ' ' . esc_html($symbol) . '</strong><br>';
    echo 'Billetera recaudadora: <code>' . esc_html($collector) . '</code><br>';
    echo 'Cotización vigente hasta: <strong>' . esc_html(date_i18n('H:i:s', $expires)) . '</strong></p>';
    $quotes = json_decode((string) $order->get_meta('_g3_quotes'), true);
    if (is_array($quotes) && $quotes) {
        echo '<p style="font-size:.9em">Cotización del <strong>canal fijo no volátil</strong> del Oráculo (la tasa no cambia en toda la ventana UTC, hasta ' . esc_html($order->get_meta('_g3_window_end')) . '):<br>';
        foreach ($quotes as $q) {
            echo '· ' . esc_html(number_format(floatval($q['amount_from']), 2)) . ' ' . esc_html($q['from']) . ' → <strong>' . esc_html(number_format(floatval($q['amount_to']), 6)) . ' ' . esc_html($symbol) . '</strong><br>';
        }
        echo '</p>';
    }
    $uri681 = g3_payment_uri($order->get_meta('_g3_token_address'), $collector, $amount, intval($order->get_meta('_g3_decimals') ?: 18));
    echo '<div style="margin:1em 0"><p><strong>¿Pagas desde tu teléfono?</strong> Escanea este código con tu billetera (MetaMask Mobile, Trust Wallet…): la transferencia se abre ya rellenada con el token, el destino y el monto exacto. La firmas en tu teléfono y luego pegas aquí el hash para verificar.</p>';
    echo '<div data-qr-uri="' . esc_attr($uri681) . '" style="width:220px;max-width:60vw;background:#fff;padding:6px"></div>';
    echo '<p style="font-size:.8em;opacity:.75;word-break:break-all">URI de pago (EIP-681): ' . esc_html($uri681) . '</p></div>';
    echo '<p><button type="button" id="g3-pay-btn" class="button alt">Pagar con MetaMask</button></p>';
    echo '<p>¿Pagaste manualmente? Pega el hash de tu transacción:<br><input type="text" id="g3-txid" placeholder="0x…" style="width:100%;max-width:520px;font-family:monospace"> ';
    echo '<button type="button" id="g3-verify-btn" class="button">Verificar en cadena</button></p>';
    echo '<p id="g3-msg" style="font-size:.9em"></p>';
    echo '<p style="font-size:.85em;opacity:.8">El pedido se marca pagado solo cuando el servidor confirma el recibo en la cadena (contrato, destinatario, monto y confirmaciones): nadie puede pagarlo desde el navegador.</p></section>';
}
add_action('woocommerce_thankyou_goldt_web3', 'g3_render_instructions');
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
        [$amount, $quotes] = g3_quote_order($gw, $order, (string) $order->get_meta('_g3_pay_iso'));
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
