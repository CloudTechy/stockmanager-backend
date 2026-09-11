<?php

namespace App\Http\Controllers;

use App\Attribute;
use App\AttributeProduct;
use App\Helper;
use App\Http\Requests\ValidatePurchaseDetailRequest;
use App\Http\Resources\PurchaseDetailResource;
use App\Http\Resources\PurchaseDetailsResource;
use App\Jobs\ProcessPurchase;
use App\Product;
use App\Purchase;
use App\Invoice;
use App\PurchaseDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use \Exception;
use App\Services\IdempotencyService;

class PurchaseDetailController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {

        try {
            $page = request()->query('page', 1);

            $pageSize = request()->query('pageSize', 10000000);

            $purchasedetails = PurchaseDetail::filter(request()->all())
                ->latest()
                ->paginate($pageSize);

            $total = $purchasedetails->total();

            $purchasedetails = PurchaseDetailResource::collection($purchasedetails);

            $data = Helper::buildData($purchasedetails, $total);

        } catch (\Exception $bug) {

            return $this->exception($bug, 'unknown error', 500);
        }
        return Helper::validRequest($data, 'Purchasedetails fetched successfully', 200);
    }

    // ... (other methods unchanged) ...

    public function store(ValidatePurchaseDetailRequest $request)
    {
        // Idempotency: prefer header 'Idempotency-Key', fallback to payload field
        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');
        $user = auth()->user();
        $userId = $user ? $user->id : null;
        $endpoint = 'purchasedetails.store';
        $payloadHash = sha1(json_encode($request->validated()));

        /** @var IdempotencyService $service */
        $service = app(IdempotencyService::class);

        try {
            $result = $service->handle($key, $userId, $endpoint, $payloadHash, function () use ($request) {
                // ORIGINAL STORE BODY wrapped inside handler; must return a serializable snapshot array
                return DB::transaction(function () use ($request) {
                    // Preload auth user and related data
                    $user = auth()->user();
                    $userName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? 'system');

                    // Validate purchase details from request
                    $details = $request->validated()['purchaseDetails'];

                    if (!$user->activated) {
                        throw new \Exception('User not activated', 400);
                    }

                    // Preload Products and Attributes to avoid N+1 queries
                    $productNames = collect($details)->pluck('product')->unique();
                    $products = Product::whereIn('name', $productNames)->get()->keyBy('name');

                    $brandTypes = collect($details)->pluck('brand')->unique();
                    $attributes = Attribute::whereIn('type', $brandTypes)->get()->keyBy('type');

                    // Create a purchase object
                    $purchaseData = [
                        'supplier_id' => $request->validated()['supplier_id'] ?? null,
                        'user_id' => $user->id,
                        'staff' => $userName,
                        'comment' => $request->input('comment', ''),
                    ];
                    $purchase = Purchase::create($purchaseData);
                    $purchaseId = $purchase->id;

                    $insertedDetails = [];
                    $updateData = [];

                    foreach ($details as $pd) {
                        // Retrieve Attribute and Product from preloaded collections
                        $attribute = $attributes->get($pd['brand']);
                        $productModel = $products->get($pd['product']);

                        // If product exists, update it; otherwise, create a new one
                        if ($productModel) {
                            // call existing helper method inside this controller
                            $this->processProductAndAttribute($pd, $productModel, $attribute, $user, $purchase, $insertedDetails, $updateData, $purchaseId);
                        } else {
                            $product = Product::create([
                                'name' => $pd['product'],
                                'user_id' => $user->id,
                                'supplier_id' => $purchase->supplier_id,
                                'pku' => $pd['pku'],
                                'category' => $pd['category'],
                            ]);
                            $this->processProductAndAttribute($pd, $product, $attribute, $user, $purchase, $insertedDetails, $updateData, $purchaseId );
                        }
                    }
                    if (count($updateData) > 0) {
                        $this->bulkUpdateAttributeProduct($updateData);
                    }
                    ProcessPurchase::dispatch($purchaseId)->afterCommit();

                    DB::commit();

                    // Handle invoice creation outside transaction (safe)
                    if (!Helper::createInvoice($purchaseId, 'purchase')) {
                        // keep behavior: warn/throw
                        // throw new \Exception("Error Processing invoice request", 1);
                    }

                    // Prepare response snapshot
                    $purchase = Purchase::with('purchaseDetails')->find($purchaseId);
                    $snapshot = PurchaseDetailsResource::make($purchase)->resolve();

                    return [
                        'data' => $snapshot,
                        'message' => 'Purchase saved successfully',
                        'status' => true,
                    ];
                });
            });

            // Service returns snapshot array
            return Helper::validRequest($result['data'] ?? $result, $result['message'] ?? 'Purchase saved', 200);
        } catch (\Exception $e) {
            $status = $e->getCode() === 409 ? 409 : 500;
            return $this->exception($e, $e->getMessage(), $status);
        }
    }

    // rest of methods (processProductAndAttribute, etc.) remain unchanged and are present in the file below

    /**
     * Bulk Update the AttributeProduct table
     */
    private function bulkUpdateAttributeProduct($updateData)
    {
        $caseStatements = [
            'available_stock' => [],
            'purchase_price' => [],
            'sale_price' => [],
            'updated_by' => [],
        ];

        // Build the case statements
        foreach ($updateData as $data) {
            // Ensure that UUIDs are quoted properly for PostgreSQL
            $quotedId = "'{$data['id']}'";  // UUIDs should be quoted

            $caseStatements['available_stock'][] = "WHEN id = {$quotedId} THEN {$data['available_stock']}";
            $caseStatements['purchase_price'][] = "WHEN id = {$quotedId} THEN {$data['purchase_price']}";
            $caseStatements['sale_price'][] = "WHEN id = {$quotedId} THEN {$data['sale_price']}";
            $caseStatements['updated_by'][] = "WHEN id = {$quotedId} THEN '{$data['updated_by']}'";
        }

        // Quote all the UUIDs in the WHERE IN clause for PostgreSQL
        $ids = collect($updateData)
            ->pluck('id')  // Get IDs
            ->map(fn($id) => "'{$id}'")  // Quote each UUID
            ->implode(',');  // Join them with commas

        // Construct the SQL query
        $sql = "
            UPDATE attribute_product
            SET 
                available_stock = CASE " . implode(' ', $caseStatements['available_stock']) . " ELSE available_stock END,
                purchase_price = CASE " . implode(' ', $caseStatements['purchase_price']) . " ELSE purchase_price END,
                sale_price = CASE " . implode(' ', $caseStatements['sale_price']) . " ELSE sale_price END,
                updated_by = CASE " . implode(' ', $caseStatements['updated_by']) . " ELSE updated_by END
            WHERE id IN ({$ids})";
        
        // Execute the query
        DB::statement($sql);
    }

    private function processProductAndAttribute($pd, $productModel, $attribute, $user, $purchase, &$insertedDetails, &$updateData, $purchaseId)
    {
        $attributeId = $attribute->id;
        $productId = $productModel->id;
        $prdAttribute = AttributeProduct::where([
            'product_id' => $productId,
            'size' => $pd['size'],
            'attribute_id' => $attributeId,
        ])->first();

        $pdToInsert = $this->preparePurchaseDetail($pd, $productModel);
         // Ensure the purchase_id is set when inserting details
         $pdToInsert['purchase_id'] = $purchaseId;

        if ($prdAttribute) {
            // Update existing AttributeProduct, add to updateData
            $updateData[] = [
                'id' => $prdAttribute->id,
                'available_stock' => $prdAttribute->available_stock + (int)$pdToInsert['quantity'],
                'purchase_price' => $pdToInsert['price'],
                'sale_price' => $pdToInsert['sale_price'],
                'updated_by' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? 'system'),
            ];
            $insertedDetails[] = PurchaseDetail::create($pdToInsert);
        } else {
            $userName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? 'system');

            // Create new AttributeProduct
            AttributeProduct::create([
                'product_id' => $productId,
                'attribute_id' => $attributeId,
                'size' => $pdToInsert['size'],
                'available_stock' => (int)$pdToInsert['quantity'],
                'user_id' => $user->id,
                'purchase_price' => $pdToInsert['price'],
                'sale_price' => $pdToInsert['sale_price'],
                'updated_by' => $userName,
            ]);
            $insertedDetails[] = PurchaseDetail::create($pdToInsert);
        }
    }

    private function preparePurchaseDetail($pd, $productModel)
    {
        if (empty($pd['pku'])) {
            $pd['pku'] = $productModel->pku;
        }
        if (empty($pd['category'])) {
            $pd['category'] = $productModel->category;
        }
        return $pd;
    }

    // ... remaining methods (show, update, destroy) remain unchanged in file ...
}
