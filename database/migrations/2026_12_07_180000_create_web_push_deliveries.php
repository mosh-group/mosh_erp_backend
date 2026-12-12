<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('web_push_deliveries', function (Blueprint $table) {
            $table->string('subscription_id', 26);
            $table->char('event_hash', 64);
            $table->unsignedTinyInteger('attempts');
            $table->timestamp('next_attempt_at')->index();
            $table->timestamp('delivered_at')->nullable();
            $table->primary(['subscription_id', 'event_hash']);
            $table->foreign('subscription_id')->references('id')->on('web_push_subscriptions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_deliveries');
    }
};
