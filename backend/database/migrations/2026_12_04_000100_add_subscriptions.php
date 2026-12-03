<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Selling v-one as a subscription: plans, a subscription on each organization,
 * a payment / extension log, global platform settings and a super-admin flag.
 *
 * Existing organizations become "active" with no end date, so nobody already
 * using the app is interrupted. A super admin can set an end date later.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('plans')) {
            Schema::create('plans', function (Blueprint $table) {
                $table->id();
                $table->string('code', 40)->unique();
                $table->string('name', 80);
                $table->string('description', 300)->nullable();
                $table->decimal('price', 12, 2)->default(0);
                $table->string('currency', 10)->default('INR');
                $table->unsignedSmallInteger('interval_months')->default(12);
                $table->unsignedSmallInteger('max_users')->nullable(); // null = unlimited
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
            });

            $now = now();
            DB::table('plans')->insert([
                ['code' => 'standard-monthly-inr', 'name' => 'Standard (monthly)', 'description' => 'All features, up to 5 users.', 'price' => 499, 'currency' => 'INR', 'interval_months' => 1, 'max_users' => 5, 'is_active' => true, 'sort' => 1, 'created_at' => $now, 'updated_at' => $now],
                ['code' => 'standard-yearly-inr', 'name' => 'Standard (yearly)', 'description' => 'All features, up to 5 users. Two months free.', 'price' => 4990, 'currency' => 'INR', 'interval_months' => 12, 'max_users' => 5, 'is_active' => true, 'sort' => 2, 'created_at' => $now, 'updated_at' => $now],
                ['code' => 'standard-yearly-aed', 'name' => 'Standard (yearly, UAE)', 'description' => 'All features, up to 5 users.', 'price' => 250, 'currency' => 'AED', 'interval_months' => 12, 'max_users' => 5, 'is_active' => true, 'sort' => 3, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        if (! Schema::hasColumn('organizations', 'subscription_status')) {
            Schema::table('organizations', function (Blueprint $table) {
                $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
                // trial | active | suspended. "Expired" is worked out from subscription_ends_at.
                $table->string('subscription_status', 20)->default('active');
                $table->timestamp('subscription_ends_at')->nullable(); // null = no end date
                $table->string('subscription_note', 300)->nullable(); // super admin's private note
            });
        }

        if (! Schema::hasTable('subscription_payments')) {
            Schema::create('subscription_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
                $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
                $table->string('source', 20); // manual | online
                $table->string('gateway', 30)->nullable(); // razorpay, …
                $table->string('gateway_order_id', 100)->nullable()->index();
                $table->string('gateway_payment_id', 100)->nullable();
                $table->string('status', 20)->default('created'); // created | paid | failed
                $table->decimal('amount', 12, 2)->default(0);
                $table->string('currency', 10)->nullable();
                $table->unsignedSmallInteger('months')->nullable();
                $table->timestamp('period_start')->nullable();
                $table->timestamp('period_end')->nullable();
                $table->string('reference', 120)->nullable(); // cheque / UPI ref for manual payments
                $table->string('note', 300)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('platform_settings')) {
            Schema::create('platform_settings', function (Blueprint $table) {
                $table->string('key', 60)->primary();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('users', 'is_super_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_super_admin')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('is_super_admin'));
        Schema::dropIfExists('platform_settings');
        Schema::dropIfExists('subscription_payments');
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn(['subscription_status', 'subscription_ends_at', 'subscription_note']);
        });
        Schema::dropIfExists('plans');
    }
};
