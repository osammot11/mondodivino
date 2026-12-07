<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hvco_leads', function (Blueprint $table): void {
            $table->timestamp('phone_contact_consented_at')->nullable()->after('phone');
            $table->text('phone_contact_consent_text')->nullable()->after('phone_contact_consented_at');
        });
    }

    public function down(): void
    {
        Schema::table('hvco_leads', function (Blueprint $table): void {
            $table->dropColumn(['phone_contact_consented_at', 'phone_contact_consent_text']);
        });
    }
};
