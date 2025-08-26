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

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */

    public function storev0(ValidatePurchaseDetailRequest $request)
    {

        DB::beginTransaction();

        try
        {

            $validated = $request->validated();
            $validated = $validated['purchaseDetails'];
            if (!auth()->user()->activated) {
                return Helper::inValidRequest('User not activated', 'Unauthorized Access!', 400);
            }

            $purchasedetails = [];

            foreach ($validated as $purchaseDetails => $purchaseDetail) {

                $validated = $purchaseDetail;
                $purchase = Purchase::find($validated['purchase_id']);
                $attribute_id = Attribute::where('type', $validated['brand'])->first()->id;
                $product = Product::where('name', $validated['product']);
                if (!empty($product->count())) {
                    $product_id = $product->first()->id;
                    $prdAttribute = AttributeProduct::where(['product_id' => $product_id, "size" => $validated['size'], "attribute_id" => $attribute_id]);
                    if ($prdAttribute->count() != 0) {
                        //create new purchase detail and update product attribute here
                        $quantity = $prdAttribute->first()->available_stock + $validated['quantity'];
                        $purchasedetail = PurchaseDetail::create($validated);
                        $user = auth()->user()->first_name . ' ' . auth()->user()->last_name;
                        if ($prdAttribute->update(['available_stock' => $quantity, 'purchase_price' => $validated['price'], 'sale_price' => $validated['sale_price'], 'updated_by' => $user])) {
                            array_push($purchasedetails, $purchasedetail);
                        }

                    } else {
                        $newPurchaseDetail = $validated;
                        $newPurchaseDetail['product_id'] = $product_id;
                        $newPurchaseDetail['attribute_id'] = $attribute_id;
                        $newPurchaseDetail['available_stock'] = $validated['quantity'];
                        $newPurchaseDetail['user_id'] = auth()->id();
                        $newPurchaseDetail['price'] = $validated['price'];
                        $newPurchaseDetail['sale_price'] = $validated['sale_price'];
                        $purchasedetail = PurchaseDetail::create($validated);
                        $productAttribute = AttributeProduct::create($newPurchaseDetail);
                        array_push($purchasedetails, $purchasedetail);

                        //

                    }

                } else {

                    //create new product and product attribute here
                    $newProduct = $validated;
                    $newProduct['name'] = $validated['product'];
                    $newProduct['user_id'] = auth()->id();
                    $newProduct['supplier_id'] = $purchase->supplier_id;

                    $product = Product::create($newProduct);
                    //create the attribute
                    $newPurchaseDetail = $validated;
                    $newPurchaseDetail['product_id'] = $product->id;
                    $newPurchaseDetail['attribute_id'] = $attribute_id;
                    $newPurchaseDetail['available_stock'] = $validated['quantity'];
                    $newPurchaseDetail['user_id'] = auth()->id();
                    $newPurchaseDetail['price'] = $validated['price'];
                    $newPurchaseDetail['sale_price'] = $validated['sale_price'];

                    $purchasedetail = PurchaseDetail::create($validated);
                    $productAttribute = AttributeProduct::create($newPurchaseDetail);
                    array_push($purchasedetails, $purchasedetail);

                }

            }
            ProcessPurchase::dispatch();
            DB::commit();
            $purchasedetails = collect($purchasedetails)->map(function ($row) {
                return PurchaseDetailResource::make($row)->resolve();

            });

            if (!Helper::createInvoice($validated['purchase_id'], 'purchase')) {

                throw new Exception("Error Processing invoice request", 1);

            }

            return Helper::validRequest($purchasedetails, 'PurchaseDetail was sent successfully', 200);

        } catch (\Exception $bug) {
            DB::rollback();
            return $this->exception($bug, 'unknown error', 500);
        }

    }
    
    public function storev1(ValidatePurchaseDetailRequest $request)
    {
        DB::beginTransaction();

        try {
            // Preload auth user and related data
            $user = auth()->user();
            $userName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? 'system');

            // Validate purchase details from request
            $details = $request->validated()['purchaseDetails'];

            if (!$user->activated) {
                return Helper::inValidRequest('User not activated', 'Unauthorized Access!', 400);
            }

            // Preload Products and Attributes to avoid N+1 queries
            $productNames = collect($details)->pluck('product')->unique();
            $products = Product::whereIn('name', $productNames)->get()->keyBy('name');

            $brandTypes = collect($details)->pluck('brand')->unique();
            $attributes = Attribute::whereIn('type', $brandTypes)->get()->keyBy('type');

            //create a purchase object 
            $purchaseData = [
                'supplier_id' => $details[0]['supplier_id'] ?? null,
                'user_id' => $user->id,
                'staff' => $userName,
                'comment' => $request->input('comment', ''),
            ];
            $purchase = Purchase::create($purchaseData);

            $insertedDetails = [];
            $purchaseId = $purchase->id;

            

            foreach ($details as $pd) {
                // Retrieve Purchase model
                $purchaseId = $purchase->id;

                // Retrieve Attribute and Product from preloaded collections
                $attribute = $attributes->get($pd['brand']);
                $productModel = $products->get($pd['product']);

                // Check if the product exists
                if ($productModel) {
                    $attributeId = $attribute->id;
                    $productId = $productModel->id;

                    // Check for existing AttributeProduct
                    $prdAttribute = AttributeProduct::where([
                        'product_id' => $productId,
                        'size' => $pd['size'],
                        'attribute_id' => $attributeId,
                    ])->first();

                    // Ensure required fields for PurchaseDetail
                    $pdToInsert = $this->preparePurchaseDetail($pd, $productModel);

                    if ($prdAttribute) {
                        // If attribute exists, update stock and prices
                        $insertedDetails[] = PurchaseDetail::create($pdToInsert);
                        $prdAttribute->increment('available_stock', (int)$pdToInsert['quantity']);
                        $prdAttribute->update([
                            'purchase_price' => $pdToInsert['price'],
                            'sale_price' => $pdToInsert['sale_price'],
                            'updated_by' => $userName,
                        ]);
                    } else {
                        // If attribute doesn't exist, create it
                        $insertedDetails[] = PurchaseDetail::create($pdToInsert);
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
                    }
                } else {
                    // If product doesn't exist, create it
                    $product = Product::create([
                        'name' => $pd['product'],
                        'user_id' => $user->id,
                        'supplier_id' => $purchase->supplier_id,
                        'pku' => $pd['pku'],
                        'category' => $pd['category'],
                    ]);

                    // Create AttributeProduct after creating product
                    AttributeProduct::create([
                        'product_id' => $product->id,
                        'attribute_id' => $attribute->id,
                        'size' => $pd['size'],
                        'available_stock' => (int)$pd['quantity'],
                        'user_id' => $user->id,
                        'purchase_price' => $pd['price'],
                        'sale_price' => $pd['sale_price'],
                        'updated_by' => $userName,
                    ]);

                    $insertedDetails[] = PurchaseDetail::create($pd);
                }
            }

            // Queue ProcessPurchase after commit to avoid race conditions
            ProcessPurchase::dispatch($purchaseId)->afterCommit();

            DB::commit();

            // Handle invoice creation outside transaction (safe)
            if (!Helper::createInvoice($purchaseId, 'purchase')) {
                Log::warning("Invoice creation failed for purchase ID {$purchaseId}");
            }

            // Prepare response with batch totals
            $purchase = Purchase::with('purchaseDetails')->find($purchaseId);
            $batchCollection = collect($insertedDetails);
            $totalAmount = $batchCollection->sum(fn($d) => (float)($d->price ?? 0) * (int)($d->quantity ?? 0));
            $totalQuantity = $batchCollection->sum(fn($d) => (int)($d->quantity ?? 0));

            $purchase->setAttribute('amount', $purchase->amount ?? $totalAmount);
            $purchase->setAttribute('quantity', $purchase->quantity ?? $totalQuantity);

            return Helper::validRequest(
                PurchaseDetailsResource::make($purchase)->resolve(),
                'Purchase saved successfully',
                200
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->exception($e, 'Unknown error', 500);
        }
    }

    public function store(ValidatePurchaseDetailRequest $request)
{
    try {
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
                    $this->processProductAndAttribute($pd, $productModel, $attribute, $user, $purchase, $insertedDetails, $updateData, $purchaseId);
                } else {
                    $product = Product::create([
                        'name' => $pd['product'],
                        'user_id' => $user->id,
                        'supplier_id' => $purchase->supplier_id,
                        'pku' => $pd['pku'],
                        'category' => $pd['category'],
                    ]);
                    $this->processProductAndAttribute($pd, $product, $attribute, $user, $purchase, $insertedDetails, $updateData);
                }
            }

            // Bulk Update: Process Updates using CASE for MySQL/PostgreSQL compatibility
            if (count($updateData) > 0) {
                $this->bulkUpdateAttributeProduct($updateData);
            }
            // DB::commit();

            // Queue ProcessPurchase after commit to avoid race conditions
            ProcessPurchase::dispatch($purchaseId)->afterCommit();
           
            $invoice = Helper::createInvoice($purchaseId, 'purchase');
            
            // var_dump($invoice);
            return $invoice;

            if (!$invoice) {
                throw new \Exception("Invoice creation failed for purchase ID {$purchaseId}", 500);
                // Log::warning("Invoice creation failed for purchase ID {$purchaseId}");
            }
            

           

            return Helper::validRequest(
                $invoice,
                'Purchase saved successfully',
                200
            );

            

            // Prepare response with batch totals
            // $purchase = Purchase::with('purchaseDetails')->find($purchaseId);
            // $batchCollection = collect($insertedDetails);
            // $totalAmount = $batchCollection->sum(fn($d) => (float)($d->price ?? 0) * (int)($d->quantity ?? 0));
            // $totalQuantity = $batchCollection->sum(fn($d) => (int)($d->quantity ?? 0));

            // $purchase->setAttribute('amount', $purchase->amount ?? $totalAmount);
            // $purchase->setAttribute('quantity', $purchase->quantity ?? $totalQuantity);
            
            
            
            
           
        });
    } catch (\Throwable $e) {
        // Log::error('Purchase creation failed: ' . $e->getMessage());
        return $this->exception($e, $e->getMessage(), 500);
    }
}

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


