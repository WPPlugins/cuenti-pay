# Cuenti Pay for WooCommerce

WordPress plugin that adds the payment method «Cuenti Pay»: on «Realizar pedido» it creates a Cuenti payment link for the
order total and sends the customer to it. Contract: `openspec/changes/woocommerce-plugin/design.md` §6 (hardened,
isolated store API; it replaces §2.2-§2.4 and §3), feature log `odd/tasks/woocommerce-plugin.md`. PHP only, not a pnpm
workspace member.

Requirements: WordPress 6.0+, WooCommerce 8.0+, PHP 7.4+ with OpenSSL (AES-256-GCM), pretty permalinks. HPOS and
Cart/Checkout Blocks compatible.

## Install (3 steps)

1. Build the zip (`node scripts/build-woocommerce-plugin.mjs` -> `dist/cuenti-pay-woocommerce.zip`) and upload it in
   WordPress: Plugins > Añadir nuevo > Subir plugin.
2. Activate it.
3. WooCommerce > Ajustes > Pagos > Cuenti Pay > «Conectar con Cuenti». An ERP administrator signs in on the Cuenti
   portal (`/conectar/woocommerce`), picks the branch and clicks «Autorizar». Done.

Everything else is optional under «Opciones avanzadas»: title (default «Cuenti Pay»), description (default «Paga en
línea de forma segura con los medios de pago de esta tienda.»; on connect an empty or default description becomes the
connection's methods, e.g. «Paga con Tarjeta, Yappy o Clave.», from the exchange answer's `payment_methods`, see below), link expiry in minutes (default 60,
allowed 60..1440) and the debug log (off).

## Connection (PKCE S256 + domain proof, design §6.4)

1. «Conectar con Cuenti» creates a `state` (32 URL-safe chars) and a PKCE `code_verifier` (64 chars, 48 random bytes)
   and keeps them in ONE pending attempt per site: transient `cuenti_pay_connect_pending`
   `{state, verifier, user_id, created}`, 10 minutes. Pretty permalinks are required (Cuenti calls `/wp-json/...`).
2. The browser goes to `<portal>/conectar/woocommerce?site_url=&return_url=&state=&code_challenge=&code_challenge_method=S256`
   with `code_challenge = base64url-no-padding(SHA-256(code_verifier))`. The verifier never leaves the site in a URL.
3. The portal returns to `return_url` with `cuenti_code=ccc_…&state=…` (or shows the code for «Pegar código de
   conexión», which uses the same pending attempt). Only the administrator who started the attempt can finish it.
4. The plugin calls `POST <portal>/api/v1/store/connect/exchange {code, state, code_verifier}`. While that request is
   open, Cuenti POSTs `{"challenge": "<base64url>"}` to `<site_url>/wp-json/cuenti-pay/v1/verify`; the plugin answers
   `200 {"proof": hex(HMAC-SHA256(key = code_verifier, msg = challenge))}` only while an attempt is pending (otherwise
   `404`; a challenge that is not 16..128 base64url chars = `400`; `Cache-Control: no-store`). This proves the
   WordPress that holds the verifier answers on the authorized site. `409 DOMAIN_PROOF_FAILED` = the person starts
   again. The pending attempt is deleted right after the exchange, whatever the answer (the code is single use).
5. The exchange answers `{connection_id, api_base, store_key (cps_…, 43 chars), webhook_secret (whsec_…),
   webhook_endpoint_id, branch:{code,name}, currency, merchant_name (string|null), site_url, limits:{max_amount_per_link,
   max_amount_per_day, max_links_per_hour}, payment_methods:[{code,label}]}` (`payment_methods` since 1.3.0, optional:
   an older Cuenti without it keeps the neutral description). The settings page then shows «Conectado como <comercio> · Sucursal <x>»
   (or «Conectado · Sucursal <x>» without a name) and «Hasta <monto> por pedido y <monto> por día».
6. Checkout description (`Cuenti_Pay_Description`, pure): on connect an empty description, the 1.2.x default, the neutral
   default or the text generated for the previous connection becomes «Paga con A, B o C.» from the method labels; a
   description the merchant wrote is never overwritten. On «Desconectar» a generated description goes back to the neutral
   default. The 1.2.x default that named PSE and Nequi is never shown at checkout: until the store connects again it is
   shown as the connection's methods (or the neutral default).

## Checkout

