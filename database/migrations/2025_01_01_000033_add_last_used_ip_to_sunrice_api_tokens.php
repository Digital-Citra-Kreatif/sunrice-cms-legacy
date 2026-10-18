<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The IP a token was last used from, so use from a new one shows up in
     * the security events.
     */
    public function up(): void
    {
        Schema::table('sunrice_api_tokens', function (Blueprint $table): void {
            $table->string('last_used_ip', 45)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sunrice_api_tokens', function (Blueprint $table): void {
            $table->dropColumn('last_used_ip');
        });
    }
};
