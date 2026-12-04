<?php

return [
    // Keep this set while custom names can reach the private origin, including during a receipts pause.
    'enabled' => env('TAXNEST_CONNECT_PRIVATE_RECEIPT_INGRESS', false) === true,
];
