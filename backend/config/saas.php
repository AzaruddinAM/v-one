<?php

return [
    /*
     | Phone numbers (comma separated, any format) that are always super admins,
     | in addition to users flagged with `php artisan saas:super-admin <phone>`.
     */
    'super_admin_phones' => array_filter(array_map('trim', explode(',', (string) env('SUPER_ADMIN_PHONES', '')))),
    'super_admin_emails' => array_filter(array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) env('SUPER_ADMIN_EMAILS', '')))),

    /*
     | Payment gateways. Add a class implementing App\Services\Billing\PaymentGateway
     | here (e.g. Stripe or Telr for UAE) and pick it in Super admin → Settings.
     */
    'gateways' => [
        'razorpay' => App\Services\Billing\RazorpayGateway::class,
    ],

    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],

    // Defaults for platform settings until a super admin saves them.
    'defaults' => [
        'online_payments' => false,
        'gateway' => 'razorpay',
        'trial_days' => 14,
        'grace_days' => 7,
        'support_contact' => '',
    ],
];
