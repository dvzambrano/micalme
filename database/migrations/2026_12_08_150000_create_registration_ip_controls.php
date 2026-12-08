<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_ip_blocks', function (Blueprint $table) {
            $table->string('ip', 45)->primary();
            $table->timestamp('expires_at')->nullable()->index();
            $table->unsignedInteger('offenses')->default(0);
            $table->boolean('permanent')->default(false);
        });

        Schema::create('portal_registration_events', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('ip', 45);
            $table->timestamp('created_at')->index();
            $table->index(['ip', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_registration_events');
        Schema::dropIfExists('registration_ip_blocks');
    }
};
