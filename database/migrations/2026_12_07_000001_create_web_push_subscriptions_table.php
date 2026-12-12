<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_push_subscriptions', function (Blueprint $table) {
            $table->string('id', 26)->primary();
            $table->string('user_id', 190)->index();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->char('session_hash', 64)->unique();
            $table->unsignedInteger('auth_version');
            $table->char('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->text('public_key');
            $table->text('auth_token');
            $table->string('language', 2);
            $table->boolean('sound');
            $table->timestamp('bound_at');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_subscriptions');
    }
};
