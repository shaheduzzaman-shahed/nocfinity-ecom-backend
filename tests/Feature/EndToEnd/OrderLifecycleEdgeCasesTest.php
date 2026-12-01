<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Mail\OrderCancelledMail;
use App\Models\AppSetting;
use App\Models\Category;
use App\Models\Color;
use App\Models\Coupon;
use App\Models\CouponUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ProductVariant;
use App\Models\ShippingAddress;
use App\Models\Size;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    AppSetting::query()->updateOrCreate(
        ['setting_key' => 'store_currency'],
        ['setting_value' => 'USD', 'group_name' => 'currency'],
    );
    AppSetting::query()->updateOrCreate(
        ['setting_key' => 'shipping_fee'],
        ['setting_value' => '10.00', 'group_name' => 'shipping'],
    );
    AppSetting::query()->updateOrCreate(
        ['setting_key' => 'shipping_enabled'],
        ['setting_value' => '1', 'group_name' => 'shipping'],
    );

    config(['services.stripe.webhook_secret' => 'whsec_test_secret']);
});

function createEdgeCaseVariant(int $stock = 10, float $price = 100.00): ProductVariant
{
    $category = Category::factory()->create();
    $product = Product::factory()->for($category)->create([
        'regular_price' => $price,
        'discount_price' => $price,
        'is_active' => true,
    ]);

    $color = Color::factory()->create();
    $size = Size::factory()->create();

    return ProductVariant::factory()->for($product)->create([
        'color_id' => $color->id,
        'size_id' => $size->id,
        'sku' => 'EDGE-SKU-'.uniqid(),
        'stock' => $stock,
        'price_override' => $price,
        'is_active' => true,
    ]);
}

function createEdgeCaseOrder(
    User $customer,
    OrderStatus $status,
    ProductVariant $variant,
    int $quantity = 2
): Order {
    $address = ShippingAddress::factory()->for($customer)->create();
    $unitPrice = (float) ($variant->price_override ?? 100.00);
    $subtotal = $unitPrice * $quantity;
    $finalTotal = $subtotal + 10.00;

    $order = Order::factory()->create([
        'user_id' => $customer->id,
        'shipping_address_id' => $address->id,
        'order_number' => 'ORD-2026-'.str_pad((string) rand(1, 999999), 6, '0', STR_PAD_LEFT),
        'order_status' => $status,
        'payment_status' => in_array($status, [OrderStatus::Paid, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered])
            ? PaymentStatus::Paid
            : PaymentStatus::Pending,
        'subtotal' => $subtotal,
        'product_discount' => 0.00,
        'coupon_discount' => 0.00,
        'shipping_charge' => 10.00,
        'final_total' => $finalTotal,
        'currency' => 'USD',
        'ship_name' => $address->name,
        'ship_email' => 'customer@example.com',
        'ship_phone' => $address->phone,
        'ship_address' => $address->address,
        'ship_city' => $address->city,
        'ship_state' => $address->state,
        'ship_postal_code' => $address->postal_code,
        'ship_country' => $address->country,
    ]);

    $order->items()->create([
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'color_name' => $variant->color->name,
        'size_name' => $variant->size->name,
        'unit_price' => $unitPrice,
        'quantity' => $quantity,
        'line_subtotal' => $subtotal,
    ]);

    return $order;
}

