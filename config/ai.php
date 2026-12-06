<?php

/*
|--------------------------------------------------------------------------
| AI usage pricing
|--------------------------------------------------------------------------
|
| USD per one million tokens, used only to estimate the cost of each AI run
| shown to the operator and merchant. Check them against the provider's
| pricing page (https://developers.openai.com/api/docs/pricing) when you
| change models; a model missing here is recorded without a cost.
|
*/

return [
    'prices' => [
        'gpt-4.1' => ['input' => 2.00, 'output' => 8.00],
        'gpt-4.1-mini' => ['input' => 0.40, 'output' => 1.60],
        'gpt-4.1-nano' => ['input' => 0.10, 'output' => 0.40],
    ],
];
