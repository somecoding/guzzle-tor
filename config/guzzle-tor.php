<?php

return [
    'proxy' => env('GUZZLE_TOR_PROXY', '127.0.0.1:9050'),
    'tor_control' => env('GUZZLE_TOR_CONTROL', '127.0.0.1:9051'),
    'client' => []
];