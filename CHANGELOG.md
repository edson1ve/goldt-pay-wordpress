# Registro de cambios — GOLDT Pay para WordPress

## v1.8.5 — 2026-11-27

- **Billetera pagadora declarada (método antifraude n.º 2)**: el hash de
  una transferencia es público y cualquiera puede pegarlo en otro pedido;
  el origen (`from`) de la transferencia no se puede falsificar. Nuevo
  ajuste de la pasarela (No usar / Opcional / Obligatoria, por defecto
  Opcional): el cliente declara su billetera en el checkout y, si el
  pedido la tiene, la verificación exige que el pago haya salido de ella —
  otro origen se rechaza como «pagador distinto», queda anotado en el
  pedido como posible intento de reclamo de hash ajeno, y la página de
  pago muestra la billetera declarada. Probado en la campaña del Asesor
  (ciclo 4): el dueño paga y pasa; un impostor con monto, token y destino
  correctos es rechazado; sin declaración, la compatibilidad se mantiene.

- **Licencia y créditos (orden de Edson, 2026-11-27)**: a partir de esta
  versión la licencia del proyecto pasa de MIT a **GPLv3 o posterior**: el
  copyleft obliga a que todo derivado conserve la autoría y siga abierto.
  Las versiones ya publicadas (hasta v1.8.3) conservan su licencia MIT.
  Bloque de créditos de la casa en la cabecera del plugin y en el README:
  autor Edson Manuel Solorzano Belisario, donaciones en
  https://paypal.me/Edson1usd y billetera de desarrollador verificada con
  BABT (BNB Chain) 0x1C59F50EF273f4C940Fd184097C19aDE92433F49.

## v1.8.4 — 2026-11-27

- **Las vías de pago no se desplegaban en temas de bloques (hallazgo de la
  campaña de pruebas del Asesor)**: WooCommerce impone en temas de bloques
  sus plantillas `page-checkout` y `order-confirmation`, que no ejecutan
  los hooks clásicos — la confirmación mostraba un mensaje genérico y el
  cliente nunca veía las vías MetaMask / QR / WalletConnect / manual. Con
  la pasarela instalada, esas dos plantillas se retiran del registro (por
  slug) y manda el flujo clásico; un aviso en el administrador lo explica.
- La función de instrucciones acepta el ID del pedido además del objeto
  (el hook `woocommerce_thankyou_*` entrega el ID).


## v1.8.3 — 2026-11-27
- Seguridad (hallazgo VULN-1 de la campaña de pruebas del Asesor, confirmado en vivo): los códigos TOTP ahora son de UN SOLO USO también en la verificación — antes, un mismo código válido podía reutilizarse durante toda su ventana (±30 s) para varios cambios críticos; la verificación registra el último paso temporal aceptado por usuario y rechaza cualquier código de ese paso o anteriores. Los códigos de respaldo ya eran de un solo uso. Sin cambios en el enrolamiento ni en el pago (que sigue sin pedir pasos extra).

## v1.8.2 — 2026-11-27
- Arreglo del bucle de redirecciones al activar el autenticador: los endpoints propios se registran también en la lista de WooCommerce (`woocommerce_get_query_vars`) y la puerta de acceso los detecta por las variables de la petición; al cambiar la versión del plugin, las reglas de URL se regeneran una sola vez (antes, actualizar copiando archivos dejaba la página del autenticador redirigiendo sobre sí misma).

## v1.8.0 — 2026-11-27
- Modelo de acceso de la plataforma: registro e ingreso con Google (OAuth nativo; por defecto solo @gmail.com; el registro clásico queda sustituido cuando Google está configurado) y autenticador TOTP como requisito previo de uso para clientes, administradores y gestores (sin autenticador, el administrador no puede aplicar cambios críticos). El pago deja de pedir pasos extra: cumplido el acceso, pagar es directo (anti-phishing por simplicidad). Vías de pago separadas en la página del pedido — MetaMask / QR EIP-681 / WalletConnect / manual — cada una completa y sin mezclarse. Aclarado el Project ID de WalletConnect: es de Reown (relay), no de Google. Baterías: v1.8 9/9 y regresión v1.7 9/9.

## v1.7.0 — 2026-11-27
- Tokens libres: cualquier tienda declara tokens por contrato (símbolo/decimales leídos de la cadena, existencia verificada al guardar) y los recibe en su propia billetera a su tasa declarada en USD, visible para el cliente. Producto con base en token libre y pivote por USD documentado por tramos. Doctrina de cadena fijada: base BSC; compatibilidad EVM con Ethereum sin diseño para Ethereum (gas); nada de multichain. Batería: 9/9, con regresión ISO_f intacta.

## v1.6.0 — 2026-11-27
- Fase E (Web3 primero): detección de billeteras EIP-6963 y acceso con billetera (SIWE): Keccak-256 propio y recuperación secp256k1 en el servidor (GMP), verificados contra vectores oficiales y de ethers; vinculación previa obligatoria, desafíos de un solo uso. Batería: 8/8.

## v1.5.0 — 2026-11-27
- Fase B: WalletConnect v2 integrado y opcional (librería incluida en el paquete): se activa con el Project ID de la tienda; sin él, la pasarela degrada a MetaMask / QR EIP-681 / manual.

## v1.4.1 — 2026-11-27
- Actualizador nativo contra las releases de GitHub (Fase D): el paquete se distribuye solo desde el repositorio oficial.

## v1.4.0 — 2026-11-27
- Fase C: módulo 2FA TOTP nativo (RFC 6238, sin librerías externas): enrolamiento con QR en Mi cuenta, códigos de respaldo de un solo uso, exigencia por defecto para pagar con tokens y step-up del comerciante para cambios críticos. Batería: 10/10.

## v1.3.0 — 2026-11-27
- Fase A: QR EIP-681 en la página de pago (el pago se abre rellenado en la billetera del teléfono) + librería QR incluida en el paquete (MIT, Kazuhiko Arase).

## v1.2.1 — 2026-11-27
- Tras confirmar el pedido, el cliente aterriza en la página de gracias (instrucciones de pago) en vez de en order-pay.

## v1.2.0 — 2026-11-27
- Solo tokens ISO_f mapeados (registro de 137), 1:1 con su unidad. Moneda base por producto (vacía por defecto) y monedas aceptadas elegidas por el comerciante. Cotización exclusivamente del canal fijo no volátil del Oráculo (ventana UTC de 24 h, cálculo en el Oráculo). Batería: 11/11.

## v1.1.0 — 2026-11-24
- Verificación por hash de transacción (el escaneo de registros es inviable en los RPC públicos de BSC Testnet), con idempotencia por hash. Batería: 7/7.

## v1.0.0 — 2026-11-24
- Fase 1: pasarela WooCommerce piloto en tienda de ensayo (BSC Testnet), cotización en servidor y verificación en cadena por RPC.
