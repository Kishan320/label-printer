<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\LabelPdf\LabelBatchStore;
use App\Services\LabelPdf\LabelPdfProcessor;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LabelPdfProcessor::class, static function (): LabelPdfProcessor {
            return new LabelPdfProcessor(
                ghostscriptEnabled: (bool) config('label_cropper.ghostscript_enabled'),
                ghostscriptBinary: (string) config('label_cropper.ghostscript_binary'),
                pdfinfoBinary: (string) config('label_cropper.pdfinfo_binary'),
                processTimeoutSeconds: (int) config('label_cropper.process_timeout_seconds'),
                mergeGroupSize: (int) config('label_cropper.merge_group_size'),
            );
        });

        $this->app->singleton(LabelBatchStore::class, static function (): LabelBatchStore {
            return new LabelBatchStore(
                disk: (string) config('label_cropper.disk'),
                basePath: (string) config('label_cropper.base_path'),
                maxFileSizeBytes: (int) config('label_cropper.max_file_size_bytes'),
                ttlMinutes: (int) config('label_cropper.ttl_minutes'),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
