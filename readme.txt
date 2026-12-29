=== Nodo Pay ===
Contributors: nodoia
Tags: woocommerce, payments, usdt, usdc, stablecoin
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDT and USDC in WooCommerce. Your customers pay with crypto; you receive pesos, dollars or euros in your bank.

== Description ==

Nodo Pay adds a payment method to your WooCommerce checkout. Your customer pays with USDT (Tron) or USDC (Base) from any wallet or exchange, and the money reaches your bank account in pesos, dollars or euros. You never hold or handle crypto.

How it works:

1. At checkout, the plugin creates a payment request with Nodo for the order amount, currency and order number.
2. The customer is sent to a secure Nodo payment page (pay.nodoia.app) with the exact amount to send, a QR code and a button to pay from a wallet.
3. While the payment confirms, the page says "Payment detected". When it arrives, the page says "Payment received" and takes the customer back to your store by itself.
4. Nodo sends a signed notice to your store. The plugin checks the signature, then asks Nodo again to confirm the payment before marking the order as paid. The order moves to "Processing" by itself.
5. If the payment window ends without payment, the order moves to "Failed" with a clear note, and the customer can pay again from the order link.

Features:

* Works with the block checkout and the classic checkout.
* Compatible with High-Performance Order Storage (HPOS).
* Store currency in USD, EUR or DOP.
* After paying, the customer goes back to your store by itself.
* If the customer sends less, the payment page asks only for the rest.
* Signed webhooks (HMAC-SHA256) plus a second check with the Nodo API before any order is marked as paid.
* Optional "stay in the store" mode: the order page shows a "Pay now" button and updates by itself when the payment arrives.
* Ready for translation (text domain: nodo-pay). A Spanish translation is prepared for translate.wordpress.org.

You need a verified Nodo business account to accept payments. Nodo is registered with FinCEN.

= Español =

Nodo Pay agrega una forma de pago a tu tienda WooCommerce. Tu cliente paga con USDT (Tron) o USDC (Base) desde cualquier billetera o exchange, y a ti te llega a tu banco en pesos, dólares o euros. Tú nunca tocas cripto.

1. Al pagar, el plugin crea el enlace de pago en Nodo Pay con el monto, la moneda y el número de pedido.
2. El cliente va a la página de pago de Nodo (pay.nodoia.app) con el monto exacto, un QR y un botón para pagar desde su billetera.
3. Mientras se confirma, la página dice "Pago detectado". Cuando llega, dice "Pago recibido" y devuelve al cliente a tu tienda sola.
4. Nodo avisa a tu tienda con un aviso firmado. El plugin verifica la firma, vuelve a confirmar el pago con la API de Nodo y pasa el pedido a "Procesando" solo.
5. Si el enlace de pago vence sin recibir el pago, el pedido queda "Fallido" con una nota, y el cliente puede pagar de nuevo desde el enlace del pedido.

Para conectar tu tienda, toca "Conectar con Nodo Pay" en los ajustes del plugin, entra a tu cuenta de Nodo y confirma con Face ID. Vuelves a tu tienda ya conectado, sin copiar llaves. ¿No tienes cuenta? La abres en ese mismo paso y verificas tu negocio una sola vez.

== External services ==

This plugin connects to Nodo, the service that processes the payments. It cannot work without it.