`POST <api_base>/store/checkout-links` with `Authorization: Bearer cps_…` and `Idempotency-Key: wc-<order id>-<order key>`
(a later attempt for the same order appends `-<n>`), body `{amount, order_reference: "<order id>", concept, language: "es",
expires_in_minutes, payer?, return_url?}`. Currency, channels and branch are fixed by the connection on Cuenti's side.

The method is hidden when the cart / order total is above the connection's `limits.max_amount_per_link` (exact compare in
cents; an unknown limit hides nothing): `is_available()` for the classic checkout, `canMakePayment` in the Blocks script.

An order keeps EVERY link it ever had (`_cuenti_pay_link_id` = current, plus one meta row `_cuenti_pay_link` per link), so
a payment of a replaced link still finds it. Before a new link is created, the previous one is read:
`paid` = the order is settled with it, no new link, the customer goes to the order-received page; `active` with the same
amount and currency = reused (its URL is kept on the order: the read carries none); `active` with another amount or
`paused` = `POST <api_base>/store/checkout-links/<id>/cancel` first (if the cancel does not answer `cancelled`, the link is
read once more: paid = settled, ended = new link); `expired` / `cancelled` = new link; any other answer (network,
`401`, `403`, `5xx`) = no new link («No pudimos crear el link de pago…»), because the previous one might be paid.
The same holds while the previous link reports a payment in progress (`in_progress: true`) and would have to be replaced
(ended, paused, or active with another amount): no new link until that payment is decided.

A `404` means «new link» ONLY when the order's link was created by the current connection (`_cuenti_pay_connection_id`,
written with every link, equals the stored connection id). After a reconnection the old links cannot be read with the
new key (Cuenti cancels them when the old connection is closed, but one may have been paid first), so the order is left
as it is with one private note («Este pedido tiene un link de pago creado con una conexión anterior de Cuenti Pay…») and
no second link is created.

Retries: a payer field refused (`PAYER_*`) retries without payer data; a concept refused (`CONCEPT_*`) retries without
the store name; `RETURN_URL_NOT_ALLOWED` retries without `return_url`. `422 STORE_LIMIT_EXCEEDED`,
`429 STORE_RATE_LIMITED` and `403 STORE_PAUSED` show the customer «No pudimos crear el link de pago. Intenta de nuevo en
un momento.» and leave a private order note with the code only. `401 STORE_KEY_INVALID` (on any call) forgets the
connection and shows the administrator «La conexión con Cuenti ya no es válida. Conecta de nuevo.».

## How a payment is confirmed

An order is decided ONLY from `GET <api_base>/store/checkout-links/<id>` (`{id, status, amount, currency, reference,
expires_at, paid: {at, test_mode, transaction_id} | null, in_progress}`), never from the browser return nor from a webhook body.

- **Thin webhook** `POST /wp-json/cuenti-pay/v1/webhook` (design §6.5): `Cuenti-Signature: t=<unix>,v1=<hex>[,v1=<hex>]`,
  HMAC-SHA256 of `"<t>." . raw body` with the stored secret, 300 s tolerance, `hash_equals`; bad signature = `401`.
  The body `{id, type: "payment.accepted", data: {link_id}}` only names the link: the plugin finds the order by
  any link it ever had and reads THAT link. `200` once handled, `503` when the link could not be read or the order stayed
  locked (Cuenti retries).
  A stolen webhook secret can therefore never mark an order paid.
- **Status read** on the thank-you page (at most every 10 s per order) and by WP-Cron `cuenti_pay_reconcile` every
  5 minutes (see below).
- Decision: `paid` (not test) with the order's amount and currency = `payment_complete(paid.transaction_id or link id)`;
  another amount or currency = `on-hold` + note; `paid` in test mode = `on-hold` «Pago de prueba: no se recibió dinero
  real.»; `expired` / `cancelled` = `cancelled` + note; anything else (or `paid` without its `paid` block) = wait.
