<?php

return [
    // Explicit isolated pilot only. Production remains disabled until M9.
    'pilot' => env('BYL_MAIL_CENTER_PILOT', false),
    'endpoint' => env('BYL_MAIL_CENTER_ENDPOINT', ''),
    'signing_key' => env('BYL_MAIL_CENTER_SIGNING_KEY', ''),
];
