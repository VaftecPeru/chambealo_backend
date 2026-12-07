#!/usr/bin/env node
/**
 * C-109: Runner de verificación aislada contra PayPal Sandbox real.
 *
 * Nunca ejecuta contra producción: aborta si PAYPAL_ENV !== 'sandbox'.
 * Crea y consulta una orden de prueba de USD 1.00 con PayPal-Request-Id estable
 * sin realizar capturas ni pagos reales.
 */

import fs from 'node:fs';
import path from 'node:path';

function loadDotEnv(envPath) {
  if (!fs.existsSync(envPath)) return {};
  const lines = fs.readFileSync(envPath, 'utf8').split(/\r?\n/);
  const parsed = {};
  for (const line of lines) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#')) continue;
    const idx = trimmed.indexOf('=');
    if (idx === -1) continue;
    const key = trimmed.slice(0, idx).trim();
    let val = trimmed.slice(idx + 1).trim();
    if ((val.startsWith('"') && val.endsWith('"')) || (val.startsWith("'") && val.endsWith("'"))) {
      val = val.slice(1, -1);
    }
    parsed[key] = val;
  }
  return parsed;
}

const dotEnv = loadDotEnv(path.resolve(process.cwd(), '.env'));
const paypalEnv = (process.env.PAYPAL_ENV || dotEnv.PAYPAL_ENV || process.env.PAYPAL_MODE || dotEnv.PAYPAL_MODE || 'sandbox').toLowerCase();
const clientId = process.env.PAYPAL_CLIENT_ID || dotEnv.PAYPAL_CLIENT_ID || '';
const clientSecret = process.env.PAYPAL_CLIENT_SECRET || dotEnv.PAYPAL_CLIENT_SECRET || dotEnv.PAYPAL_SECRET || '';
const webhookId = process.env.PAYPAL_WEBHOOK_ID || dotEnv.PAYPAL_WEBHOOK_ID || '';

if (paypalEnv !== 'sandbox') {
  console.error(`ABORTADO: PAYPAL_ENV=${paypalEnv}. C-109 solo permite entorno 'sandbox' (sin pagos reales).`);
  process.exit(2);
}

if (!clientId || !clientSecret) {
  console.log('INFO: Faltan PAYPAL_CLIENT_ID y PAYPAL_CLIENT_SECRET reales de Sandbox en el entorno o .env.');
  console.log('Configura credenciales de PayPal Developer Sandbox y vuelve a ejecutar:');
  console.log('  PAYPAL_ENV=sandbox PAYPAL_CLIENT_ID=... PAYPAL_CLIENT_SECRET=... node scripts/paypal/verify_c109_sandbox.mjs');
  process.exit(0);
}

const SANDBOX_BASE = 'https://api-m.sandbox.paypal.com';

async function main() {
  const basicAuth = Buffer.from(`${clientId}:${clientSecret}`).toString('base64');

  const tokenRes = await fetch(`${SANDBOX_BASE}/v1/oauth2/token`, {
    method: 'POST',
    headers: {
      Authorization: `Basic ${basicAuth}`,
      'Content-Type': 'application/x-www-form-urlencoded',
    },
    body: 'grant_type=client_credentials',
  });

  const tokenJson = await tokenRes.json();
  if (!tokenRes.ok || !tokenJson.access_token) {
    console.error('ERROR OAuth2 Sandbox:', tokenRes.status, tokenJson.error || tokenJson.message || 'unknown');
    process.exit(1);
  }

  const requestId = `c109-sandbox-check-${Date.now()}`;
  const orderPayload = {
    intent: 'CAPTURE',
    purchase_units: [
      {
        reference_id: `C109-SMOKE-${Date.now()}`,
        amount: { currency_code: 'USD', value: '1.00' },
      },
    ],
  };

  const createRes = await fetch(`${SANDBOX_BASE}/v2/checkout/orders`, {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${tokenJson.access_token}`,
      'Content-Type': 'application/json',
      'PayPal-Request-Id': requestId,
    },
    body: JSON.stringify(orderPayload),
  });

  const createJson = await createRes.json();
  if (!createRes.ok || !createJson.id) {
    console.error('ERROR creando orden Sandbox:', createRes.status, createJson.message || 'unknown');
    process.exit(1);
  }

  // Verificar idempotencia de PayPal-Request-Id con el mismo requestId
  const retryRes = await fetch(`${SANDBOX_BASE}/v2/checkout/orders`, {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${tokenJson.access_token}`,
      'Content-Type': 'application/json',
      'PayPal-Request-Id': requestId,
    },
    body: JSON.stringify(orderPayload),
  });
  const retryJson = await retryRes.json();

  const report = {
    executed_at: new Date().toISOString(),
    environment: paypalEnv,
    api_base: SANDBOX_BASE,
    webhook_id_configured: Boolean(webhookId),
    oauth_ok: true,
    created_order_id: createJson.id,
    created_status: createJson.status,
    idempotent_retry_same_order_id: retryJson.id === createJson.id,
    captured: false,
  };

  const logDir = path.resolve(process.cwd(), 'storage/logs/paypal');
  fs.mkdirSync(logDir, { recursive: true });
  const outPath = path.join(logDir, `c109-sandbox-${Date.now()}.json`);
  fs.writeFileSync(outPath, JSON.stringify(report, null, 2));

  console.log('C-109 Sandbox OK:', JSON.stringify(report));
  console.log('Reporte guardado en:', outPath);
}

main().catch((err) => {
  console.error('ERROR inesperado:', err.message);
  process.exit(1);
});
