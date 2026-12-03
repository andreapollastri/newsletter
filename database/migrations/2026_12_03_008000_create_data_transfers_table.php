<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imports of subscribers: the file, how its columns are read, what a trial run found, how far the
 * real run has got. A subscriber remembers the import that created them, so an import can be undone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_transfers', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 20)->default('uploaded');
            $table->string('original_name');
            $table->string('path');
            $table->string('file_hash', 64)->index();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->json('columns')->nullable();
            $table->json('options')->nullable();
            $table->json('report')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::table('subscribers', function (Blueprint $table): void {
            $table->foreignId('data_transfer_id')->nullable()->constrained('data_transfers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('subscribers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('data_transfer_id');
        });

        Schema::dropIfExists('data_transfers');
    }
};
