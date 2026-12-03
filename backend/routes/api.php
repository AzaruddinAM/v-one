<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankingController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\DocumentEmailController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\JournalController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\RecurringProfileController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RetainerController;
use App\Http\Controllers\Api\TaxController;
use App\Http\Controllers\Api\UserController;
use App\Http\Middleware\EnsureSubscription;
use App\Http\Middleware\EnsureSuperAdmin;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ['status' => 'ok', 'app' => config('app.name')]);

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('/login-options', [AuthController::class, 'loginOptions']);
    Route::post('/email/code', [AuthController::class, 'requestEmailCode'])->middleware('throttle:email-code');
    Route::post('/email/verify', [AuthController::class, 'verifyEmailCode'])->middleware('throttle:email-verify');
});

// Payment gateway notifications (signed by the gateway, no login).
Route::post('/webhooks/payments/{gateway}', [SubscriptionController::class, 'webhook'])->middleware('throttle:60,1');

// EnsureSubscription makes an expired / suspended organization read only.
Route::middleware(['auth:sanctum', 'active', 'throttle:api', EnsureSubscription::class])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
    Route::put('/auth/password', [AuthController::class, 'changePassword']);

    Route::get('/subscription', [SubscriptionController::class, 'show']);
    Route::post('/subscription/checkout', [SubscriptionController::class, 'checkout'])->middleware(['role:admin', 'throttle:10,1']);
    Route::post('/subscription/verify', [SubscriptionController::class, 'verify'])->middleware('role:admin');

    // Super admin (whoever runs v-one): every client organization and its subscription.
    Route::middleware(EnsureSuperAdmin::class)->prefix('platform')->controller(PlatformController::class)->group(function () {
        Route::get('organizations', 'organizations');
        Route::get('organizations/{id}', 'organization');
        Route::post('organizations/{id}/extend', 'extend');
        Route::post('organizations/{id}/status', 'status');
        Route::get('plans', 'plans');
        Route::post('plans', 'storePlan');
        Route::put('plans/{plan}', 'updatePlan');
        Route::delete('plans/{plan}', 'destroyPlan');
        Route::get('settings', 'settings');
        Route::put('settings', 'updateSettings');
    });

    Route::get('/lookups', LookupController::class);

    Route::get('/organization', [OrganizationController::class, 'show']);
    Route::put('/organization', [OrganizationController::class, 'update'])->middleware('role:admin');
    Route::put('/organization/lock-date', [OrganizationController::class, 'lockDate'])->middleware('role:admin');
    Route::put('/organization/preferences', [OrganizationController::class, 'preferences'])->middleware('role:admin');
    Route::get('/organization/mail', [OrganizationController::class, 'mail']); // templates + ready flag for the compose window
    Route::put('/organization/mail', [OrganizationController::class, 'updateMail'])->middleware('role:admin');
    Route::post('/organization/mail/test', [OrganizationController::class, 'testMail'])->middleware(['role:admin', 'throttle:mail']);

    Route::middleware('role:admin')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{id}', [UserController::class, 'update']);
        Route::delete('/users/{id}', [UserController::class, 'destroy']);
    });

    $canDelete = 'role:admin,accountant';

    Route::apiResource('taxes', TaxController::class)->middlewareFor(['store', 'update', 'destroy'], $canDelete);
    Route::apiResource('accounts', AccountController::class)->middlewareFor(['store', 'update', 'destroy'], $canDelete);

    Route::get('contacts/{contact}/statement', [ContactController::class, 'statement']);
    Route::apiResource('contacts', ContactController::class)->middlewareFor('destroy', $canDelete);

    Route::get('items/categories', [ItemController::class, 'categories']);
    Route::get('items/lookup', [ItemController::class, 'lookup']);
    Route::post('items/{item}/adjust-stock', [ItemController::class, 'adjustStock']);
    Route::get('items/{item}/movements', [ItemController::class, 'movements']);
    Route::apiResource('items', ItemController::class)->middlewareFor('destroy', $canDelete);

    Route::get('documents/next-number', [DocumentController::class, 'nextNumber']);
    Route::get('documents/overdue', [DocumentController::class, 'overdue']);
    Route::post('documents/{document}/reminded', [DocumentController::class, 'reminded']);
    Route::get('documents/{document}/emails', [DocumentEmailController::class, 'index']);
    Route::post('documents/{document}/email', [DocumentEmailController::class, 'send'])->middleware('throttle:mail');

    Route::post('recurring-profiles/run', [RecurringProfileController::class, 'run']);
    Route::post('recurring-profiles/{recurring_profile}/status', [RecurringProfileController::class, 'status']);
    Route::apiResource('recurring-profiles', RecurringProfileController::class)->middlewareFor('destroy', $canDelete);
    Route::get('documents/{document}/retainer', [RetainerController::class, 'show']);
    Route::post('documents/{document}/apply-retainer', [RetainerController::class, 'apply']);
    Route::post('documents/{document}/status', [DocumentController::class, 'status']);
    Route::post('documents/{document}/convert', [DocumentController::class, 'convert']);
    Route::apiResource('documents', DocumentController::class)->middlewareFor('destroy', $canDelete);

    Route::apiResource('payments', PaymentController::class)->except('update')->middlewareFor('destroy', $canDelete);
    Route::apiResource('expenses', ExpenseController::class)->middlewareFor('destroy', $canDelete);
    Route::apiResource('journals', JournalController::class)->middleware($canDelete);

    Route::prefix('banking')->controller(BankingController::class)->group(function () use ($canDelete) {
        Route::get('accounts', 'index');
        Route::get('accounts/{account}/transactions', 'transactions');
        Route::get('accounts/{account}/reconciliations', 'reconciliations');
        Route::post('accounts/{account}/reconcile', 'reconcile')->middleware($canDelete);
        Route::delete('reconciliations/{reconciliation}', 'undo')->middleware($canDelete);
    });

    Route::prefix('ai')->controller(AiController::class)->group(function () {
        Route::get('status', 'status');
        Route::post('scan-bill', 'scanBill')->middleware('throttle:ai');
        Route::post('import-bill', 'importBill');
        Route::post('chat', 'chat')->middleware('throttle:ai');
        Route::post('parse-lines', 'parseLines')->middleware('throttle:ai');
    });

    Route::prefix('reports')->controller(ReportController::class)->group(function () {
        Route::get('dashboard', 'dashboard');
        Route::get('profit-loss', 'profitLoss');
        Route::get('balance-sheet', 'balanceSheet');
        Route::get('receivables', 'receivables');
        Route::get('payables', 'payables');
        Route::get('sales-by-customer', 'salesByCustomer');
        Route::get('sales-by-item', 'salesByItem');
        Route::get('tax-summary', 'taxSummary');
        Route::get('vat-return', 'vatReturn');
        Route::get('inventory', 'inventory');
        Route::get('trial-balance', 'trialBalance');
        Route::get('general-ledger', 'generalLedger');
        Route::get('day-book', 'dayBook');
        Route::get('customer-balances', 'customerBalances');
        Route::get('vendor-balances', 'vendorBalances');
    });
});
