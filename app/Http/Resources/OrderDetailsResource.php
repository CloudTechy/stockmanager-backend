<?php

namespace App\Http\Resources;

use App\Transaction;
use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\OrderDetailResource;

class OrderDetailsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        // Eager-loaded relationships are already present here, so no need to query again

        // Directly use already eager-loaded relationships for user and customer
        $userFullName = $this->user ? $this->user->first_name . ' ' . $this->user->last_name : null;
        // $customer = new CustomerResource($this->customer);
        
        // We can safely use the eager-loaded `transaction` relationship if it exists
        $transaction = $this->transaction;

        return [
            'id' => $this->id,
            'customer_name' => $this->customer_name,
            'user' => $userFullName, // Use full name from eager-loaded user
            'comment' => $this->comment,
            'updated_by' => $this->updated_by,
            'customer_id' => $this->customer_id,
            'user_id' => $this->user_id,
            'invoice_id' => $this->invoiceId,
            'transaction_id' => $transaction ? $transaction->id : null, // Use the eager-loaded transaction
            'status' => $transaction ? $transaction->status : null,
            'orderDetails' => OrderDetailResource::collection($this->orderDetails), // Use already loaded order details
            'Total_amount' => $this->amount,
            'Total_quantity' => $this->quantity,
            'created_at' => $this->created_at->format('Y-m-d'),
            'updated_at' => $this->updated_at->format('Y-m-d'),
            'date' => Carbon::createFromTimeStamp(strtotime($this->created_at))->diffForHumans(),
        ];
    }
}
