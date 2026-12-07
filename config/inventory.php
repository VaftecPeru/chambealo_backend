<?php

return [
    'reservation_ttl_minutes' => max(1, (int) env('ORDER_RESERVATION_TTL_MINUTES', 30)),
    'expiration_batch_size' => max(1, (int) env('ORDER_EXPIRATION_BATCH_SIZE', 100)),
    'uncertain_payment_grace_minutes' => max(1, (int) env('ORDER_UNCERTAIN_PAYMENT_GRACE_MINUTES', 60)),
];
