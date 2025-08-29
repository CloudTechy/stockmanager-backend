<?php

namespace App\Http\Controllers;

use App\Helper;
use App\Http\Resources\TransactionResource;
use App\Http\Resources\TransactionDetailsResource;
use App\Http\Resources\InvoiceDetails;
use App\Invoice;
use App\Jobs\ProcessTransaction;
use App\Transaction;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use \Exception;

class TransactionController extends Controller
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

            $pageSize = request()->query('pageSize', 10000000000000000);
            $transactions = Transaction::with('invoice',
                'user',)->filter(request()->all())
                ->orderBy("updated_at", 'desc')
                ->orderBy("created_at", 'desc')
                ->paginate($pageSize);

            $total = $transactions->total();

            $transactions = TransactionResource::collection($transactions);

            $data = Helper::buildData($transactions, $total);

            return Helper::validRequest($data, 'Transactions fetched successfully', 200);

        } catch (\Exception $bug) {

            return $this->exception($bug, 'unknown error', 500);
        }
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
    public function store(Request $request)
    {

        if (!auth()->user()->activated) {
            return Helper::inValidRequest('User not activated', 'Unauthorized Access!', 400);
        }
        $validated = $request->validate(['invoice_id' => 'required|string|exists:invoices,id']);
        $validated['user_id'] = auth()->id();
        $validated['staff'] = auth()->user()->username;
        $request->except('updated_by');
        $transaction = "";

        DB::beginTransaction();
        try
        {
            $invoice = Invoice::with('order.customer', 'purchase.supplier')->where('id', $validated['invoice_id'])->first();
            $type = $invoice->type;
            $validated['amount'] = $invoice->amount;
            $validated['cost'] = $invoice->cost;
            $validated['status'] = 'not-paid';

            if ($type == 'order') {
                $owing = $invoice->order->customer->owing + $invoice->amount;
                $transaction = Transaction::create($validated);
                $invoice->order->customer->update(['owing' => $owing]);

            } elseif ($type == 'purchase') {
                $owed = $invoice->purchase->supplier->owed + $invoice->amount;
                $transaction = Transaction::create($validated);
                $invoice->purchase->supplier->update(['owed' => $owed]);
            }

            DB::commit();
            ProcessTransaction::dispatch();

        } catch (\Exception $bug) {
            DB::rollback();
            return $this->exception($bug, 'unknown error', 500);
        }
        $transaction = Transaction::with('invoice.order.customer', 'invoice.purchase.supplier')->find($transaction->id);
        return Helper::validRequest(new TransactionDetailsResource($transaction), 'Transaction was sent successfully', 200);
            
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Transaction $transaction
     * @return \Illuminate\Http\Response
     */
    public function show(Transaction $transaction)
    {
        try {
            $transaction = $transaction->load([
                'invoice',
                'user',
            ]);

            $transaction = new TransactionResource($transaction);

            return Helper::validRequest($transaction, 'specified Transaction was fetched successfully', 200);

        } catch (\Exception $bug) {

            return $this->exception($bug, 'unknown error', 500);
        }
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Transaction $transaction
     * @return \Illuminate\Http\Response
     */
    public function edit(Transaction $transaction)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Transaction $transaction
     * @return \Illuminate\Http\Response
     */
    public function updatev0(Request $request, Transaction $transaction)
    {
        
        try {
            $request->only('payment','payment_mode', 'with_invoice','due_date');
            $user = auth()->user();
            $validated['updated_by'] = $user->username;
            $validated = $request->validate(['payment' => 'nullable|numeric', 'payment_mode' => 'nullable',  'due_date' => 'nullable|date']);
            if(empty( $validated['payment'])){
                return Helper::validRequest(["success" => $transaction], 'Transaction was updated successfully', 200);
            }
            $transaction = Transaction::with("invoice.order.customer", "invoice.purchase.supplier")->find($transaction->id);
            $invoice = $transaction->invoice;

            $type = $invoice->type;
            $old_payment = $transaction->payment;
            $new_payment =  $validated['payment'] ;
            $amount = $transaction->amount;
            $remaining_payment = $amount - $old_payment;
            $validated['staff'] = $user->username;

            
            if ($new_payment < $remaining_payment && !empty($new_payment)) {

                $validated['payment'] = $old_payment + $new_payment;
                $validated['status'] = 'pending';
                $transaction = $transaction->update($validated);
                if ($type == 'order') {

                    $owing = $invoice->order->customer->owing - $new_payment;
                    $invoice->order->customer->update(['owing' => $owing, 'due_date' => $validated['due_date']]);
                } elseif ($type == 'purchase') {
                    $owed = $invoice->purchase->supplier->owed - $new_payment;
                    $invoice->purchase->supplier->update(['owed' => $owed]);
                }

            } else {
                $balance = $new_payment - $remaining_payment;
                $validated['payment'] = $amount;
                $validated['status'] = 'paid';
                $validated['due_date'] = null;
                $invoice->update(['balance' => $balance]);

                $transaction = $transaction->update($validated);
                if ($type == 'order') {
                    $owing = $invoice->order->customer->owing - $new_payment;
                    if ($owing <= 0) {
                        $invoice->order->customer->update(['owing' => 0, 'due_date' => null]);
                    } else {
                        $invoice->order->customer->update(['owing' => $owing, 'due_date' => $validated['due_date']]);
                    }

                } elseif ($type == 'purchase') {
                    $owed = $invoice->purchase->supplier->owed - $new_payment;
                    if ($owed <= 0) {
                        $invoice->purchase->supplier->update(['owed' => 0, 'due_date' => null]);
                    } else {
                        $invoice->purchase->supplier->update(['owed' => $owed]);
                    }

                }

            }
            ProcessTransaction::dispatch();
            // check if with_invoice is true then send invoice to customer
            if (!empty($request->with_invoice) && $request->with_invoice == true) {
                return Helper::validRequest(["success" => $transaction], 'Transaction was updated successfully', 200);
            }
            

            return Helper::validRequest(["success" => $transaction], 'Transaction was updated successfully', 200);

        } catch (\Exception $bug) {

            return $this->exception($bug, 'unknown error', 500);
        }
    }
    public function update(Request $request, Transaction $transaction)
{
    try {
        // Validate request input
        $validated = $request->validate([
            'payment' => 'nullable|numeric',
            'payment_mode' => 'nullable|string',
            'due_date' => 'nullable|date',
        ]);

        // If no payment is provided, don't update
        if (empty($validated['payment'])) {
            if (!empty($request->with_invoice) && $request->with_invoice == true) {
                return Helper::validRequest([
                    "success" => true,
                    "transaction" => new TransactionResource($transaction),
                    'invoice' => InvoiceDetails::make($transaction->invoice),
                ], 'No payment provided, transaction unchanged.', 200);
            }
            return Helper::validRequest(["success" => true, "transaction" => $transaction], 'No payment provided, transaction unchanged.', 200);
        }

        // Get authenticated user
        $user = auth()->user();
        $validated['updated_by'] = $user->username;
        $validated['staff'] = $user->username;

        // Load related models
        $transaction->load('invoice.order.customer', 'invoice.purchase.supplier');
        $invoice = $transaction->invoice;
        $type = $invoice->type;

        // Calculate amounts
        $oldPayment = $transaction->payment;
        $newPayment = $validated['payment'];
        $amount = $transaction->amount;
        $remainingPayment = $amount - $oldPayment;

        // Payment logic
        if ($newPayment < $remainingPayment) {
            // Partial payment
            $validated['payment'] = $oldPayment + $newPayment;
            $validated['status'] = 'pending';
        } else {
            // Full or over payment
            $validated['payment'] = $amount;
            $validated['status'] = 'paid';
            $validated['due_date'] = null;
            $invoice->update([
                'balance' => $newPayment - $remainingPayment
            ]);
        }

        // Update the transaction
        $transaction->update($validated);

        // Update customer or supplier depending on transaction type
        if ($type === 'order') {
            $customer = $invoice->order->customer;
            $owing = $customer->owing - $newPayment;
            $customer->update([
                'owing' => max($owing, 0),
                'due_date' => $owing <= 0 ? null : ($validated['due_date'] ?? $customer->due_date),
            ]);
        } elseif ($type === 'purchase') {
            $supplier = $invoice->purchase->supplier;
            $owed = $supplier->owed - $newPayment;
            $supplier->update([
                'owed' => max($owed, 0),
                'due_date' => $owed <= 0 ? null : ($validated['due_date'] ?? $supplier->due_date),
            ]);
        }

        // Dispatch background job
        ProcessTransaction::dispatch();

        // If with_invoice is requested, return both
        if (!empty($request->with_invoice) && $request->with_invoice == true) {
            return Helper::validRequest([
                'transaction' => $transaction = new TransactionResource($transaction),
                'invoice' => InvoiceDetails::make($invoice),
            ], 'Transaction was updated successfully.', 200);
        }

        // Default return (just the transaction)
        return Helper::validRequest([
            'transaction' => $transaction = new TransactionResource($transaction),
        ], 'Transaction was updated successfully.', 200);

    } catch (\Exception $e) {
        return $this->exception($e, 'Unknown error occurred during transaction update.', 500);
    }
}


    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Transaction $transaction
     * @return \Illuminate\Http\Response
     */
    public function destroy(Transaction $transaction)
    {
        if (!auth()->user()->activated || !auth()->user()->isSuperAdmin) {
            return Helper::inValidRequest('User not Unauthorized or not Activated.', 'Unauthorized Access!', 400);
        }

        DB::beginTransaction();
        try {

            $transaction = $transaction->delete();

            DB::commit();
            ProcessTransaction::dispatch();

            return Helper::validRequest(["success" => $transaction], 'Transaction was deleted successfully', 200);

        } catch (\Exception $bug) {
            DB::rollback();
            return $this->exception($bug, 'unknown error', 500);
        }

    }

}
