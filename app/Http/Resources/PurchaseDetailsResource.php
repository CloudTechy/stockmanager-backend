<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class PurchaseDetailsResource extends JsonResource
{
    public function toArray($request)
    {
        $userName = null;
        if ($this->relationLoaded('user') && $this->user) {
            $userName = trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? ''));
        } elseif (isset($this->staff)) {
            $userName = $this->staff;
        }

        $transaction = null;
        $invoiceId = $this->invoiceID ?? ($this->invoice_id ?? null);

        if ($invoiceId) {
            if (class_exists('\App\Transaction')) {
                $transaction = \App\Transaction::where('invoice_id', $invoiceId)->first();
            } elseif (class_exists('\App\Models\Transaction')) {
                $transaction = \App\Models\Transaction::where('invoice_id', $invoiceId)->first();
            }
        }

        return [
            'id' => $this->id,
            'supplier_name' => $this->supplier_name,
            'user' => $userName,
            'comment' => $this->comment,
            'updated_by' => $this->updated_by,
            'supplier_id' => $this->supplier_id,
            'user_id' => $this->user_id,
            'invoice_id' => $invoiceId,
            'transaction_id' => $transaction ? $transaction->id : null,
            'purchaseDetails' => \App\Http\Resources\PurchaseDetailResource::collection($this->purchaseDetails ?? collect()),
            'Total_amount' => $this->amount ?? 0,
            'Total_quantity' => $this->quantity ?? 0,
        ];
    }
}