/**
 * Process product and attribute, and store the necessary details
 */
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
        $insertedDetails[] = PurchaseDetail::create($pd);
    }
}

/**
 * Prepares the PurchaseDetail for insertion, ensuring required fields are set.
 */
private function preparePurchaseDetail($pd, $productModel)
{
    // Fill in missing fields for PurchaseDetail
    if (empty($pd['pku'])) {
        $pd['pku'] = $productModel->pku;
    }
    if (empty($pd['category'])) {
        $pd['category'] = $productModel->category;
    }
    return $pd;
}




    /**
     * Display the specified resource.
     *
     * @param  PurchaseDetail $purchasedetail
     * @return \Illuminate\Http\Response
     */
    public function show(PurchaseDetail $purchasedetail)
    {

        try {

            $purchasedetail = new PurchaseDetailResource($purchasedetail);

            return Helper::validRequest($purchasedetail, 'specified PurchaseDetail was fetched successfully', 200);

        } catch (\Exception $bug) {

            return $this->exception($bug, 'unknown error', 500);
        }

    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\PurchaseDetail $purchasedetail
     * @return \Illuminate\Http\Response
     */
    public function edit(PurchaseDetail $purchasedetail)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\PurchaseDetail $purchasedetail
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, PurchaseDetail $purchasedetail)
    {
        $request->except('user_id');

        $validated = $request->validate([

            'pku' => 'string|exists:units,name',
            'price' => 'numeric',
            'sale_price' => 'numeric',
            'quantity' => 'numeric',

        ]);

        DB::beginTransaction();
        try {
            $user = auth()->user()->first_name . ' ' . auth()->user()->last_name;
            $validated['updated_by'] = $user;

            if (isset($validated['quantity'])) {

                $validated['available_stock'] = $validated['quantity'];
            }
            if (isset($validated['price'])) {

                $validated['purchase_price'] = $validated['price'];
            }

            $purchasedetail = $purchasedetail->update($validated);

            DB::commit();
            ProcessPurchase::dispatch();

        } catch (\Exception $bug) {
            DB::rollback();
            return $this->exception($bug, 'unknown error', 500);
        }
        return Helper::validRequest(["success" => $purchasedetail], 'PurchaseDetail was updated successfully', 200);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\PurchaseDetail $purchasedetail
     * @return \Illuminate\Http\Response
     */
    public function destroy(PurchaseDetail $purchasedetail)
    {
        if (!Helper::userIsSuperAdmin()) {
            return Helper::inValidRequest('User not Unauthorized or not Activated.', 'Unauthorized Access!', 400);
        }
        DB::beginTransaction();
        try {

            $purchasedetail = $purchasedetail->delete();

            DB::commit();
            ProcessPurchase::dispatch();

        } catch (\Exception $bug) {
            DB::rollback();
            return $this->exception($bug, 'unknown error', 500);
        }
        return Helper::validRequest(["success" => $purchasedetail], 'PurchaseDetail was deleted successfully', 200);
    }
}
