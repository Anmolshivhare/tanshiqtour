<?php

return [
    'expiry_minutes' => (int) env('AUTH_OTP_EXPIRY_MINUTES', 5),
    'resend_cooldown' => (int) env('AUTH_OTP_RESEND_COOLDOWN_SECONDS', 60),
];
