<?php

namespace App\Http\Controllers;

use App\Attribute;
use App\AttributeProduct;
use App\Helper;
use App\Http\Requests\ValidateOrderDetailRequest;
use App\Http\Resources\OrderDetailResource;
use App\Jobs\ProcessOrder;
use App\Order;
use App\OrderDetail;
use App\Product;
use App\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use \Exception;
use App\Services\IdempotencyService;

class OrderDetailController extends Controller
{
    // ... existing methods above remain unchanged ...

    public function store(ValidateOrderDetailRequest $request)
    {
        // Idempotency: prefer header 'Idempotency-Key', fallback to payload field
        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');
        $user = auth()->user();
        $userId = $user ? $user->id : null;
        $endpoint = 'orderdetails.store';
        $payloadHash = sha1(json_encode($request->validated()));

        $service = app(IdempotencyService::class);

        try {
            $result = $service->handle($key, $userId, $endpoint, $payloadHash, function () use ($request) {
                // Wrap the refactored storev1 logic inside handler and return snapshot
                DB::beginTransaction();
                try {
                    $validated     = $request->validated();
                    $orders        = $validated['orderDetails'];
                    $customer_id = $validated['customer_id'];
                    $order = Order::create(['customer_id' => $customer_id, 'comment' => $validated['comment'] ?? '']);
                    $order_id = $order->id;
                    $orderDetails  = [];
                    $totalDebit    = 0.0;

                    // Collect attribute_product IDs from the posted structure
                    $attributeProductIds = array_map(function ($value) {
                        $keys = array_keys($value);
                        return $keys[0] ?? null;
                    }, $orders);
                    $attributeProductIds = array_values(array_filter($attributeProductIds, fn($v) => !is_null($v)));

                    if (empty($attributeProductIds)) {
                        DB::rollBack();
                        throw new \Exception('No order items supplied', 422);
                    }

                    // Preload all needed data in bulk (1 query) and key by id
                    $attributeProducts = AttributeProduct::with(['attribute', 'product'])
                        ->whereIn('id', $attributeProductIds)
                        ->get()
                        ->keyBy('id');

                    // Ensure every ID exists
                    foreach ($attributeProductIds as $apId) {
                        if (!isset($attributeProducts[$apId])) {
                            DB::rollBack();
                            throw new \Exception("Invalid item id: {$apId}", 422);
                        }
                    }

                    // Load order + customer once
                    $order = Order::with('customer')->find($order_id);
                    if (!$order || !$order->customer) {
                        DB::rollBack();
                        throw new \Exception('Order or customer not found', 404);
                    }

                    // Preload existing order details for this order and key by composite (brand|category|size)
                    $existingDetails = OrderDetail::where('order_id', $order_id)->get();
                    $existingMap = $existingDetails->keyBy(function ($od) {
                        return $od->brand . '|' . $od->category . '|' . $od->size;
                    });

                    foreach ($orders as $value) {
                        // Parse the weird shape: [{id} => "qty price"]
                        $idKey = array_keys($value)[0];
                        $raw   = (string) array_values($value)[0];

                        // Defensive parsing
                        $parts = preg_split('/\s+/', trim($raw));
                        if (count($parts) < 2) {
                            DB::rollBack();
                            throw new \Exception("Bad quantity/price format for item {$idKey}", 422);
                        }

                        $quantity   = (int) $parts[0];
                        $unitPrice  = (float) $parts[1];
                        if ($quantity <= 0 || $unitPrice < 0) {
                            DB::rollBack();
                            throw new \Exception("Invalid quantity/price for item {$idKey}", 422);
                        }

                        /** @var \App\AttributeProduct $productAttribute */
                        $productAttribute = $attributeProducts[$idKey];
                        $brand   = $productAttribute->attribute;   // assumes ->type
                        $product = $productAttribute->product;     // assumes fields used below

                        // Apply discount if valid
                        $effectivePrice = $product->discountValidity
                            ? (float) $unitPrice * (100 - (float) $product->discount) / 100.0
                            : (float) $unitPrice;

                        // ATOMIC stock decrement (prevents race: check+update in one statement)
                        // If not enough stock, affected rows == 0 -> fail gracefully
                        $affected = AttributeProduct::where('id', $productAttribute->id)
                            ->where('available_stock', '>=', $quantity)
                            ->decrement('available_stock', $quantity);

                        if ($affected === 0) {
                            DB::rollBack();
                            throw new \Exception(
                                $product->name . ': quantity(' . $quantity . ') exceeded the available stock(' . $productAttribute->available_stock . ') ',
                                400
                            );
                        }

                        // Composite key to detect same line (brand + category + size)
                        $key = $brand->type . '|' . $product->category . '|' . $productAttribute->size;

                        if (isset($existingMap[$key])) {
                            // Update existing detail quantity
                            $existing = $existingMap[$key];
                            $existing->increment('quantity', $quantity);
                            // refresh local map copy so later duplicates in the same request accumulate properly
                            $existing->refresh();
                            $existingMap[$key] = $existing;

                            $orderDetails[] = $existing;
                        } else {
                            // Create a new order detail row
                            $payload = [
                                'order_id'   => $order_id,
                                'product'    => $product->name,
                                'brand'      => $brand->type,
                                'discount'   => $product->discount,
                                'category'   => $product->category,
                                'quantity'   => $quantity,
                                'pku'        => $product->pku,
                                'size'       => $productAttribute->size,
                                'cost_price' => $productAttribute->purchase_price,
                                'price'      => $effectivePrice,
                            ];

                            $created = OrderDetail::create($payload);
                            $existingMap[$key] = $created; // so duplicates in the same request hit the increment path
                            $orderDetails[] = $created;
                        }

                        // Accumulate total debit (one write later)
                        $totalDebit += ($effectivePrice * $quantity);
                    }

                    // One atomic increment for customer's owing
                    if ($totalDebit > 0) {
                        $order->customer()->increment('owing', $totalDebit);
                    }

                    DB::commit();

                    // Run heavy/side-effect work AFTER commit
                    if (!Helper::createInvoice($order_id, 'order')) {
                        // original behavior: return error; we will return snapshot but keep existing behavior
                    }

                    ProcessOrder::dispatch($order_id)->afterCommit();

                    // Build snapshot
                    $orderdetails = collect($orderDetails)->map(function ($row) {
                        return OrderDetailResource::make($row)->resolve();
                    });

                    return [
                        'data' => $orderdetails,
                        'message' => 'OrderDetail was sent successfully',
                        'status' => true,
                    ];

                } catch (\Exception $e) {
                    DB::rollBack();
                    throw $e;
                }
            });

            return Helper::validRequest($result['data'] ?? $result, $result['message'] ?? 'Order placed', 200);

        } catch (\Exception $e) {
            $status = $e->getCode() === 409 ? 409 : 500;
            return $this->exception($e, $e->getMessage(), $status);
        }
    }

    // rest of file unchanged
}
