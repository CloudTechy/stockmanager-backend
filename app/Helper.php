<?php
namespace App;

use App\Http\Controllers\TransactionController;

use App\Jobs\ProcessInvoice;
use App\Jobs\ProcessTransaction;
use App\Order;
use App\Purchase;
use App\Invoice;
use App\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use App\Http\Resources\TransactionDetails;

class Helper
{

    /**
     * @param $data
     * @param string $error_message
     * @param int $code
     * @param $data
     * @return \Illuminate\Http\Response
     */

    public static function responseJson($data = [], $error_message, int $code)
    {
        $body = [

            'message' => $error_message,
        ];
        if ($code == 200) {
            $body['status'] = true;
            if (is_array($data)) {
                if (count($data) == 0 || ($data == null)) {
                    $body['message'] = 'data not found';
                    $body['status'] = false;
                    $body['error'] = 'invalid request parameter';
                    $code = 400;
                } else {
                    $body['data'] = $data;
                }
            } else {
                $body['data'] = $data;
            }

        } else {
            $body['status'] = false;
            $body['error'] = $data;
        }

        return response($body, $code);
    }
    public static function array_to_object(array $array)
    {
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $array[$key] = self::array_to_object($value);
            }
        }
        return (object) $array;
    }

    /**
     * @param object $errors
     * @param $message
     * @param int $code
     */

    public static function invalidRequest($errors, $message, $code = 400)
    {

        return self::responseJson($errors, $message, $code);
    }
    /**
     * @param object $data
     * @param $message
     * @param int $code
     */

    public static function validRequest($data, $message = 'Ok', $code = 200)
    {

        return self::responseJson($data, $message, 200);
    }

    public static function buildData($data, $total = 0)
    {
        $page = request()->query('page', 1);
        // $pageSize = request()->query('pageSize') == 0 ? $total : request()->query('pageSize');

        $data = [
            "item" => $data,
            "page" => (int) $page,
            "total" => $total,
        ];

        return $data;
    }
    public static function checkBooleanParameter($boolean)
    {

        if ($boolean == "true") {
            return 1;
        } else if ($boolean == "false") {
            return 0;
        } else if ($boolean > 1 || $boolean < 0 || !is_numeric($boolean)) {
            return Helper::inValidRequest('wrong parameter: sent parameter value must be boolean', 'Bad Request', 400);
            //throw new Exception("wrong parameter: sent parameter value must be boolean");

        } else {
            return $boolean;
        }
    }

    public static function createInvoice($orderPurchaseId, $type)
    {
        try {
            if ($type == 'order') {
                $order = Order::find($orderPurchaseId);
                $invoice['type'] = $type;
                $invoice['order_id'] = $orderPurchaseId;
                $invoice['user_id'] = $order->user_id;
                $invoice['amount'] = $order->amount;
                $invoice['cost'] = $order->cost;
                $invoice['staff'] = $order->user->username;

                $invoice = Invoice::create($invoice);
                ProcessInvoice::dispatch();

                static::createTransaction($invoice);

                // DB::commit();
                return InvoiceDetails::make($invoices);

            } else {
                $purchase =  Purchase::with('user')->findOrFail($orderPurchaseId);
                $invoiceData = [
                    'type' => $type,
                    'purchase_id' => $orderPurchaseId,
                    'user_id' => $purchase->user_id,
                    'staff' => $purchase->user->username ?? 'Unknown', // Default if user or username is null
                    'amount' => $purchase->amount,
                    'cost' => $purchase->amount,
                ];

                $invoice = Invoice::create($invoiceData);
                $transaction = static::createTransaction($invoice);
                ProcessInvoice::dispatch();

                DB::commit();
                return $transaction;
            }

        } catch (\Exception $bug) {
            DB::rollback();
            return null;
        }

    }

    public static function createTransaction($invoice)
    {

        try {
            
            $request = new Request(['invoice_id' => $invoice->id, 'invoice' => $invoice]);
            
            $transaction = new TransactionController;
            $res = $transaction->store($request);
            return $res;
        } catch (\Exception $bug) {
            DB::rollback();
            return null;
            // return $this->exception($bug, 'unknown error', 500);
        }


    }

    public static function userIsSuperAdmin()
    {

        if (!auth()->user()->activated || !auth()->user()->isSuperAdmin) {
            return false;
        } else {
            return true;
        }

    }

}