- **Payment in progress**: a link that reads `expired` or `cancelled` with `in_progress: true` (the payer is still in the
  gateway's checkout, or a transaction is pending) is NOT a final answer. The order is never cancelled on it: it waits
  and the cron reads again, because the approval may arrive seconds later.
- A link that reads paid on an order already paid by ANOTHER link, or a replaced link paid on a cancelled order, never
  completes it: the order goes `on-hold` with «Cuenti Pay recibió un pago de otro link de este pedido (<link id>). Revisa
  si debes devolverlo.» (once per link, meta rows `_cuenti_pay_duplicate`). When a replaced link pays the order, the
  current link is cancelled (best effort). A replaced link that ends never cancels the order.
- **Late payment**: the CURRENT link paid on a cancelled order (the payment was approved after WooCommerce or a person
  cancelled it) puts the order `on-hold` with «Cuenti Pay recibió el pago de este pedido después de que fue cancelado.
  Revisa el inventario y decide si lo despachas o devuelves el dinero.» (meta `_cuenti_pay_late_paid`; never completed
  automatically).
- **Order cancelled in WooCommerce** (`woocommerce_order_status_cancelled`: by hand or by the unpaid-order timeout): the
  plugin cancels the order's link with `POST <api_base>/store/checkout-links/<id>/cancel` (best effort). `cancelled` /
  `expired` = done (with a note when a payment was in progress); `409 LINK_NOT_CANCELLABLE` = the link was paid: it is read
  and the order goes on hold as a late payment; any failure = a private note, and the cron cancels it again later. Not
  done when the plugin itself cancelled the order because its link had ended, nor for a link of a previous connection.
- The plugin marks the orders it puts on hold (`_cuenti_pay_hold` = `amount_mismatch` | `currency_mismatch` | `test_mode`
  | `duplicate` | `late_payment`). The cron reads, at most 50 per run, the orders whose LINK was created in the last 26
  hours (`_cuenti_pay_link_created_at`; a link lives at most 24 h, and an order paid days after it was created has a fresh
  link): `pending` orders and the `on-hold` ones WITHOUT that mark first, then `cancelled` orders that hold a link which
  never paid them (a late approval is surfaced; a link still payable is cancelled).
- An option-row lock (`cuenti_pay_lock_<order>`) keeps the webhook, the thank-you page and the cron from applying a
  decision twice; a busy lock is retried once after 1 second, then the webhook answers `503` so Cuenti retries.
- A read refused with `403 STORE_PAUSED` (or any failure) is logged and retried later (webhook retry, cron).

## Out of scope

Refunds: the merchant refunds outside Cuenti (the settings page says so). Amounts are read from the gateway and are
not verified against the bank (Cuenti Pay Lite).

## Security notes

- `manage_woocommerce` + nonces on every admin action; `state` compared with `hash_equals`.
- The store key and the webhook secret are stored ENCRYPTED in the option `cuenti_pay_connection` (autoload off):
  AES-256-GCM (`openssl_encrypt`), random 12-byte IV, 16-byte tag, the field name as AAD, key = SHA-256 of
  `wp_salt('auth') . '|cuenti-pay|v1'`. A value that does not decrypt (salts changed, row tampered) = not connected:
  connect again. An option of the old format (plaintext `cpk_` token) is dropped on read.
- Secrets are never printed or logged; logs (`wc_get_logger`, source `cuenti-pay`) carry ids and error codes only,
  debug lines only with «Registro de depuración». API calls: https only, 15 s timeout, no redirects.
- `/verify` answers only an HMAC of a challenge, only during a pending attempt; it never reveals the verifier.
- No script on the checkout page except the Blocks payment-method registration (PCI DSS 4.0 req. 6.4.3 scope).
- `uninstall.php` calls `POST <api_base>/store/disconnect` (best effort, 5 s), then removes the options, transients,
  locks and the cron.

## Development

- Portal override: `define( 'CUENTI_PAY_PORTAL_URL', 'https://staging.example.com' );` in `wp-config.php`.
  `http://localhost` / `http://127.0.0.1` portal and API bases are accepted only while `WP_DEBUG` is true.
- The exchange and `/verify` run at the same time: the web server must serve two requests at once (PHP-FPM does;
  `php -S` alone does not), and Cuenti must reach the site at `site_url`.
- Tests of the pure classes (`includes/pure/`, no WordPress): self-contained runner, no PHPUnit:

  ```bash
  docker run --rm -v "$PWD/apps/woocommerce-plugin":/app -w /app php:8.3-cli-alpine php tests/run.php
  docker run --rm -v "$PWD/apps/woocommerce-plugin":/app -w /app php:7.4-cli-alpine php tests/run.php
  ```

- Zip: `node scripts/build-woocommerce-plugin.mjs` (no dependencies; `tests/` and dot-files are left out).
