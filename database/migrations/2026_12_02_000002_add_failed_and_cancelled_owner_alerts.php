<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Two more alerts to the store owner (App\Domain\Mail\OwnerAlertSender): a charge that
 * failed, and a subscription that was cancelled. OFF by default, so an upgrade changes
 * nothing for any shop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_settings', function (Blueprint $table): void {
            $table->boolean('owner_alert_failed')->default(false);
            $table->boolean('owner_alert_cancelled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('mail_settings', function (Blueprint $table): void {
            $table->dropColumn(['owner_alert_failed', 'owner_alert_cancelled']);
        });
    }
};
