<?php

namespace Ingenius\Influencers\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InfluencerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'alias' => $this->alias,
            'social_network' => $this->social_network,
            'email' => $this->email,
            'status' => $this->status,
            'codes' => InfluencerCodeResource::collection($this->whenLoaded('codes')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
