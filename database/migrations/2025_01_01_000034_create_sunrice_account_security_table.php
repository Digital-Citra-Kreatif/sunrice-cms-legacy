<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-account security state set by administrators: a lock, and when
     * the account was last signed out everywhere (sessions started before
     * then end).
     */
    public function up(): void
    {
        Schema::create('sunrice_account_security', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->timestamp('locked_at')->nullable();
            $table->string('locked_by')->nullable();
            $table->string('locked_reason')->nullable();
            $table->timestamp('signed_out_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sunrice_account_security');
    }
};
