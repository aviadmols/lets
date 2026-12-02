<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Alerts to the STORE OWNER (not the customer): a short email to addresses the merchant
 * types, on every new subscriber and/or every successful recurring payment
 * (App\Listeners\SendOwnerChargeAlert).
 *
 * OFF by default (no recipients, both switches false), so an upgrade changes nothing for
 * any shop. owner_alert_locale is the admin language of whoever saved the setting — the
 * owner reads these, not the customers, so the customer email language does not apply.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_settings', function (Blueprint $table): void {
            $table->json('owner_alert_emails')->nullable();
            $table->boolean('owner_alert_new_subscriber')->default(false);
            $table->boolean('owner_alert_renewal')->default(false);
            $table->string('owner_alert_locale', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_settings', function (Blueprint $table): void {
            $table->dropColumn(['owner_alert_emails', 'owner_alert_new_subscriber', 'owner_alert_renewal', 'owner_alert_locale']);
        });
    }
};