test('cancellation at permitted stages: pending order cancellation does not restore stock', function () {
    $customer = User::factory()->customer()->create();
    $variant = createEdgeCaseVariant(10); // stock = 10
    $order = createEdgeCaseOrder($customer, OrderStatus::Pending, $variant, 2);

    Sanctum::actingAs($customer, ['customer']);

    $response = $this->postJson("/api/v1/orders/{$order->id}/cancel", [
        'reason' => 'Changed my mind before paying.',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.order_status', 'cancelled');

    // Stock was never deducted, so stock remains 10
    expect($variant->fresh()->stock)->toBe(10);
});

test('cancellation at permitted stages: paid order cancellation restores stock exactly once', function () {
    Mail::fake();

    $customer = User::factory()->customer()->create();
    $variant = createEdgeCaseVariant(8); // variant has 8 left (already deducted 2 upon payment)
    $order = createEdgeCaseOrder($customer, OrderStatus::Paid, $variant, 2);

    Sanctum::actingAs($customer, ['customer']);

    $response = $this->postJson("/api/v1/orders/{$order->id}/cancel", [
        'reason' => 'Ordered wrong size.',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.order_status', 'cancelled');

    // Stock restored: 8 + 2 = 10
    expect($variant->fresh()->stock)->toBe(10);

    Mail::assertSent(OrderCancelledMail::class, function ($mail) use ($order) {
        return $mail->order->id === $order->id;
    });

    // Idempotency: repeated cancel attempt is rejected and does not restore stock again
    $repeatResponse = $this->postJson("/api/v1/orders/{$order->id}/cancel", [
        'reason' => 'Duplicate cancel request',
    ]);
    $repeatResponse->assertUnprocessable();
    expect($variant->fresh()->stock)->toBe(10); // Still 10, not 12
});

test('customer cancellation rejected at forbidden stages (processing, shipped, delivered)', function () {
    $customer = User::factory()->customer()->create();
    $variant = createEdgeCaseVariant(10);

    Sanctum::actingAs($customer, ['customer']);

    // Processing
    $processingOrder = createEdgeCaseOrder($customer, OrderStatus::Processing, $variant);
    $this->postJson("/api/v1/orders/{$processingOrder->id}/cancel")
        ->assertUnprocessable();

    // Shipped
    $shippedOrder = createEdgeCaseOrder($customer, OrderStatus::Shipped, $variant);
    $this->postJson("/api/v1/orders/{$shippedOrder->id}/cancel")
        ->assertUnprocessable();

    // Delivered
    $deliveredOrder = createEdgeCaseOrder($customer, OrderStatus::Delivered, $variant);
    $this->postJson("/api/v1/orders/{$deliveredOrder->id}/cancel")
        ->assertUnprocessable();
});

test('staff cancellation permissions: allowed for pending, paid, processing; forbidden for shipped, delivered', function () {
    $admin = superAdminUser();
    $customer = User::factory()->customer()->create();
    $variant = createEdgeCaseVariant(10);

    Sanctum::actingAs($admin, ['admin']);

    // Staff can cancel processing order
    $processingOrder = createEdgeCaseOrder($customer, OrderStatus::Processing, $variant);
    $this->patchJson("/api/v1/admin/orders/{$processingOrder->id}/status", [
        'status' => 'cancelled',
        'reason' => 'Warehouse stock damaged.',
    ])->assertOk()->assertJsonPath('data.order_status', 'cancelled');

    // Staff CANNOT cancel shipped order
    $shippedOrder = createEdgeCaseOrder($customer, OrderStatus::Shipped, $variant);
    $this->patchJson("/api/v1/admin/orders/{$shippedOrder->id}/status", [
        'status' => 'cancelled',
    ])->assertUnprocessable();

    // Staff CANNOT cancel delivered order
    $deliveredOrder = createEdgeCaseOrder($customer, OrderStatus::Delivered, $variant);
    $this->patchJson("/api/v1/admin/orders/{$deliveredOrder->id}/status", [
        'status' => 'cancelled',
    ])->assertUnprocessable();
});

test('expired or invalid coupon rejection', function () {
    $customer = User::factory()->customer()->create();
    Sanctum::actingAs($customer, ['customer']);

    $variant = createEdgeCaseVariant(10, 100.00);
    $this->postJson('/api/v1/cart/items', [
        'product_variant_id' => $variant->id,
        'quantity' => 1,
    ]);

    // Expired coupon
    Coupon::factory()->create([
        'code' => 'EXPIRED2025',
        'is_active' => true,
        'valid_from' => now()->subMonths(3),
        'valid_until' => now()->subDay(),
    ]);

    $this->postJson('/api/v1/coupons/apply', ['code' => 'EXPIRED2025'])
        ->assertUnprocessable();

    // Inactive coupon
    Coupon::factory()->create([
        'code' => 'INACTIVE50',
        'is_active' => false,
        'valid_from' => now()->subDay(),
        'valid_until' => now()->addMonth(),
    ]);

    $this->postJson('/api/v1/coupons/apply', ['code' => 'INACTIVE50'])
        ->assertUnprocessable();
});

test('per-user coupon redemption limit enforced', function () {
    $customer = User::factory()->customer()->create();
    Sanctum::actingAs($customer, ['customer']);

    $variant = createEdgeCaseVariant(10, 100.00);
    $this->postJson('/api/v1/cart/items', [
        'product_variant_id' => $variant->id,
        'quantity' => 1,
    ]);

    $coupon = Coupon::factory()->create([
        'code' => 'ONCEPERUSER',
        'is_active' => true,
        'valid_from' => now()->subDay(),
        'valid_until' => now()->addMonth(),
    ]);

    // Record previous redemption
    $dummyOrder = createEdgeCaseOrder($customer, OrderStatus::Paid, $variant);
    CouponUser::create([
        'coupon_id' => $coupon->id,
        'user_id' => $customer->id,
        'order_id' => $dummyOrder->id,
    ]);

    $this->postJson('/api/v1/coupons/apply', ['code' => 'ONCEPERUSER'])
        ->assertUnprocessable();
});

test('payment failure webhook does not mark order paid and does not deduct stock', function () {
    Mail::fake();

    $customer = User::factory()->customer()->create();
    $variant = createEdgeCaseVariant(10);
    $order = createEdgeCaseOrder($customer, OrderStatus::Pending, $variant, 2);

    $paymentIntentId = 'pi_test_failed_'.uniqid();
    $payment = Payment::create([
        'order_id' => $order->id,
        'payment_provider' => 'stripe',
        'stripe_payment_intent_id' => $paymentIntentId,
        'amount' => $order->final_total,
        'currency' => 'USD',
        'payment_status' => 'pending',
    ]);

    $payload = json_encode([
        'id' => 'evt_test_'.uniqid(),
        'object' => 'event',
        'type' => 'payment_intent.payment_failed',
        'data' => [
            'object' => [
                'id' => $paymentIntentId,
                'object' => 'payment_intent',
                'amount' => (int) ($order->final_total * 100),
                'currency' => 'usd',
                'status' => 'requires_payment_method',
                'last_payment_error' => [
                    'message' => 'Insufficient funds on credit card.',
                ],
            ],
        ],
    ]);

    $response = $this->call(
        'POST',
        '/api/v1/payments/stripe/webhook',
        [],
        [],
        [],
        ['HTTP_STRIPE_SIGNATURE' => 'test_signature', 'CONTENT_TYPE' => 'application/json'],
        $payload,
    );

    $response->assertOk();

    // Order remains pending, stock was not deducted
    expect($order->fresh()->order_status)->toBe(OrderStatus::Pending);
    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Failed);
    expect($variant->fresh()->stock)->toBe(10);
    Mail::assertNothingSent();
});

test('duplicate webhook event handling is strictly idempotent', function () {
    Mail::fake();

    $customer = User::factory()->customer()->create();
    $variant = createEdgeCaseVariant(10);
    $order = createEdgeCaseOrder($customer, OrderStatus::Pending, $variant, 2);

    $paymentIntentId = 'pi_test_idem_'.uniqid();
    $payment = Payment::create([
        'order_id' => $order->id,
        'payment_provider' => 'stripe',
        'stripe_payment_intent_id' => $paymentIntentId,
        'amount' => $order->final_total,
        'currency' => 'USD',
        'payment_status' => 'pending',
    ]);

    $payload = json_encode([
        'id' => 'evt_test_'.uniqid(),
        'object' => 'event',
        'type' => 'payment_intent.succeeded',
        'data' => [
            'object' => [
                'id' => $paymentIntentId,
                'object' => 'payment_intent',
                'amount' => (int) ($order->final_total * 100),
                'currency' => 'usd',
                'status' => 'succeeded',
                'latest_charge' => 'ch_test_charge',
            ],
        ],
    ]);

    // First webhook call
    $firstCall = $this->call(
        'POST',
        '/api/v1/payments/stripe/webhook',
        [],
        [],
        [],
        ['HTTP_STRIPE_SIGNATURE' => 'test_signature', 'CONTENT_TYPE' => 'application/json'],
        $payload,
    );
    $firstCall->assertOk();
    expect($order->fresh()->order_status)->toBe(OrderStatus::Paid);
    expect($variant->fresh()->stock)->toBe(8); // 10 - 2 = 8

    // Second webhook call (replay / network retry)
    $secondCall = $this->call(
        'POST',
        '/api/v1/payments/stripe/webhook',
        [],
        [],
        [],
        ['HTTP_STRIPE_SIGNATURE' => 'test_signature', 'CONTENT_TYPE' => 'application/json'],
        $payload,
    );
    $secondCall->assertOk();

    // Stock was NOT deducted a second time
    expect($order->fresh()->order_status)->toBe(OrderStatus::Paid);
    expect($variant->fresh()->stock)->toBe(8);
});

test('customer IDOR protection: cannot access, cancel, or modify other customers resources', function () {
    $customerAlice = User::factory()->customer()->create(['name' => 'Alice']);
    $customerBob = User::factory()->customer()->create(['name' => 'Bob']);

    $variant = createEdgeCaseVariant(10);
    $aliceOrder = createEdgeCaseOrder($customerAlice, OrderStatus::Pending, $variant);
    $aliceAddress = ShippingAddress::factory()->for($customerAlice)->create();
    $aliceReview = ProductReview::factory()->create([
        'product_id' => $variant->product_id,
        'user_id' => $customerAlice->id,
    ]);

    // Bob attempts IDOR attacks
    Sanctum::actingAs($customerBob, ['customer']);

    // Order IDOR: cannot view or cancel Alice's order
    $this->getJson("/api/v1/orders/{$aliceOrder->id}")->assertNotFound();
    $this->postJson("/api/v1/orders/{$aliceOrder->id}/cancel")->assertNotFound();

    // Address IDOR: cannot view, update, or delete Alice's address
    $this->getJson("/api/v1/addresses/{$aliceAddress->id}")->assertNotFound();
    $this->putJson("/api/v1/addresses/{$aliceAddress->id}", ['name' => 'Bob Hacker'])->assertNotFound();
    $this->deleteJson("/api/v1/addresses/{$aliceAddress->id}")->assertNotFound();

    // Review IDOR: cannot update or delete Alice's review
    $this->putJson("/api/v1/reviews/{$aliceReview->id}", ['comment' => 'Tampered review text'])->assertForbidden();
    $this->deleteJson("/api/v1/reviews/{$aliceReview->id}")->assertForbidden();
});
