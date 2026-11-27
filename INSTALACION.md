# Instalación — GOLDT Pay para WordPress

> Vuelve a leer la declaración de la casa en el [README](README.md): capa de utilidad base, uso a riesgo del interesado, conocimientos sólidos requeridos.

## Requisitos
- WordPress 6.x con WooCommerce 8+ activo y **checkout clásico** (la página de pago debe usar el shortcode `[woocommerce_checkout]`; el bloque moderno de checkout no admite pasarelas clásicas y WooCommerce responderá «No payment method provided»).
- PHP 8.0+ con las extensiones `curl`, `openssl` y `gmp` (esta última para el acceso con billetera).
- Una billetera BSC propia (su dirección será la recaudadora; la herramienta jamás te pedirá su clave).
- Tus clientes pagan con MetaMask o con cualquier billetera compatible con EIP-681 / WalletConnect.

## Pasos
1. Descarga `goldt-pay-wordpress-vX.Y.Z.zip` de la última *release* de este repositorio y verifica su suma SHA-256 publicada en la misma release.
2. WordPress → Plugins → Añadir nuevo → Subir plugin → selecciona el zip → Instalar → Activar.
3. WooCommerce → Ajustes → Pagos → «Web3 — Tokens del ecosistema GOLDVE»:
   - **Billetera recaudadora**: tu dirección BSC. Todos los pagos (ISO_f y libres) llegan a TU billetera.
   - **Monedas de pago aceptadas (ISO)**: p. ej. `["USD","EUR","VES"]`. Vacío = ninguna (no hay moneda por defecto).
   - **Tokens libres aceptados (JSON)**: opcional. Cualquier token de BSC que quieras recibir, declarado por contrato con tu tasa en USD: `[{"address":"0x…","manual_price_usd":1.0}]`. No necesitas usar el ecosistema GOLDT/GOLDVE para cobrar con esta pasarela.
   - **Canal fijo del Oráculo (URL)**: déjalo en el oficial salvo que el Oráculo anuncie otro.
   - **WalletConnect Project ID**: opcional; regístralo gratis en cloud.reown.com si quieres el pago por QR con retorno automático del hash.
   - **Exigir autenticador (2FA)**: activado por defecto; es la política de la casa.
   - Si tu cuenta de administrador tiene 2FA activo, los cambios críticos (recaudadora, monedas, canal, tokens libres) te pedirán tu código: escríbelo en «Tu código 2FA» antes de guardar.
4. En cada producto: caja «Moneda base del producto» → elige la moneda en la que está denominado su precio (un ISO_f o uno de tus tokens libres). Sin moneda base, el producto no se puede cobrar por esta pasarela.
5. Como cliente de prueba: crea una cuenta, activa tu autenticador en **Mi cuenta → Seguridad 2FA (GOLDT Pay)** (escanea el QR con Google Authenticator y guarda los códigos de respaldo), vincula tu billetera en **Mi cuenta → Billetera Web3** si quieres acceder con ella, y haz una compra pagando con MetaMask, WalletConnect o el QR EIP-681 desde tu teléfono.

## Actualizaciones
El plugin consulta las *releases* de este repositorio cada 6 horas y ofrece la actualización en el panel de WordPress como cualquier plugin. No instales copias de otros sitios: el único canal oficial es este repositorio.

## Red de pruebas
La configuración incluida opera sobre **BSC Testnet**: sirve para probar el vehículo completo sin valor real. No vendas nada de valor hasta que el ecosistema anuncie la fase de red principal.
