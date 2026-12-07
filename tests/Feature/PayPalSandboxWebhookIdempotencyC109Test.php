<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\StockReservationExpirationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * C-109: Validación PayPal Sandbox E2E, firma de webhooks, reintentos e idempotencia.
 */
class PayPalSandboxWebhookIdempotencyC109Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestTenant(1);
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::fake();
        Cache::forget('paypal_fx_usd_pen');

        config([
            'payment.default_currency' => 'PEN',
            'payment.paypal.environment' => 'sandbox',
            'payment.paypal.client_id' => 'sb-client-c109',
            'payment.paypal.client_secret' => 'sb-secret-c109',
            'payment.paypal.webhook_id' => 'WH-SANDBOX-C109',
            'payment.paypal_fx.max_age_minutes' => 1440,
        ]);
    }

    protected function tearDown(): void
    {
        Cache::forget('paypal_fx_usd_pen');

        parent::tearDown();
    }

    private function acting(User $user): static
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . auth('api')->login($user),
            'Accept' => 'application/json',
        ]);
    }

    private function createProductFixture(int $stock = 20): Product
    {
        $owner = User::factory()->vendor()->create(['tenant_id' => 1]);

        $brand = Brand::create([
            'user_id' => $owner->user_id,
            'brand_name' => 'Marca C109',
            'visibility_status' => 'visible',
        ]);
        DB::table('brands')->where('brand_id', $brand->brand_id)->update(['tenant_id' => 1]);

        $category = Category::create([
            'name' => 'Categoria C109',
            'slug' => 'cat-c109-' . uniqid(),
        ]);
        DB::table('categories')->where('category_id', $category->category_id)->update(['tenant_id' => 1]);

        $product = Product::create([
            'brand_id' => $brand->brand_id,
            'category_id' => $category->category_id,
            'name' => 'Taladro Sandbox C109',
            'slug' => 'taladro-c109-' . uniqid(),
            'price' => 50.00,
            'stock' => $stock,
            'status' => 'active',
        ]);
        DB::table('products')->where('product_id', $product->product_id)->update(['tenant_id' => 1]);

        return $product->fresh();
    }

    private function createOrderViaApi(User $customer, Product $product, int $qty = 2): Order
    {
        $res = $this->acting($customer)->postJson('/api/orders', [
            'items' => [['product_id' => $product->product_id, 'quantity' => $qty]],
            'shipping_address' => ['city' => 'Lima', 'street' => 'Av. Arequipa 100'],
            'billing_address' => ['city' => 'Lima', 'street' => 'Av. Arequipa 100'],
        ])->assertCreated();

        return Order::where('order_id', $res->json('order.order_id'))->firstOrFail();
    }

    private function webhookHeaders(): array
    {
        return [
            'PayPal-Transmission-Id' => 'tx-c109-' . uniqid(),
            'PayPal-Transmission-Time' => now()->toIso8601String(),
            'PayPal-Cert-Url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-C109',
            'PayPal-Auth-Algo' => 'SHA256withRSA',
            'PayPal-Transmission-Sig' => 'valid-sandbox-sig-c109',
        ];
    }

    private function assertNoProductionPayPalCalls(): void
    {
        Http::assertNotSent(
            fn (HttpClientRequest $request) => str_contains($request->url(), 'api-m.paypal.com')
        );
    }

    public function test_approved_flow_capture_and_idempotent_retries_prevent_double_capture_and_stock_drift(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(20);
        $order = $this->createOrderViaApi($customer, $product, 2);

        $this->assertSame(18, $product->fresh()->stock);

        $paypalOrderId = 'PP-SB-APPROVED-109';
        $captureId = 'CAP-SB-APPROVED-109';
        $captured = false;
        $captureRequests = 0;

        Http::fake(function (HttpClientRequest $request) use ($order, $paypalOrderId, $captureId, &$captured, &$captureRequests) {
            $url = $request->url();

            if ($url === 'https://open.er-api.com/v6/latest/USD') {
                return Http::response([
                    'result' => 'success',
                    'rates' => ['PEN' => 3.50],
                    'time_last_update_utc' => now()->toRfc7231String(),
                ], 200);
            }

            if ($url === 'https://api-m.sandbox.paypal.com/v1/oauth2/token') {
                return Http::response(['access_token' => 'SB_ACCESS_TOKEN'], 200);
            }

            if ($url === 'https://api-m.sandbox.paypal.com/v2/checkout/orders') {
                return Http::response([
                    'id' => $paypalOrderId,
                    'status' => 'CREATED',
                    'links' => [[
                        'rel' => 'approve',
                        'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=' . $paypalOrderId,
                    ]],
                ], 201);
            }

            if ($url === "https://api-m.sandbox.paypal.com/v2/checkout/orders/{$paypalOrderId}" && $request->method() === 'GET') {
                if (!$captured) {
                    return Http::response([
                        'id' => $paypalOrderId,
                        'status' => 'APPROVED',
                        'purchase_units' => [[
                            'reference_id' => $order->order_id,
                            'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                        ]],
                    ], 200);
                }

                return Http::response([
                    'id' => $paypalOrderId,
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'reference_id' => $order->order_id,
                        'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                        'payments' => [
                            'captures' => [[
                                'id' => $captureId,
                                'status' => 'COMPLETED',
                                'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                            ]],
                        ],
                    ]],
                ], 200);
            }

            if ($url === "https://api-m.sandbox.paypal.com/v2/checkout/orders/{$paypalOrderId}/capture") {
                $captureRequests++;
                $captured = true;

                return Http::response([
                    'id' => $paypalOrderId,
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'reference_id' => $order->order_id,
                        'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                        'payments' => [
                            'captures' => [[
                                'id' => $captureId,
                                'status' => 'COMPLETED',
                                'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                            ]],
                        ],
                    ]],
                ], 201);
            }

            if ($url === 'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature') {
                return Http::response(['verification_status' => 'SUCCESS'], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        // 1. Crear sesión PayPal Sandbox (100 PEN -> 28.57 USD)
        $this->acting($customer)->postJson('/api/payment/session', [
            'gateway' => 'paypal',
            'order_id' => $order->id,
        ])->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.amount', '28.57')
            ->assertJsonPath('data.gateway_id', $paypalOrderId);

        // Reintento de sesión sobre pedido activo debe rechazarse con 409
        $this->acting($customer)->postJson('/api/payment/session', [
            'gateway' => 'paypal',
            'order_id' => $order->id,
        ])->assertStatus(409);

        // 2. Confirmar pago (captura única)
        $this->acting($customer)->postJson('/api/payment/confirm', [
            'gateway' => 'paypal',
            'payment_id' => $paypalOrderId,
        ])->assertOk()->assertJsonPath('status', 'completed');

        $this->assertSame(1, $captureRequests);
        $this->assertSame('completed', Payment::where('payment_id', $paypalOrderId)->value('status'));
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(1, Transaction::where('order_id', $order->order_id)->count());
        $this->assertSame(18, $product->fresh()->stock);

        // 3. Reintento de confirm no vuelve a capturar ni duplica Transaction
        $this->acting($customer)->postJson('/api/payment/confirm', [
            'gateway' => 'paypal',
            'payment_id' => $paypalOrderId,
        ])->assertOk()->assertJsonPath('status', 'completed');

        $this->assertSame(1, $captureRequests);
        $this->assertSame(1, Transaction::where('order_id', $order->order_id)->count());
        $this->assertSame(18, $product->fresh()->stock);

        // 4. Reintento por webhook PAYMENT.CAPTURE.COMPLETED firmado -> idempotente
        $this->withHeaders($this->webhookHeaders())->postJson('/api/payment/webhook/paypal', [
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource' => [
                'id' => $captureId,
                'status' => 'COMPLETED',
                'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                'supplementary_data' => ['related_ids' => ['order_id' => $paypalOrderId]],
            ],
        ])->assertOk();

        $this->assertSame(1, $captureRequests);
        $this->assertSame(1, Transaction::where('order_id', $order->order_id)->count());
        $this->assertSame(18, $product->fresh()->stock);
        $this->assertNoProductionPayPalCalls();
    }

    public function test_cancelled_or_unapproved_paypal_order_is_rejected_without_capture_or_stock_change(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(20);
        $order = $this->createOrderViaApi($customer, $product, 2);

        $paypalOrderId = 'PP-SB-CANCELLED-109';
        $captureRequests = 0;

        Http::fake(function (HttpClientRequest $request) use ($order, $paypalOrderId, &$captureRequests) {
            $url = $request->url();

            if ($url === 'https://open.er-api.com/v6/latest/USD') {
                return Http::response([
                    'result' => 'success',
                    'rates' => ['PEN' => 3.50],
                    'time_last_update_utc' => now()->toRfc7231String(),
                ], 200);
            }
            if ($url === 'https://api-m.sandbox.paypal.com/v1/oauth2/token') {
                return Http::response(['access_token' => 'SB_ACCESS_TOKEN'], 200);
            }
            if ($url === 'https://api-m.sandbox.paypal.com/v2/checkout/orders') {
                return Http::response([
                    'id' => $paypalOrderId,
                    'status' => 'CREATED',
                    'links' => [['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=' . $paypalOrderId]],
                ], 201);
            }
            if ($url === "https://api-m.sandbox.paypal.com/v2/checkout/orders/{$paypalOrderId}") {
                return Http::response([
                    'id' => $paypalOrderId,
                    'status' => 'CREATED',
                    'purchase_units' => [[
                        'reference_id' => $order->order_id,
                        'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                    ]],
                ], 200);
            }
            if (str_contains($url, '/capture')) {
                $captureRequests++;
            }

            return Http::response([], 500);
        });

        $this->acting($customer)->postJson('/api/payment/session', [
            'gateway' => 'paypal',
            'order_id' => $order->id,
        ])->assertOk();

        // El comprador canceló en PayPal y regresó sin aprobar
        $this->acting($customer)->postJson('/api/payment/confirm', [
            'gateway' => 'paypal',
            'payment_id' => $paypalOrderId,
        ])->assertUnprocessable();

        $this->assertSame(0, $captureRequests);
        $this->assertSame('pending', Payment::where('payment_id', $paypalOrderId)->value('status'));
        $this->assertSame(Order::STATUS_PAYMENT_PENDING, $order->fresh()->status);
        $this->assertSame(18, $product->fresh()->stock);
        $this->assertNoProductionPayPalCalls();
    }

    public function test_failed_capture_denied_webhook_is_idempotent_enables_single_stock_release_and_never_downgrades_paid(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(20);
        $order = $this->createOrderViaApi($customer, $product, 2);

        $paypalOrderId = 'PP-SB-DENIED-109';
        $captureId = 'CAP-SB-DENIED-109';

        Payment::create([
            'order_id' => $order->order_id,
            'email' => $customer->email,
            'amount' => '28.57',
            'currency' => 'USD',
            'status' => 'pending',
            'gateway' => 'paypal',
            'payment_id' => $paypalOrderId,
            'tenant_id' => 1,
            'user_id' => $customer->user_id,
        ]);

        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'SB_ACCESS_TOKEN'], 200),
            'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
            "https://api-m.sandbox.paypal.com/v2/checkout/orders/{$paypalOrderId}" => Http::response([
                'id' => $paypalOrderId,
                'status' => 'APPROVED',
                'purchase_units' => [[
                    'reference_id' => $order->order_id,
                    'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                ]],
            ], 200),
            "https://api-m.sandbox.paypal.com/v2/payments/captures/{$captureId}" => Http::response([
                'id' => $captureId,
                'status' => 'DENIED',
                'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                'status_details' => ['reason' => 'RISK_DECLINE'],
                'supplementary_data' => ['related_ids' => ['order_id' => $paypalOrderId]],
            ], 200),
        ]);

        $deniedPayload = [
            'event_type' => 'PAYMENT.CAPTURE.DENIED',
            'resource' => [
                'id' => $captureId,
                'status' => 'DENIED',
                'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                'supplementary_data' => ['related_ids' => ['order_id' => $paypalOrderId]],
            ],
        ];

        $this->withHeaders($this->webhookHeaders())
            ->postJson('/api/payment/webhook/paypal', $deniedPayload)
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        // Reintento del webhook DENIED es idempotente
        $this->withHeaders($this->webhookHeaders())
            ->postJson('/api/payment/webhook/paypal', $deniedPayload)
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        $this->assertSame('failed', Payment::where('payment_id', $paypalOrderId)->value('status'));
        $this->assertSame(18, $product->fresh()->stock);

        // Integración C-108: al vencer TTL de un pago definitivamente failed, libera stock exactamente una vez
        $order->update(['reservation_expires_at' => now()->subMinutes(5)]);
        $summary = app(StockReservationExpirationService::class)->expireDueReservations();
        $this->assertSame(1, $summary['expired']);
        $this->assertSame(2, $summary['released_units']);
        $this->assertSame(20, $product->fresh()->stock);

        // Webhook DENIED tardío sobre un pago ya completed no lo degrada
        $paidOrder = $this->createOrderViaApi($customer, $product, 1);
        $paidPaypalId = 'PP-SB-ALREADY-PAID-109';
        Payment::create([
            'order_id' => $paidOrder->order_id,
            'email' => $customer->email,
            'amount' => '14.29',
            'currency' => 'USD',
            'status' => 'completed',
            'gateway' => 'paypal',
            'payment_id' => $paidPaypalId,
            'tenant_id' => 1,
            'user_id' => $customer->user_id,
        ]);

        $this->withHeaders($this->webhookHeaders())->postJson('/api/payment/webhook/paypal', [
            'event_type' => 'PAYMENT.CAPTURE.DENIED',
            'resource' => [
                'id' => 'CAP-LATE-DENIED',
                'status' => 'DENIED',
                'amount' => ['currency_code' => 'USD', 'value' => '14.29'],
                'supplementary_data' => ['related_ids' => ['order_id' => $paidPaypalId]],
            ],
        ])->assertOk();

        $this->assertSame('completed', Payment::where('payment_id', $paidPaypalId)->value('status'));
        $this->assertSame(19, $product->fresh()->stock);
        $this->assertNoProductionPayPalCalls();
    }

    public function test_pending_payment_reports_status_blocks_manual_cancel_and_defers_c108_expiration(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(20);
        $order = $this->createOrderViaApi($customer, $product, 2);

        $paypalOrderId = 'PP-SB-PENDING-109';
        Payment::create([
            'order_id' => $order->order_id,
            'email' => $customer->email,
            'amount' => '28.57',
            'currency' => 'USD',
            'status' => 'pending',
            'gateway' => 'paypal',
            'payment_id' => $paypalOrderId,
            'tenant_id' => 1,
            'user_id' => $customer->user_id,
        ]);

        $this->acting($customer)
            ->getJson("/api/payment/status/{$paypalOrderId}")
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $this->acting($customer)
            ->patchJson("/api/orders/{$order->order_id}/cancel")
            ->assertStatus(409);

        $order->update(['reservation_expires_at' => now()->subMinutes(10)]);
        $summary = app(StockReservationExpirationService::class)->expireDueReservations();

        $this->assertSame(1, $summary['deferred_uncertain']);
        $this->assertSame(0, $summary['expired']);
        $this->assertSame(18, $product->fresh()->stock);
    }

    public function test_webhook_signature_validation_fails_closed_on_missing_headers_invalid_signature_and_amount_mismatch(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(20);
        $order = $this->createOrderViaApi($customer, $product, 2);

        $paypalOrderId = 'PP-SB-SIG-109';
        $captureId = 'CAP-SB-SIG-109';

        Payment::create([
            'order_id' => $order->order_id,
            'email' => $customer->email,
            'amount' => '28.57',
            'currency' => 'USD',
            'status' => 'pending',
            'gateway' => 'paypal',
            'payment_id' => $paypalOrderId,
            'tenant_id' => 1,
            'user_id' => $customer->user_id,
        ]);

        $payload = [
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource' => [
                'id' => $captureId,
                'status' => 'COMPLETED',
                'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                'supplementary_data' => ['related_ids' => ['order_id' => $paypalOrderId]],
            ],
        ];

        // 1. Sin headers de firma -> 401
        $this->postJson('/api/payment/webhook/paypal', $payload)->assertUnauthorized();

        $verifyStatus = 'FAILURE';

        Http::fake(function (HttpClientRequest $request) use ($order, $paypalOrderId, $captureId, &$verifyStatus) {
            $url = $request->url();

            if ($url === 'https://api-m.sandbox.paypal.com/v1/oauth2/token') {
                return Http::response(['access_token' => 'SB_ACCESS_TOKEN'], 200);
            }

            if ($url === 'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature') {
                return Http::response(['verification_status' => $verifyStatus], 200);
            }

            if ($url === "https://api-m.sandbox.paypal.com/v2/checkout/orders/{$paypalOrderId}") {
                return Http::response([
                    'id' => $paypalOrderId,
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'reference_id' => $order->order_id,
                        'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                        'payments' => [
                            'captures' => [[
                                'id' => $captureId,
                                'status' => 'COMPLETED',
                                'amount' => ['currency_code' => 'USD', 'value' => '28.57'],
                            ]],
                        ],
                    ]],
                ], 200);
            }

            return Http::response([], 500);
        });

        // 2. PayPal verify-webhook-signature responde FAILURE -> 401
        $this->withHeaders($this->webhookHeaders())
            ->postJson('/api/payment/webhook/paypal', $payload)
            ->assertUnauthorized();

        // 3. Firma válida, pero monto alterado en el payload respecto a PayPal -> 422
        $verifyStatus = 'SUCCESS';

        $tamperedPayload = $payload;
        $tamperedPayload['resource']['amount']['value'] = '1.00';

        $this->withHeaders($this->webhookHeaders())
            ->postJson('/api/payment/webhook/paypal', $tamperedPayload)
            ->assertUnprocessable();

        $this->assertSame('pending', Payment::where('payment_id', $paypalOrderId)->value('status'));
        $this->assertSame(Order::STATUS_CHECKOUT, $order->fresh()->status);
        $this->assertSame(18, $product->fresh()->stock);
        $this->assertNoProductionPayPalCalls();
    }

    public function test_sandbox_mode_never_calls_production_paypal_api(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(10);
        $order = $this->createOrderViaApi($customer, $product, 1);

        $paypalOrderId = 'PP-SB-ISOLATION-109';

        Http::fake([
            'https://open.er-api.com/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['PEN' => 3.50],
                'time_last_update_utc' => now()->toRfc7231String(),
            ], 200),
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'SB_ACCESS_TOKEN'], 200),
            'https://api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response([
                'id' => $paypalOrderId,
                'status' => 'CREATED',
                'links' => [['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=' . $paypalOrderId]],
            ], 201),
        ]);

        $this->acting($customer)->postJson('/api/payment/session', [
            'gateway' => 'paypal',
            'order_id' => $order->id,
        ])->assertOk();

        Http::assertSent(fn (HttpClientRequest $req) => str_starts_with($req->url(), 'https://api-m.sandbox.paypal.com/'));
        $this->assertNoProductionPayPalCalls();
    }
}
