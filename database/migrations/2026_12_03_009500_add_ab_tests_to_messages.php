<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A/B tests: the variants and the rules of the test live with the message; each send remembers
 * which variant it carried.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->json('ab_test')->nullable();
        });

        Schema::table('message_sends', function (Blueprint $table): void {
            $table->string('variant', 1)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('message_sends', function (Blueprint $table): void {
            $table->dropColumn('variant');
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->dropColumn('ab_test');
        });
    }
};
