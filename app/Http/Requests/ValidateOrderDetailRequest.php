<?php

namespace App\Http\Requests;

use App\AttributeProduct;
use Illuminate\Foundation\Http\FormRequest;

class ValidateOrderDetailRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $rule = [
            'order_id' => 'required|string|exists:orders,id',
            'orderDetails' => [
                'required',
                'min:1', // make sure the input array is not empty <= edited
                'array',
                function ($attribute, $value, $fail) {
                    // index arr 
                    $ids = [];
                    for ($i = 0; $i < count($value); $i++) {
                        array_push($ids, array_keys($value[$i]));
                    }
                    $ids = array_unique($ids, SORT_REGULAR);

                    // query to check if array keys is not valid
                    $AttributeProducttWithinArrIDs = AttributeProduct::whereIn('id', $ids)->count();

                    if ($AttributeProducttWithinArrIDs != count($ids)) {
                        return $fail($attribute . ' is invalid.');
                    }

                    // -> "orderDetails is invalid"
                },
            ],

            'orderDetails.*' => [
                'required',
                'min:1', //
                function ($attribute, $value, $fail) {

                    foreach ($value as $id => $weight) {

                        $quantity = explode(" ", $weight);
                         $quantity = $quantity[0];

                        $attributeProduct = AttributeProduct::find($id);

                        if (!empty($attributeProduct->available_stock)) {

                            if (($attributeProduct->available_stock - $quantity) < 0) {

                                return $fail($attribute . ' quantity(' . $quantity . ') exceeded the available stock(' . $attributeProduct->available_stock . ') ');

                            }
                        }

                    }

                },
            ],

        ];
        $rules = [
            'comment' => 'string',
            'customer_id' => 'required|integer|exists:customers,id',
            'orderDetails' => [
                'required',
                'array',
                'min:1', 
                function ($attribute, $value, $fail) {
                    $ids = [];
                    foreach ($value as $item) {
                        if (is_array($item) && isset($item['id'])) {
                            $ids[] = $item['id']; 
                        }
                    }
                    $ids = array_unique($ids, SORT_REGULAR);
                
                    $validProductsCount = AttributeProduct::whereIn('id', $ids)->count();
                    if ($validProductsCount !== count($ids)) {
                        return $fail($attribute . ' contains invalid product IDs.');
                    }
                },
                
            ],

            'orderDetails.*' => [
                'required',
                'array',
                'min:1',
                function ($attribute, $value, $fail) {
                    
                    $productIds = array_keys($value);
                    $products = AttributeProduct::whereIn('id', $productIds)->get()->keyBy('id');

                    foreach ($value as $productId => $quantity) {
                        $quantity = explode(" ", $quantity)[0]; 

                        
                        if (!isset($products[$productId])) {
                            return $fail($attribute . ' product not found.');
                        }

                        $attributeProduct = $products[$productId];

                        if (!empty($attributeProduct->available_stock)) {
                            if (($attributeProduct->available_stock - $quantity) < 0) {
                                return $fail($attribute . ' quantity (' . $quantity . ') exceeded the available stock (' . $attributeProduct->available_stock . ')');
                            }
                        }
                    }
                },
            ],
        ];

        return $rules;
    }
}
