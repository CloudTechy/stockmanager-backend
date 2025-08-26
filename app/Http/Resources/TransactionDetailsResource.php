<?php

namespace App\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionDetailsResource extends JsonResource
{
    public function toArray($request)
    {
        $name = '';

        if ($this->invoice->type == "order" && $this->invoice->order && $this->invoice->order->customer) {
            $name = $this->invoice->order->customer->name;
        } elseif ($this->invoice->type == "purchase" && $this->invoice->purchase && $this->invoice->purchase->supplier) {
            $name = $this->invoice->purchase->supplier->name;
        }

        return [
            'id' => $this->id,
            'owner' => $name,
            'invoice_id' => $this->invoice_id,
            'user' => $this->user->first_name . ' ' . $this->user->last_name,
            'user_id' => $this->user_id,
            'tku' => $this->invoice->type . ' ' . $this->updated_at->format('Y-m-d H:i:s'),
            'amount' => (int) $this->amount,
            'payment' => (int) $this->payment,
            'status' => $this->status,
            'type' => $this->invoice->type,
            'due' => $this->due,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at->format('Y-m-d H:i:s'),
            'updated_at' => Carbon::createFromTimeStamp(strtotime($this->updated_at))->diffForHumans(),
            'date' => Carbon::createFromTimeStamp(strtotime($this->created_at))->diffForHumans(),
        ];
    }
}

