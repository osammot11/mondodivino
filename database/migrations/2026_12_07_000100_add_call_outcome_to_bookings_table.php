<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->string('outcome', 32)->nullable()->after('status');
            $table->decimal('offer_value', 10, 2)->nullable()->after('outcome');
            $table->decimal('purchase_value', 10, 2)->nullable()->after('offer_value');
            $table->string('currency', 3)->nullable()->after('purchase_value');
            $table->string('order_reference', 120)->nullable()->after('currency');
            $table->timestamp('offer_made_at')->nullable()->after('order_reference');
            $table->timestamp('purchased_at')->nullable()->after('offer_made_at');
            $table->timestamp('outcome_recorded_at')->nullable()->after('purchased_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropColumn([
                'outcome', 'offer_value', 'purchase_value', 'currency', 'order_reference',
                'offer_made_at', 'purchased_at', 'outcome_recorded_at',
            ]);
        });
    }
};
