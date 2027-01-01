<?php

return [
    'max_body_bytes' => 8192,
    'max_message_chars' => 4000,
    'user_page_size' => 20,
    'admin_page_size' => 25,
    'message_page_size' => 50,
    'retention_days' => max(30, min(3650, (int) env('SUPPORT_TICKET_RETENTION_DAYS', 180))),
    'create_limit_per_minute' => max(1, (int) env('SUPPORT_TICKET_CREATE_LIMIT', 3)),
    'reply_limit_per_minute' => max(1, (int) env('SUPPORT_TICKET_REPLY_LIMIT', 15)),
];
