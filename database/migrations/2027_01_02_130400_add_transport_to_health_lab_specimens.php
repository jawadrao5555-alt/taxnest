<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('health_lab_specimens', function (Blueprint $table) {
            $table->string('transport_destination', 120)->nullable();
            $table->timestamp('transport_sent_at')->nullable();
            $table->unsignedBigInteger('transport_sent_by')->nullable();
            $table->timestamp('transport_received_at')->nullable();
            $table->unsignedBigInteger('transport_received_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('health_lab_specimens', function (Blueprint $table) {
            $table->dropColumn(['transport_destination', 'transport_sent_at', 'transport_sent_by',
                'transport_received_at', 'transport_received_by']);
        });
    }
};
