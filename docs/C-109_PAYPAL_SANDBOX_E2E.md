# C-109 · Validación PayPal Sandbox E2E, Firma de Webhooks e Idempotencia

- **Proyecto:** CHAMBEALO Backend (`VaftecPeru/chambealo_backend`)
- **Rama local:** `integracion/julio-rodolfo-c106`
- **Fecha de verificación:** 2026-12-07

---

## 1. Matriz de escenarios validados (`PayPalSandboxWebhookIdempotencyC109Test`)

| Escenario | Qué valida | Resultado |
|---|---|---|
| Aprobado + captura + reintentos idempotentes | `POST /api/payment/session` (PEN→USD), rechazo `409` en sesión duplicada, `POST /api/payment/confirm` captura 1 sola vez (`payment=completed`, `order=paid`, 1 `Transaction`), reintento de `confirm` y webhook `PAYMENT.CAPTURE.COMPLETED` sin doble captura ni cambio de stock (`18`). | APROBADO |
| Cancelado / no aprobado en PayPal | PayPal retorna `CREATED` (comprador regresó sin aprobar); `POST /api/payment/confirm` responde `422`, 0 llamadas a `/capture`, pedido permanece en `payment_pending` y stock en `18`. | APROBADO |
| Fallido (`PAYMENT.CAPTURE.DENIED`) + C-108 | Webhook firmado marca `payment=failed`; reintento es idempotente; `StockReservationExpirationService` (C-108) libera stock una sola vez (`18 → 20`) al vencer TTL; un `DENIED` tardío no degrada un pago `completed`. | APROBADO |
| Pendiente (`pending`) + bloqueo cancelación + C-108 | `GET /api/payment/status/{paymentId}` responde `200` (`status=pending`), `PATCH /api/orders/{orderId}/cancel` responde `409` y C-108 difiere la expiración (`deferred_uncertain=1`) sin liberar stock (`18`). | APROBADO |
| Firma de webhook fail-closed | Sin headers `PayPal-Transmission-*` → `401`; `verify-webhook-signature=FAILURE` → `401`; firma `SUCCESS` con importe alterado (`1.00` vs `28.57`) → `422`. Pago, pedido y stock intactos. | APROBADO |
| Aislamiento Sandbox (sin pagos reales) | Todas las llamadas salientes apuntan exclusivamente a `https://api-m.sandbox.paypal.com/*`; `Http::assertNotSent` confirma 0 peticiones a `api-m.paypal.com`. | APROBADO |

---

## 2. Bug detectado y corregido durante C-109

* **`GET /api/payment/status/{paymentId}` en `app/Http/Controllers/PaymentController.php` (línea 84):**
  * **Problema:** consultaba `Order::whereKey($payment->order_id)` (buscando `orders.id = 'ORD-...'` en vez de `orders.order_id`), devolviendo `404` incluso al dueño legítimo del pago.
  * **Solución:** actualizado a `Order::where('order_id', $payment->order_id)` preservando los filtros por `tenant_id` y `user_id`.

---

## 3. Runner para PayPal Sandbox real

* Script incluido: `scripts/paypal/verify_c109_sandbox.mjs` (sin dependencias externas).
* Aborta si `PAYPAL_ENV !== 'sandbox'` para impedir pagos reales.
* Cuando existan credenciales reales en `.env` (`PAYPAL_CLIENT_ID`, `PAYPAL_CLIENT_SECRET`), verifica OAuth2, creación de orden `$1.00 USD` y reintento idempotente con `PayPal-Request-Id` contra `https://api-m.sandbox.paypal.com`, guardando el reporte JSON en `storage/logs/paypal/`.

---

## 4. Resultados de ejecución (2026-12-07)

* `php artisan test --filter="PayPalSandboxWebhookIdempotencyC109Test|PaymentAuthorizationTest|PayPalOrderCreationTest|PaymentAtomicityC035Test|PaymentRepositoryTest"`
  * **Resultado:** **37/37 escenarios ejecutados sin fallos** (`exit code 0`, `187 assertions`, `2.69s`; 2 avisos de deprecación PHP 8.5 por `PDO::MYSQL_ATTR_SSL_CA` en `config/database.php`):
    - `PayPalSandboxWebhookIdempotencyC109Test`: 6/6 (`PASS`)
    - `PaymentAuthorizationTest`: 14/14 (`PASS`)
    - `PayPalOrderCreationTest`: 2/2 (`DEPR` PHP 8.5 por `PDO::MYSQL_ATTR_SSL_CA`)
    - `PaymentAtomicityC035Test`: 2/2 (`PASS`)
    - `PaymentRepositoryTest`: 13/13 (`PASS`)
