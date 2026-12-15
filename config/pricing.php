<?php

return [
    // A blank endpoint selects the Appendix A2 fixture in local and testing environments only.
    'endpoint' => env('PRICING_ENDPOINT'),
    'connect_timeout' => (int) env('PRICING_CONNECT_TIMEOUT', 1),
    'timeout' => (int) env('PRICING_TIMEOUT', 2),
];
