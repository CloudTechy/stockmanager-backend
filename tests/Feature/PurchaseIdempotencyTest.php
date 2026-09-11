<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\User;
use App\AttributeProduct;
use App\Product;
use App\Attribute;

class PurchaseIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_purchase_with_same_key_does_not_double_increment()
    {
        // create user and auth
        $user = User::factory()->create();
        $this->actingAs($user, 'api');

        // create product, attribute, attribute_product
        $product = Product::factory()->create(['name' => 'Widget']);
        $attribute = Attribute::factory()->create(['type' => 'brandA']);
        $ap = AttributeProduct::create([
            'product_id' => $product->id,
            'attribute_id' => $attribute->id,
            'size' => 'M',
            'available_stock' => 10,
            'user_id' => $user->id,
            'purchase_price' => 100,
            'sale_price' => 150,
            'updated_by' => 'tester'
        ]);

        $payload = [
            'supplier_id' => 1,
            'purchaseDetails' => [
                [
                    'product' => 'Widget',
                    'brand' => 'brandA',
                    'size' => 'M',
                    'quantity' => 2,
                    'price' => 100,
                    'sale_price' => 150,
                    'pku' => 'PKU',
                    'category' => 'cat'
                ]
            ]
        ];

        $headers = ['Idempotency-Key' => 'test-key-1'];

        $this->postJson('/api/purchasedetails', $payload, $headers)->assertStatus(200);
        $this->postJson('/api/purchasedetails', $payload, $headers)->assertStatus(200);

        $this->assertDatabaseHas('attribute_product', [
            'id' => $ap->id,
            // available_stock should have increased by 2 only once -> 12
            'available_stock' => 12,
        ]);
    }

    public function test_same_key_different_payload_is_rejected()
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'api');

        $product = Product::factory()->create(['name' => 'Widget2']);
        $attribute = Attribute::factory()->create(['type' => 'brandB']);
        $ap = AttributeProduct::create([
            'product_id' => $product->id,
            'attribute_id' => $attribute->id,
            'size' => 'L',
            'available_stock' => 5,
            'user_id' => $user->id,
            'purchase_price' => 100,
            'sale_price' => 150,
            'updated_by' => 'tester'
        ]);

        $payload1 = [
            'supplier_id' => 1,
            'purchaseDetails' => [
                [
                    'product' => 'Widget2',
                    'brand' => 'brandB',
                    'size' => 'L',
                    'quantity' => 1,
                    'price' => 100,
                    'sale_price' => 150,
                    'pku' => 'PKU',
                    'category' => 'cat'
                ]
            ]
        ];

        $payload2 = $payload1;
        $payload2['purchaseDetails'][0]['quantity'] = 3; // different

        $headers = ['Idempotency-Key' => 'test-key-2'];

        $this->postJson('/api/purchasedetails', $payload1, $headers)->assertStatus(200);
        $this->postJson('/api/purchasedetails', $payload2, $headers)->assertStatus(409);

        // ensure stock changed only by first request
        $this->assertDatabaseHas('attribute_product', [
            'id' => $ap->id,
            'available_stock' => 6, // 5 + 1
        ]);
    }
}