**Nodo API (https://api.nodoia.app)**

* When: when a customer places an order with Nodo Pay, when the store owner saves the settings (to check the connection), when the order page checks the payment status, and when a payment notice arrives (to confirm it).
* What is sent: the store's API key (in the Authorization header), the order total, the order currency, an order reference (WC-<store code>-<order number>), a short note with the order number and the store name, the preferred network (USDT on Tron or USDC on Base), and the address of the order's confirmation page in your store (so the payment page can send the customer back). No customer name, email, address or other personal data is sent.

**Nodo connect page (https://login.nodoia.app/conectar-tienda)**

* When: only when the store owner taps "Connect with Nodo Pay" in the settings.
* What is sent (in the browser address): the store name, the store address, the store's payment notice address, the address to come back to, a random value and a one-way code challenge. The store owner signs in to Nodo there and approves the connection.
* After the approval, the plugin sends the one-time code it received and its code verifier to the Nodo API (`/connect/token`) and receives the store's API key and notice secret, which it saves in the settings.

**Nodo payment page (https://pay.nodoia.app)**

* When: after checkout, the customer's browser is sent to the payment page of that order.
* What happens there: the customer sees the amount, the address and a QR code, and pays from their own wallet. The page is run by Nodo.

**Payment notices (webhooks) from Nodo**

* Nodo sends signed notices to your store at `/?wc-api=nodo_pay` when a payment arrives and when the money reaches your bank. The plugin only acts on notices with a valid signature and confirms each one with the Nodo API.

Nodo Terms of Use: https://docs.nodoia.app/legal/terminos-de-uso
Nodo Privacy Policy: https://docs.nodoia.app/legal/politicas-de-privacidad

== Installation ==

1. In WordPress, go to Plugins → Add New, search for "Nodo Pay" and click Install, then Activate.
2. In WooCommerce → Settings → Payments → Nodo Pay, click "Connect with Nodo Pay".
3. Sign in to your Nodo account. No account yet? Open it there, verify your business once and save your bank account.
4. Confirm with Face ID (or your passkey). You come back to WordPress connected: the key and the notice secret are saved for you.

Prefer to do it by hand? In the Nodo app, go to Profile → Settings → API integration → Create key, paste the `nodo_live_` key in the settings, then save the "Payment notice (webhook)" address in the app and paste the secret it shows (`whsec_…`).

Your store currency must be USD, EUR or DOP.

== Frequently Asked Questions ==

= Do I need a Nodo Pay account? =

Yes. Click "Connect with Nodo Pay" in the plugin settings: if you don't have an account yet, you open it there, verify your business once and save the bank account where you want to receive your money. Then you confirm and come back connected.

= Do I need to hold or understand crypto? =

No. Your customer pays in USDT or USDC and you receive pesos, dollars or euros in your bank account.

= Which networks are accepted? =

USDT on Tron (TRC-20) and USDC on Base. The customer can choose either one on the payment page.

= What if the customer sends a different amount? =

The customer should send the exact amount shown on the payment page. If they send less (for example, when an exchange subtracts its fee), the payment page tells them what arrived and asks only for the rest; when the rest arrives, the order is paid. If the rest is too small for any network to carry, the order counts as paid and a note on the order shows what arrived. A payment of a larger amount, or of less than half, still reaches your bank but is not matched to the order, so you will see it in the Nodo app instead.

= How long does the customer have to pay? =

Each payment request is valid for 60 minutes. If it ends without payment, the order is marked as "Failed" and the customer can pay again from the order link, which creates a new payment request.

= How do I know a paid order is real? =

Each payment notice is signed with your webhook secret, and the plugin also asks the Nodo API to confirm the payment, amount and currency before marking the order as paid.

= Can I refund from WooCommerce? =

Not from WooCommerce yet. For a refund, write to Nodo from the app.

= Does it work with the block checkout? =

Yes. It works with both the block checkout and the classic checkout.

== Screenshots ==

1. Nodo Pay at checkout.
2. Nodo Pay settings in WooCommerce.

== Changelog ==

= 1.0.1 =
* Spanish included: the settings, the checkout and the order notes show in Spanish on stores that use any Spanish locale.

= 1.0.0 =
* First public release.
* Payment method for the block and classic checkout.
* Signed webhooks, confirmed with the Nodo API before an order is marked as paid.
* Expired payment requests move the order to "Failed", and the customer can pay again.
* "Connect with Nodo Pay": one button and Face ID instead of copying a key and a secret.
* The API address is chosen from the key.
* Translation-ready (text domain: nodo-pay).

== Upgrade Notice ==

= 1.0.1 =
The plugin now includes Spanish.

= 1.0.0 =
First public release.

== Credits ==

Bricolage Grotesque font by Mathieu Triay (Atelier Triay), licensed under the SIL Open Font License 1.1. See assets/fonts/OFL.txt.
