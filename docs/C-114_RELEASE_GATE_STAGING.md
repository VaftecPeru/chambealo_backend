# C-114 · Gate de Staging, Migraciones, Backup/Restore Aislado y Rollback

- **Proyecto:** CHAMBEALO Backend (`VaftecPeru/chambealo_backend`)
- **Rama evaluada:** `integracion/julio-rodolfo-c106`
- **Responsables (Bitácora):** Rodolfo / Julio
- **Fecha de actualización:** 2026-12-07

---

## 1. Pre-requisitos de entorno (Staging)

1. Variables obligatorias en `.env` de staging:
   - `APP_ENV=staging` y `APP_DEBUG=false`
   - `DB_CONNECTION=mysql` apuntando exclusivamente a la base de datos aislada de staging
   - `JWT_SECRET` y `APP_KEY` únicos de staging
   - `PAYPAL_ENV=sandbox`, `PAYPAL_CLIENT_ID`, `PAYPAL_CLIENT_SECRET`, `PAYPAL_WEBHOOK_ID`
   - `ORDER_RESERVATION_TTL_MINUTES=30`, `ORDER_EXPIRATION_BATCH_SIZE=100`
   - `FRONTEND_URL` configurado al dominio real de staging
2. Almacenamiento público:
   ```bash
   php artisan storage:link
   ```
3. Scheduler / Queue worker activo para C-108 (`orders:expire-reservations` cada 5 minutos):
   - Cron del sistema: `* * * * * cd /ruta/chambealo_backend && php artisan schedule:run >> /dev/null 2>&1`

---

## 2. Backup previo y prueba de restauración aislada (MySQL)

Antes de correr migraciones en staging, tomar backup consistente y verificar su restauración en una BD temporal aislada (`chambealo_restore_check`):

```bash
# 1. Generar respaldo con marca de tiempo
TS=$(date +%Y%m%d_%H%M%S)
BACKUP_FILE="storage/backups/staging_pre_release_${TS}.sql"
mkdir -p storage/backups
mysqldump --single-transaction --routines --triggers -u "$DB_USERNAME" -p"$DB_PASSWORD" "$DB_DATABASE" > "$BACKUP_FILE"

# 2. Restaurar en base de datos temporal aislada (no toca staging)
mysql -u "$DB_USERNAME" -p"$DB_PASSWORD" -e "DROP DATABASE IF EXISTS chambealo_restore_check; CREATE DATABASE chambealo_restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u "$DB_USERNAME" -p"$DB_PASSWORD" chambealo_restore_check < "$BACKUP_FILE"

# 3. Verificar integridad mínima de tablas críticas y conteos
mysql -u "$DB_USERNAME" -p"$DB_PASSWORD" -D chambealo_restore_check -e "
SELECT 'tenants' AS tbl, COUNT(*) AS total FROM tenants
UNION ALL SELECT 'users', COUNT(*) FROM users
UNION ALL SELECT 'products', COUNT(*) FROM products
UNION ALL SELECT 'orders', COUNT(*) FROM orders
UNION ALL SELECT 'payments', COUNT(*) FROM payments
UNION ALL SELECT 'transactions', COUNT(*) FROM transactions
UNION ALL SELECT 'inventory_movements', COUNT(*) FROM inventory_movements
UNION ALL SELECT 'audits', COUNT(*) FROM audits;
"

# 4. Limpiar BD temporal tras capturar evidencia
mysql -u "$DB_USERNAME" -p"$DB_PASSWORD" -e "DROP DATABASE IF EXISTS chambealo_restore_check;"
```

---

## 3. Ejecución controlada de migraciones y verificación de despliegue

```bash
php artisan down --retry=60
php artisan migrate --force
php artisan db:seed --class=TenantSeeder --force
php artisan config:clear
php artisan route:clear
php artisan cache:clear
php artisan up
```

### Verificación posterior al despliegue
1. **Smoke E2E C-112 contra staging:**
   ```bash
   API_BASE_URL=https://<staging-api>/api \
   FRONTEND_BASE_URL=https://<staging-frontend> \
   PR_REF=integracion/julio-rodolfo-c106 \
   node scripts/e2e/run_c112_e2e.mjs
   ```
   *(También disponible vía GitHub Actions en `.github/workflows/e2e-c112.yml`.)*
2. **Smoke PayPal Sandbox C-109 (sin pagos reales):**
   ```bash
   PAYPAL_ENV=sandbox node scripts/paypal/verify_c109_sandbox.mjs
   ```
3. **Conciliación inventario / pagos antes de liberar:**
   ```bash
   php artisan orders:expire-reservations --ttl=30 --batch=100
   ```
   Confirmar que no queden pedidos `paid` con `stock_released_at` no nulo, ni duplicados en `transactions` o `inventory_movements`.

---

## 4. Procedimiento de Rollback

Si falla cualquier verificación en staging o durante la ventana de liberación:

```bash
php artisan down --retry=60
# 1. Revertir las migraciones de la entrega actual (ajustar --step según cantidad aplicada)
php artisan migrate:rollback --step=1 --force

# 2. Volver al código del tag/SHA previo estable
git checkout <SHA_ESTABLE_ANTERIOR>

# 3. Si hubo mutación de datos incompatible, restaurar desde $BACKUP_FILE
mysql -u "$DB_USERNAME" -p"$DB_PASSWORD" "$DB_DATABASE" < "$BACKUP_FILE"

php artisan config:clear
php artisan cache:clear
php artisan up
```

---

## 5. Reporte Gate GO / NO-GO (Estado actual pre-staging)

| Criterio Gate | Evidencia verificada | Estado |
|---|---|---|
| **C-106** Aislamiento tenant fail-closed | Integrado en `integracion/julio-rodolfo-c106`; `TenantMiddlewareFailClosedTest` (10/10) + `TenantScopeFailClosedTest` (2/2) | **VERIFICADO (CI/Local)** |
| **C-107** Matriz cross-tenant y roles | `CrossTenantAndRoleMatrixC107Test` (**7/7**, incluido `403` sin tenant) + `AuditC039Test` (**6/6**) | **VERIFICADO (CI/Local)** |
| **C-108** Expiración segura de stock | `StockReservationExpirationC108Test` (**6/6**) + regresión pedidos/stock (**15/15**) | **VERIFICADO (CI/Local)** |
| **C-109** PayPal Sandbox, webhooks e idempotencia | `PayPalSandboxWebhookIdempotencyC109Test` (**6/6**) + regresión pagos (**31/31**) + prueba visual real Sandbox | **VERIFICADO (Local)** *(webhook real requiere URL pública)* |
| **C-112** E2E flujo completo | `E2EStorefrontJourneyC112Test` (**4/4**) + regresión auth/tenant (**23/23**) | **VERIFICADO (CI/Local)** *(pendiente corrida en staging)* |
| **Suite completa backend** | `php artisan test`: **144/144 escenarios sin fallos** (`2 deprecated` PHP 8.5, `142 passed`, `746 assertions`) | **APROBADO** |
| **Staging UAT + Backup/Restore real** | Pendiente de aprovisionamiento de servidor staging por VAFTEC | **PENDIENTE ENTORNO** |
| **Decisión GO/NO-GO para `main`** | **NO-GO a `main` hasta ejecutar UAT y backup/restore sobre el servidor staging real** | **GATE ACTIVO** |
