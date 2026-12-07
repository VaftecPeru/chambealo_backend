# C-108 · Expiración Segura de Reservas de Stock, Conciliación e Idempotencia

- **Proyecto:** CHAMBEALO Backend (`VaftecPeru/chambealo_backend`)
- **Rama local:** `integracion/julio-rodolfo-c106`
- **Fecha de verificación:** 2026-12-07

---

## 1. Arquitectura implementada

1. **TTL configurable (`config/inventory.php`):**
   - `ORDER_RESERVATION_TTL_MINUTES` (default `30`, mínimo `1`)
   - `ORDER_EXPIRATION_BATCH_SIZE` (default `100`, mínimo `1`)
   - `ORDER_UNCERTAIN_PAYMENT_GRACE_MINUTES` (default `60`, mínimo `1`)
2. **Campos de reserva en `orders` (`database/migrations/2026_12_07_000001_add_reservation_fields_to_orders_table.php`):**
   - `reservation_expires_at` (`timestamp`, nullable, indexado junto a `status`)
   - `stock_released_at` (`timestamp`, nullable)
   - En `OrderController::store()`, cada pedido nuevo fija `reservation_expires_at = now()->addMinutes(config('inventory.reservation_ttl_minutes'))`.
3. **Conciliación de pagos inciertos (`app/Services/PaymentReconciliationService.php`):**
   - Evalúa los pagos del pedido bajo `lockForUpdate()`:
     - `completed` / `paid` → `'paid'` (el pedido pasa a `Order::STATUS_PAID`, sin liberar stock).
     - `creating` / `creation_uncertain` / `pending` / `approved` (o estado desconocido) → `'uncertain'` (**fail-closed**, no libera stock ni cancela).
     - Sin pagos o todos en `failed` / `cancelled` / `expired` → `'releasable'`.
   - Soporta `setExternalResolver(?callable $resolver)` para conciliación activa con proveedor externo.
4. **Expiración idempotente y ordenada (`app/Services/StockReservationExpirationService.php`):**
   - Selecciona pedidos en `[checkout, payment_pending]` con `stock_released_at IS NULL` cuya reserva venció (`reservation_expires_at <= now` o fallback `created_at <= now - ttl`).
   - Dentro de `DB::transaction(..., 3)` con `lockForUpdate()` sobre `Order` y orden ascendente por `product_id` sobre `Product` (igual que `OrderController::store()` y `OrderController::cancel()` para evitar deadlocks):
     - Verifica nuevamente estado, `stock_released_at === null` y vencimiento.
     - Restituye stock, registra `InventoryMovement` (`type = in`, `reference_type = order`, `reference_id = order_id`), marca `status = cancelled` y `stock_released_at = now`, y audita en `audits` (`reservation_expired`).
   - `OrderController::cancel()` también bloquea doble devolución validando `stock_released_at !== null` y seteando `stock_released_at = now()` al cancelar.
5. **Job, Comando Artisan y Scheduler:**
   - Job único/idempotente: `app/Jobs/ExpireStockReservationsJob.php` (`ShouldQueue`, `ShouldBeUnique`).
   - Comando: `php artisan orders:expire-reservations {--ttl=} {--batch=} {--queue}` (`app/Console/Commands/ExpireStockReservationsCommand.php`).
   - Scheduler en `app/Console/Kernel.php`: `orders:expire-reservations` cada 5 minutos con `withoutOverlapping()`.

---

## 2. Verificación ejecutada (2026-12-07)

* **Sintaxis PHP (`php -l`):** 10/10 archivos sin errores de sintaxis.
* **`php artisan test --filter=StockReservationExpirationC108Test`:**
  - Resultado: **6/6 escenarios ejecutados sin fallos** (`exit code 0`, `82 assertions`, `3.06s`; 2 avisos de deprecación PHP 8.5 por `PDO::MYSQL_ATTR_SSL_CA` en `config/database.php`).
  - Cubre: TTL configurable y fallback por `created_at`, bloqueo fail-closed de pagos inciertos (`creating`, `creation_uncertain`, `pending`, `approved`), conciliación `paid` vs `failed`/`cancelled`, idempotencia de comando + job sin doble restitución, carrera cancelación manual vs expiración automática en ambos órdenes, y aislamiento multi-tenant.
* **Regresión (`php artisan test --filter="StockReservationTest|OrderInventoryC038Test|OrderStateMachineC036Test"`):**
  - Resultado: **15/15 escenarios ejecutados sin fallos** (`exit code 0`, `77 assertions`, `3.26s`; 2 avisos de deprecación PHP 8.5 por `PDO::MYSQL_ATTR_SSL_CA`).
