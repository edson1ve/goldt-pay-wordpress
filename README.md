# GOLDT Pay para WordPress

Pasarela de pago Web3 para WooCommerce: cobra en tokens **ISO_f** del ecosistema GOLDT/GOLDVE (BSC), con cotización del **canal fijo no volátil** del Oráculo Centralizado y verificación de pagos en cadena, sin custodia de claves.

> ## Declaración de la casa — léela antes de instalar
> **Esto es una capa de utilidad base.** El sistema está diseñado para el **comercio P2P en persona**; las vías de tienda en línea **extienden su funcionalidad** y exigen **conocimientos sólidos** para instalarlas y operarlas. **El uso es a riesgo del interesado.** No hay garantía de ningún tipo, ni soporte comprometido, ni custodia: tus claves son tuyas y jamás salen de tu billetera.

## Cadena base: BSC

Esta herramienta **se estudia, desarrolla, prueba y despliega para la cadena BSC**. El código es compatible con Ethereum a nivel EVM (las mismas rutas funcionan), pero el proyecto **no se diseña para Ethereum por sus costes de gas**, y la base **no es multichain**: una sola cadena, bien hecha.

## Qué hace

- Acepta los **tokens ISO_f mapeados** del ecosistema (registro de contratos incluido, `isof-registry.json`). Cada token vale **1:1 con su unidad ISO**: no hay «precio del token», hay conversión entre unidades.
- Y acepta **tokens libres**: cualquier token de la cadena que tu tienda declare por dirección de contrato para recibirlo **en tu propia billetera**, a la tasa en USD que **tú declaras** y que se muestra al cliente antes de pagar. **Nadie está obligado a adoptar GOLDT/GOLDVE para usar esta pasarela.**
- Pagar puede hacerse con **MetaMask**, con **WalletConnect** (QR: firmas en el teléfono y el hash vuelve solo; requiere tu Project ID gratuito de Reown) o escaneando el **QR EIP-681** con cualquier billetera. También puedes **acceder con tu billetera** (SIWE) si la vinculas a tu cuenta.
- Cada producto elige su **moneda base** (campo vacío por defecto: no hay moneda obligatoria) y el comerciante elige las **monedas de pago aceptadas**.
- La cotización la calcula el **Oráculo** por su canal **no volátil** (matriz fija por ventana de 24 h anclada a las 00:00 UTC). La tienda nunca cotiza con el mercado en vivo: es una regla del constructor de esta herramienta.
- Pago a elegir por el cliente: **MetaMask** en el navegador, **QR EIP-681** para firmar desde el teléfono con cualquier billetera, o transferencia manual con hash. El servidor verifica el recibo en cadena (contrato, destinatario, monto, vigencia, confirmaciones) y solo entonces marca el pedido pagado. Un mismo hash nunca paga dos pedidos.
- **Acceso con Google + autenticador**: el registro e ingreso de clientes es con su cuenta de Google (por defecto, solo @gmail.com; el registro clásico queda sustituido). Validada la persona, la plataforma le exige el **autenticador (2FA TOTP) en el móvil como requisito de uso** — también para administradores y gestores, que sin autenticador no pueden aplicar cambios críticos. Cumplido el acceso, **el pago es directo y no pide ningún paso extra**: pedir códigos al pagar solo confunde y abre ventanas de phishing. El autenticador protege la cuenta; **no firma transacciones**: firmar es tarea de la billetera.
- **Vías de pago separadas**: MetaMask (directo en el navegador), QR EIP-681 (firmas en el teléfono y pegas el hash), WalletConnect (firmas en el teléfono y el hash vuelve solo) y manual (datos exactos + hash). El cliente elige una y solo ve los pasos de esa vía.
- **Dos identificadores que no se deben confundir**: el *Google Client ID* (de tu proyecto en Google Cloud; sirve para el registro con Google) y el *WalletConnect Project ID* (de Reown, cloud.reown.com; autoriza a tu tienda a usar el repetidor de WalletConnect). Ninguno de los dos es una clave de billetera.
- El servidor **nunca custodia claves ni firma**: solo lee la cadena y las API del Oráculo.

## Instalación

Requisitos: WordPress + WooCommerce, PHP 8.x, y conocimientos sólidos de administración de WordPress y de billeteras Web3. Pasos detallados en [INSTALACION.md](INSTALACION.md).

1. Descarga el `.zip` de la última *release* de **este repositorio** (es el único canal oficial de distribución).
2. En WordPress: Plugins → Añadir nuevo → Subir plugin → instala y activa `goldt-web3-gateway`.
3. Configura en WooCommerce → Ajustes → Pagos → «Web3 — Tokens del ecosistema GOLDVE»: tu billetera recaudadora, las monedas aceptadas y el canal fijo del Oráculo.
4. En cada producto, elige su **moneda base (ISO_f)**.
5. Cada usuario que pague con tokens debe activar su **autenticador** en Mi cuenta → Seguridad 2FA (GOLDT Pay).

Las actualizaciones llegan por el propio WordPress, consultando las *releases* de este repositorio (actualizador nativo incluido).

## Red y estado

Piloto sobre **BSC Testnet** (chainId 97): los tokens de prueba no tienen valor real. La red principal solo se habilitará cuando los contratos canónicos del ecosistema estén en producción.

## Reglas del constructor (condiciones para cualquier derivado)

1. Las conversiones **ISO_f** se cotizan **solo** del canal de precios no volátil del Oráculo; prohibido por diseño cotizarlas con el mercado en vivo. Los **tokens libres** convierten a la tasa que la tienda declara, siempre visible para el cliente antes de pagar (nunca una tasa oculta).
2. Los tokens ISO_f salen solo del registro mapeado; el registro se actualiza con el ecosistema, no a mano alzada. Los tokens libres se declaran por contrato y la tienda responde por su tasa declarada.
3. Sin custodia: ningún derivado puede pedir, guardar ni transmitir claves privadas o frases semilla.
4. El estado «pagado» lo decide únicamente la verificación en cadena en el servidor.
5. Cadena base BSC: ningún derivado se presentará como «multichain» ni como diseñado para Ethereum; la compatibilidad EVM es un hecho técnico, no la línea de diseño (gas).

## Créditos y donaciones

Desarrollado por **Edson Manuel Solorzano Belisario** · CriptoInversiones (Ecosistema GOLDVE)
Donaciones: https://paypal.me/Edson1usd
Billetera de desarrollador verificada (BABT · BNB Chain): 0x1C59F50EF273f4C940Fd184097C19aDE92433F49

## Licencia

Código bajo licencia **GPLv3 o posterior** (ver [LICENSE](LICENSE)): todo derivado debe conservar la autoría, declarar los cambios y seguir abierto bajo la misma licencia. (Las versiones publicadas hasta la v1.8.3 se distribuyeron bajo MIT; esa licencia sigue válida para esas versiones.) La declaración de riesgo y las reglas del constructor ([NOTICE](NOTICE)) acompañan siempre al paquete.
