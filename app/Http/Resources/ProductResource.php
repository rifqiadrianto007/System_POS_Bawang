<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'jenis' => $this->jenis,
            'price_retail' => $this->price_retail,
            'price_5kg' => $this->price_5kg,
            'is_active' => $this->is_active,
        ];

        if (array_key_exists('stock_kg', $this->resource->getAttributes())) {
            $data['stock_kg'] = $this->stock_kg;
        }

        if ($request->user()?->role === 'owner' && array_key_exists('stock_kg', $this->resource->getAttributes())) {
            $data['stock_value'] = $this->stock_value;
            $data['shortfall_kg'] = $this->shortfall_kg;
        }

        return $data;
    }
}
