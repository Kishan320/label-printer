<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('label_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('output_filename');
            $table->string('output_path', 500);
            $table->unsignedBigInteger('output_size_bytes');
            $table->unsignedInteger('total_labels');
            $table->unsignedInteger('pages_removed')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('label_batch_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('label_batch_id')->constrained('label_batches')->cascadeOnDelete();
            $table->string('original_name');
            $table->unsignedInteger('position');
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('page_count')->nullable();
            $table->decimal('label_width_pt', 8, 2);
            $table->decimal('label_height_pt', 8, 2);
            $table->char('orientation', 1);
            $table->boolean('normalized')->default(false);
            $table->timestamps();

            $table->index(['label_batch_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('label_batch_files');
        Schema::dropIfExists('label_batches');
    }
};
