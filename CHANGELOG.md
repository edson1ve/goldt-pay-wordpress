# Registro de cambios — GOLDT Pay para WordPress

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
