<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\AppSetting;
use App\Models\Category;
use App\Models\Color;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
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

test('complete customer-to-admin business workflow (26 sequential steps)', function () {
    Mail::fake();

    // Setup catalog: Category, Products, Colors, Sizes, Variants
    $category = Category::factory()->create([
        'name' => 'Women Fashion',
        'slug' => 'women-fashion',
        'is_active' => true,
    ]);

    $product = Product::factory()->for($category)->create([
        'name' => 'Cashmere Wrap Cardigan',
        'slug' => 'cashmere-wrap-cardigan',
        'regular_price' => 150.00,
        'discount_price' => 120.00, // 20% promotional discount
        'is_active' => true,
    ]);

    ProductImage::factory()->for($product)->primary()->create([
        'image_url' => 'products/cashmere-cardigan.jpg',
    ]);

    $color = Color::firstOrCreate(['name' => 'Oatmeal Heather'], ['hex_code' => '#D8C3A5']);
    $size = Size::firstOrCreate(['name' => 'Medium'], ['sort_order' => 2]);

    $variant = ProductVariant::factory()->for($product)->create([
        'color_id' => $color->id,
        'size_id' => $size->id,
        'sku' => 'CARD-CSH-OAT-M',
        'stock' => 10,
        'price_override' => null,
        'is_active' => true,
    ]);

    // Setup another variant for guest cart merge
    $guestVariant = ProductVariant::factory()->for($product)->create([
        'color_id' => $color->id,
        'size_id' => Size::firstOrCreate(['name' => 'Small'], ['sort_order' => 1])->id,
        'sku' => 'CARD-CSH-OAT-S',
        'stock' => 5,
        'price_override' => null,
        'is_active' => true,
    ]);

    // Setup a 10% coupon with min order $50
    $coupon = Coupon::factory()->create([
        'code' => 'WELCOME10',
        'type' => 'percentage',
        'value' => 10,
        'min_order_amount' => 50.00,
        'usage_limit' => 100,
        'usage_count' => 0,
        'is_active' => true,
        'valid_from' => now()->subDay(),
        'valid_until' => now()->addMonth(),
    ]);

    // -------------------------------------------------------------------------
    // Step 1: Customer registers
    // -------------------------------------------------------------------------
    $regResponse = $this->postJson('/api/v1/register', [
        'name' => 'Sophia Montgomery',
        'email' => 'sophia@example.com',
        'password' => 'SecurePass123!',
        'password_confirmation' => 'SecurePass123!',
    ]);

    $regResponse->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user.email', 'sophia@example.com')
        ->assertJsonPath('data.user.account_type', 'customer');

    $this->assertDatabaseHas('users', [
        'email' => 'sophia@example.com',
        'account_type' => 'customer',
    ]);

    // -------------------------------------------------------------------------
    // Step 2 & 3: Customer logs in
    // -------------------------------------------------------------------------
    $loginResponse = $this->postJson('/api/v1/login', [
        'email' => 'sophia@example.com',
        'password' => 'SecurePass123!',
    ]);

    $loginResponse->assertOk()
        ->assertJsonPath('success', true);

    $customerToken = $loginResponse->json('data.token');
    expect($customerToken)->not->toBeEmpty();

    $customer = User::where('email', 'sophia@example.com')->firstOrFail();
    Sanctum::actingAs($customer, ['customer']);

    // -------------------------------------------------------------------------
    // Step 4: Guest cart items merge into customer cart
    // -------------------------------------------------------------------------
    $mergeResponse = $this->postJson('/api/v1/cart/merge', [
        'items' => [
            ['product_variant_id' => $guestVariant->id, 'quantity' => 1],
        ],
    ]);

    $mergeResponse->assertOk()
        ->assertJsonPath('success', true);

    // -------------------------------------------------------------------------
    // Step 5: Customer browses fashion categories
    // -------------------------------------------------------------------------
    $categoriesResponse = $this->getJson('/api/v1/categories');
    $categoriesResponse->assertOk()
        ->assertJsonPath('success', true);
    expect(count($categoriesResponse->json('data')))->toBeGreaterThanOrEqual(1);

    // -------------------------------------------------------------------------
    // Step 6: Customer opens product and views details / reviews
    // -------------------------------------------------------------------------
    $productResponse = $this->getJson("/api/v1/products/{$product->id}");
    $productResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Cashmere Wrap Cardigan');
    expect((float) $productResponse->json('data.effective_price'))->toBe(120.00);

    // -------------------------------------------------------------------------
    // Step 7 & 8: Customer selects color/size and adds product to cart
    // -------------------------------------------------------------------------
    $cartAddResponse = $this->postJson('/api/v1/cart/items', [
        'product_variant_id' => $variant->id,
        'quantity' => 2,
    ]);

    $cartAddResponse->assertCreated()
        ->assertJsonPath('success', true);

    // -------------------------------------------------------------------------
    // Step 9: Customer applies a coupon
    // -------------------------------------------------------------------------
    $couponResponse = $this->postJson('/api/v1/coupons/apply', [
        'code' => 'WELCOME10',
    ]);

    $couponResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.coupon.code', 'WELCOME10');

    // -------------------------------------------------------------------------
    // Step 10: Customer manages shipping addresses
    // -------------------------------------------------------------------------
    $addressResponse = $this->postJson('/api/v1/addresses', [
        'name' => 'Sophia Montgomery',
        'email' => 'sophia@example.com',
        'phone' => '+1-555-0199',
        'address' => '456 Fifth Avenue, Apt 12B',
        'city' => 'New York',
        'state' => 'New York',
        'postal_code' => '10018',
        'country' => 'United States',
        'is_default' => true,
    ]);

    $addressResponse->assertCreated()
        ->assertJsonPath('success', true);
    $addressId = $addressResponse->json('data.id');

    // -------------------------------------------------------------------------
    // Step 11 & 12: Proceed to checkout preview & calculate financials
    // -------------------------------------------------------------------------
    // Items in cart:
    // 1x $guestVariant ($120.00)
    // 2x $variant ($120.00 ea = $240.00)
    // Subtotal: 3x $150 = $450.00
    // Product discount: 3x $30 = $90.00 (discounted items total: $360.00)
    // Coupon 10%: $36.00
    // Shipping: $10.00
    // Final total: $360.00 - $36.00 + $10.00 = $334.00
    $previewResponse = $this->getJson('/api/v1/checkout');
    $previewResponse->assertOk()
        ->assertJsonPath('success', true);

    expect((float) $previewResponse->json('data.summary.subtotal'))->toBe(450.00);
    expect((float) $previewResponse->json('data.summary.product_discount'))->toBe(90.00);
    expect((float) $previewResponse->json('data.summary.coupon_discount'))->toBe(36.00);
    expect((float) $previewResponse->json('data.summary.shipping_charge'))->toBe(10.00);
    expect((float) $previewResponse->json('data.summary.final_total'))->toBe(334.00);

    // -------------------------------------------------------------------------
    // Step 13: Customer submits checkout & initiates Stripe payment
    // -------------------------------------------------------------------------
    $checkoutResponse = $this->postJson('/api/v1/checkout', [
        'shipping_address_id' => $addressId,
    ]);

    $checkoutResponse->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.order_status', 'pending')
        ->assertJsonPath('data.payment_status', 'pending');

    $orderId = $checkoutResponse->json('data.id');
    $orderNumber = $checkoutResponse->json('data.order_number');
    $clientSecret = $checkoutResponse->json('data.client_secret');

    expect($orderNumber)->toMatch('/^ORD-\d{4}-\d{6}$/');
    expect($clientSecret)->not->toBeEmpty();

    // Check payment record created
    $payment = Payment::where('order_id', $orderId)->firstOrFail();
    expect($payment->payment_status)->toBe('pending');
    expect($payment->stripe_payment_intent_id)->not->toBeNull();

    // Verify stock is NOT deducted yet during pending checkout
    expect($variant->fresh()->stock)->toBe(10);
    expect($guestVariant->fresh()->stock)->toBe(5);

    // -------------------------------------------------------------------------
    // Step 14: System verifies payment via Stripe webhook
    // -------------------------------------------------------------------------
    $webhookPayload = json_encode([
        'id' => 'evt_test_'.uniqid(),
        'object' => 'event',
        'type' => 'payment_intent.succeeded',
        'data' => [
            'object' => [
                'id' => $payment->stripe_payment_intent_id,
                'object' => 'payment_intent',
                'amount' => 33400,
                'currency' => 'usd',
                'status' => 'succeeded',
                'latest_charge' => 'ch_test_charge_sophia',
            ],
        ],
    ]);

    $webhookResponse = $this->call(
        'POST',
        '/api/v1/payments/stripe/webhook',
        [],
        [],
        [],
        ['HTTP_STRIPE_SIGNATURE' => 'test_signature', 'CONTENT_TYPE' => 'application/json'],
        $webhookPayload,
    );

    $webhookResponse->assertOk()
        ->assertJsonPath('success', true);

    // -------------------------------------------------------------------------
    // Step 15 & 16: Order snapshots & inventory atomic deduction
    // -------------------------------------------------------------------------
    $order = Order::with('items')->findOrFail($orderId);
    expect($order->order_status)->toBe(OrderStatus::Paid);
    expect($order->payment_status)->toBe(PaymentStatus::Paid);
    expect($order->paid_at)->not->toBeNull();

    // Verify historical immutability snapshots
    expect($order->ship_name)->toBe('Sophia Montgomery');
    expect($order->ship_address)->toBe('456 Fifth Avenue, Apt 12B');
    expect($order->ship_city)->toBe('New York');
    expect($order->ship_state)->toBe('New York');
    expect($order->ship_postal_code)->toBe('10018');

    $orderedCardiganItem = $order->items->firstWhere('product_variant_id', $variant->id);
    expect($orderedCardiganItem->product_name)->toBe('Cashmere Wrap Cardigan');
    expect($orderedCardiganItem->sku)->toBe('CARD-CSH-OAT-M');
    expect($orderedCardiganItem->color_name)->toBe('Oatmeal Heather');
    expect($orderedCardiganItem->size_name)->toBe('Medium');
    expect((float) $orderedCardiganItem->unit_price)->toBe(120.00);

    // Stock deduction verified: 10 - 2 = 8, 5 - 1 = 4
    expect($variant->fresh()->stock)->toBe(8);
    expect($guestVariant->fresh()->stock)->toBe(4);

    // -------------------------------------------------------------------------
    // Step 17: Coupon usage recorded in coupon_user and incremented
    // -------------------------------------------------------------------------
    $this->assertDatabaseHas('coupon_user', [
        'coupon_id' => $coupon->id,
        'user_id' => $customer->id,
        'order_id' => $order->id,
    ]);
    expect($coupon->fresh()->usage_count)->toBe(1);

    // -------------------------------------------------------------------------
    // Step 18: Customer receives order confirmation email
    // -------------------------------------------------------------------------
    Mail::assertSent(OrderConfirmationMail::class, function (OrderConfirmationMail $mail) use ($order) {
        return $mail->order->id === $order->id && $mail->hasTo('sophia@example.com');
    });

    // -------------------------------------------------------------------------
    // Step 19: Customer views order confirmation & order details
    // -------------------------------------------------------------------------
    $confirmationResponse = $this->getJson("/api/v1/orders/{$order->id}/confirmation");
    $confirmationResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.order_number', $order->order_number)
        ->assertJsonPath('data.order_status', 'paid');

    $orderDetailResponse = $this->getJson("/api/v1/orders/{$order->id}");
    $orderDetailResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.id', $order->id);

    // -------------------------------------------------------------------------
    // Step 20: Admin sees the new order on dashboard & order list
    // -------------------------------------------------------------------------
    $admin = superAdminUser();
    Sanctum::actingAs($admin, ['admin']);

    $adminDashboard = $this->getJson('/api/v1/admin/dashboard');
    $adminDashboard->assertOk()
        ->assertJsonPath('success', true);
    expect($adminDashboard->json('data.today_orders'))->toBeGreaterThanOrEqual(1);

    $adminOrderList = $this->getJson('/api/v1/admin/orders');
    $adminOrderList->assertOk()
        ->assertJsonPath('success', true);
    $orderNumbers = collect($adminOrderList->json('data'))->pluck('order_number');
    expect($orderNumbers)->toContain($order->order_number);

    // -------------------------------------------------------------------------
    // Step 21 & 22: Admin advances order: Paid → Processing → Shipped → Delivered
    //               Customer receives status emails at each transition
    // -------------------------------------------------------------------------
    // Transition 1: Processing
    $processingResponse = $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
        'status' => 'processing',
        'note' => 'Order packaged at fulfillment center.',
    ]);
    $processingResponse->assertOk()
        ->assertJsonPath('data.order_status', 'processing');

    Mail::assertSent(OrderStatusUpdatedMail::class, function ($mail) use ($order) {
        return $mail->order->id === $order->id && $mail->order->order_status === OrderStatus::Processing;
    });

    // Transition 2: Shipped
    $shippedResponse = $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
        'status' => 'shipped',
        'note' => 'Dispatched with tracking number TRK-987654321.',
    ]);
    $shippedResponse->assertOk()
        ->assertJsonPath('data.order_status', 'shipped');

    Mail::assertSent(OrderStatusUpdatedMail::class, function ($mail) use ($order) {
        return $mail->order->id === $order->id && $mail->order->order_status === OrderStatus::Shipped;
    });

    // Transition 3: Delivered
    $deliveredResponse = $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
        'status' => 'delivered',
        'note' => 'Delivered to resident.',
    ]);
    $deliveredResponse->assertOk()
        ->assertJsonPath('data.order_status', 'delivered');

    Mail::assertSent(OrderStatusUpdatedMail::class, function ($mail) use ($order) {
        return $mail->order->id === $order->id && $mail->order->order_status === OrderStatus::Delivered;
    });

    // -------------------------------------------------------------------------
    // Step 23: Customer views completed order with immutable history
    // -------------------------------------------------------------------------
    Sanctum::actingAs($customer, ['customer']);
    $finalOrderResponse = $this->getJson("/api/v1/orders/{$order->id}");
    $finalOrderResponse->assertOk()
        ->assertJsonPath('data.order_status', 'delivered')
        ->assertJsonPath('data.can_cancel', false);

    // -------------------------------------------------------------------------
    // Step 24: Customer submits review (verified purchase badge is set)
    // -------------------------------------------------------------------------
    $reviewResponse = $this->postJson("/api/v1/products/{$product->id}/reviews", [
        'rating' => 5,
        'title' => 'Exquisite Quality!',
        'comment' => 'The cashmere is extraordinarily soft and lightweight. Flawless stitching and fit.',
    ]);

    $reviewResponse->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.is_verified_purchase', true)
        ->assertJsonPath('data.status', 'pending');

    $reviewId = $reviewResponse->json('data.id');

    // Storefront public reviews does NOT show pending reviews
    $publicReviewsResponse = $this->getJson("/api/v1/products/{$product->id}/reviews");
    $publicReviewsResponse->assertOk();
    $reviewIds = collect($publicReviewsResponse->json('data'))->pluck('id');
    expect($reviewIds)->not->toContain($reviewId);

    // -------------------------------------------------------------------------
    // Step 25: Admin moderates the review (approved)
    // -------------------------------------------------------------------------
    Sanctum::actingAs($admin, ['admin']);
    $moderateResponse = $this->patchJson("/api/v1/admin/reviews/{$reviewId}/status", [
        'status' => 'approved',
    ]);

    $moderateResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'approved');

    // -------------------------------------------------------------------------
    // Step 26: Product page reflects updated aggregate rating & approved review
    // -------------------------------------------------------------------------
    $updatedProductResponse = $this->getJson("/api/v1/products/{$product->id}");
    $updatedProductResponse->assertOk()
        ->assertJsonPath('data.reviews_count', 1);
    expect((float) $updatedProductResponse->json('data.average_rating'))->toBe(5.0);

    $publicApprovedReviews = $this->getJson("/api/v1/products/{$product->id}/reviews");
    $publicApprovedReviews->assertOk()
        ->assertJsonPath('data.0.id', $reviewId)
        ->assertJsonPath('data.0.is_verified_purchase', true)
        ->assertJsonPath('data.0.rating', 5);
});
