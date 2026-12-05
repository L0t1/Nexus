<?php

/*
| Laravel's global CORS handling is switched off: no endpoint of this app is
| meant to be called by arbitrary browser origins. The website-chat widget
| API answers CORS itself, per channel, for the origins each merchant allows
| (App\Http\Middleware\WidgetCors).
*/

return [
    'paths' => [],
    'allowed_methods' => ['*'],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
