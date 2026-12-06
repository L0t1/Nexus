<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;

class AiRun extends Model
{
    use BelongsToMerchant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'merchant_id', 'conversation_id', 'message_id', 'purpose', 'provider', 'model', 'prompt_version',
        'status', 'input_tokens', 'output_tokens', 'cost_usd', 'latency_ms', 'error',
    ];

    protected $casts = [
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'cost_usd' => 'decimal:6',
        'latency_ms' => 'integer',
    ];
}
