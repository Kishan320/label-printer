<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | Private disk and directory prefix used for temporary uploaded PDFs,
    | intermediate chunks, and merged shipping label PDFs.
    |
    */
    'disk' => env('LABEL_CROPPER_DISK', 'local'),
    'base_path' => 'label-cropper/batches',

    /*
    |--------------------------------------------------------------------------
    | Upload & Batch Limits
    |--------------------------------------------------------------------------
    |
    | Individual files exceeding the server's PHP upload_max_filesize /
    | post_max_size limits are uploaded in chunks automatically by the UI.
    |
    */
    'max_file_size_bytes' => (int) env('LABEL_CROPPER_MAX_FILE_SIZE_BYTES', 50 * 1024 * 1024),
    'preferred_chunk_bytes' => (int) env('LABEL_CROPPER_CHUNK_BYTES', 1024 * 1024),
    'max_chunks_per_file' => (int) env('LABEL_CROPPER_MAX_CHUNKS', 200),
    'merge_group_size' => (int) env('LABEL_CROPPER_MERGE_GROUP_SIZE', 200),

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Minutes to keep batch directories before scheduled cleanup removes them.
    | Source PDFs are deleted immediately after a successful merge.
    |
    */
    'ttl_minutes' => (int) env('LABEL_CROPPER_TTL_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Compressed PDF (1.5+) Normalization Fallback
    |--------------------------------------------------------------------------
    |
    | The free FPDI parser cannot read PDF 1.5+ compressed cross-reference or
    | object streams. When enabled, Ghostscript is invoked ONLY on files that
    | fail with CrossReferenceException::COMPRESSED_XREF, rewriting page 1 as
    | lossless vector PDF 1.4 without rasterizing or downsampling images.
    |
    */
    'ghostscript_enabled' => (bool) env('LABEL_CROPPER_GS_ENABLED', true),
    'ghostscript_binary' => env('LABEL_CROPPER_GS_BINARY', 'gs'),
    'pdfinfo_binary' => env('LABEL_CROPPER_PDFINFO_BINARY', 'pdfinfo'),
    'process_timeout_seconds' => (int) env('LABEL_CROPPER_PROCESS_TIMEOUT', 30),
];
