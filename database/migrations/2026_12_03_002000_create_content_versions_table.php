<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Version history of templates and of messages while they are drafts.
 *
 * Existing content gets a version 1, so nothing written before 3.0 starts without history: every
 * template, and every message that is still a draft (sent messages are their own record).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('subject_type', 16);
            $table->string('subject_id', 36);
            $table->unsignedInteger('number');
            $table->string('name', 120)->nullable();
            $table->json('snapshot');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_label')->nullable();
            $table->boolean('is_sent')->default(false);
            $table->unsignedInteger('restored_from')->nullable();
            $table->timestamps();

            $table->unique(['subject_type', 'subject_id', 'number']);
        });

        $now = now();

        DB::table('templates')->orderBy('id')->chunk(200, function ($templates) use ($now): void {
            DB::table('content_versions')->insert($templates->map(fn (object $template): array => [
                'subject_type' => 'template',
                'subject_id' => $template->id,
                'number' => 1,
                'snapshot' => json_encode(['name' => $template->name, 'html_content' => $template->html_content]),
                'created_at' => $template->updated_at ?? $now,
                'updated_at' => $template->updated_at ?? $now,
            ])->all());
        });

        DB::table('messages')->where('status', 'draft')->orderBy('id')->chunk(200, function ($messages) use ($now): void {
            $ids = $messages->pluck('id')->all();
            $included = DB::table('message_tag')->whereIn('message_id', $ids)->get()->groupBy('message_id');
            $excluded = DB::table('message_excluded_tag')->whereIn('message_id', $ids)->get()->groupBy('message_id');

            DB::table('content_versions')->insert($messages->map(fn (object $message): array => [
                'subject_type' => 'message',
                'subject_id' => $message->id,
                'number' => 1,
                'snapshot' => json_encode([
                    'subject' => $message->subject,
                    'html_content' => $message->html_content,
                    'template_id' => $message->template_id,
                    'tag_ids' => ($included[$message->id] ?? collect())->pluck('tag_id')->sort()->values()->all(),
                    'excluded_tag_ids' => ($excluded[$message->id] ?? collect())->pluck('tag_id')->sort()->values()->all(),
                ]),
                'created_at' => $message->updated_at ?? $now,
                'updated_at' => $message->updated_at ?? $now,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_versions');
    }
};
