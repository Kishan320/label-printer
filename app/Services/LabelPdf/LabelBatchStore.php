<?php

declare(strict_types=1);

namespace App\Services\LabelPdf;

use App\Exceptions\PdfProcessingException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;

final class LabelBatchStore
{
    public function __construct(
        private readonly string $disk,
        private readonly string $basePath,
        private readonly int $maxFileSizeBytes,
        private readonly int $ttlMinutes,
    ) {}

    public function createBatch(string $ownerHash): string
    {
        $batchId = (string) Str::uuid();
        $batchDir = $this->batchAbsolutePath($batchId);

        if (! mkdir($batchDir, 0755, true) && ! is_dir($batchDir)) {
            throw new PdfProcessingException('Unable to initialize batch storage.', 500);
        }

        $manifest = [
            'batch_id' => $batchId,
            'owner_hash' => $ownerHash,
            'created_at' => now()->toIso8601String(),
            'files' => [],
            'output' => null,
        ];

        $this->withLockedManifest($batchId, static function () use ($manifest): array {
            return $manifest;
        }, initialize: true);

        return $batchId;
    }

    /**
     * Store a single uploaded PDF or assemble chunks into a single file.
     * Returns null when more chunks are still expected; otherwise returns the
     * completed file metadata and absolute path for validation.
     *
     * @return array{file_id: string, absolute_path: string, size_bytes: int, original_name: string}|null
     */
    public function storeUploadOrChunk(
        string $batchId,
        string $ownerHash,
        UploadedFile $uploadedChunk,
        string $originalName,
        ?string $uploadId,
        int $chunkIndex,
        int $totalChunks,
    ): ?array {
        $this->assertBatchAccess($batchId, $ownerHash);

        $chunkSize = $uploadedChunk->getSize();
        if ($chunkSize === false || $chunkSize <= 0) {
            throw new PdfProcessingException('Uploaded file data is empty.', 422);
        }

        $sanitizedName = $this->sanitizeDisplayFilename($originalName);

        if ($totalChunks === 1) {
            if ($chunkSize > $this->maxFileSizeBytes) {
                throw new PdfProcessingException('File exceeds the maximum allowed size.', 422);
            }

            $fileId = (string) Str::uuid();
            $destinationPath = $this->sourceFilePath($batchId, $fileId);
            $this->ensureDirectoryExists(dirname($destinationPath));
            $uploadedChunk->move(dirname($destinationPath), basename($destinationPath));

            return [
                'file_id' => $fileId,
                'absolute_path' => $destinationPath,
                'size_bytes' => $chunkSize,
                'original_name' => $sanitizedName,
            ];
        }

        if ($uploadId === null || ! Str::isUuid($uploadId)) {
            throw new PdfProcessingException('A valid upload_id UUID is required for chunked uploads.', 422);
        }

        if ($chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            throw new PdfProcessingException('Invalid chunk index for this upload.', 422);
        }

        $chunkDir = $this->chunkDirectoryPath($batchId, $uploadId);
        $this->ensureDirectoryExists($chunkDir);

        $chunkPath = $this->chunkFilePath($chunkDir, $chunkIndex);
        $uploadedChunk->move(dirname($chunkPath), basename($chunkPath));

        $currentTotalBytes = $this->sumExistingChunkBytes($chunkDir);
        if ($currentTotalBytes > $this->maxFileSizeBytes) {
            $this->removeDirectory($chunkDir);
            throw new PdfProcessingException('File exceeds the maximum allowed size.', 422);
        }

        if (! $this->allChunksPresent($chunkDir, $totalChunks)) {
            return null;
        }

        $fileId = (string) Str::uuid();
        $destinationPath = $this->sourceFilePath($batchId, $fileId);
        $this->ensureDirectoryExists(dirname($destinationPath));

        try {
            $assembledSize = $this->assembleChunks($chunkDir, $totalChunks, $destinationPath);
        } catch (PdfProcessingException $e) {
            $this->unlinkIfExists($destinationPath);
            $this->removeDirectory($chunkDir);
            throw $e;
        }

        $this->removeDirectory($chunkDir);

        if ($assembledSize <= 0 || $assembledSize > $this->maxFileSizeBytes) {
            $this->unlinkIfExists($destinationPath);
            throw new PdfProcessingException('Assembled PDF size is invalid or exceeds the maximum allowed limit.', 422);
        }

        return [
            'file_id' => $fileId,
            'absolute_path' => $destinationPath,
            'size_bytes' => $assembledSize,
            'original_name' => $sanitizedName,
        ];
    }

    public function normalizedFilePath(string $batchId, string $fileId): string
    {
        $this->assertUuid($batchId, 'batch ID');
        $this->assertUuid($fileId, 'file ID');

        return $this->batchAbsolutePath($batchId).'/normalized/'.$fileId.'.pdf';
    }

    /**
     * @param  array{
     *     file_id: string,
     *     original_name: string,
     *     position: int,
     *     size_bytes: int,
     *     page_count: int|null,
     *     label_width_pt: float,
     *     label_height_pt: float,
     *     orientation: 'P'|'L',
     *     normalized: bool,
     *     effective_path: string,
     *     raw_path: string
     * }  $entry
     */
    public function recordReadyFile(string $batchId, string $ownerHash, array $entry): void
    {
        $this->withLockedManifest($batchId, function (array $manifest) use ($ownerHash, $entry): array {
            $this->verifyOwner($manifest, $ownerHash);

            $manifest['files'][$entry['file_id']] = [
                'file_id' => $entry['file_id'],
                'original_name' => $entry['original_name'],
                'position' => $entry['position'],
                'size_bytes' => $entry['size_bytes'],
                'page_count' => $entry['page_count'],
                'label_width_pt' => $entry['label_width_pt'],
                'label_height_pt' => $entry['label_height_pt'],
                'orientation' => $entry['orientation'],
                'normalized' => $entry['normalized'],
                'effective_path' => $entry['effective_path'],
                'raw_path' => $entry['raw_path'],
            ];

            return $manifest;
        });
    }

    /**
     * Resolve ordered source paths for merging and compute total removed pages.
     *
     * @param  list<string>  $orderedFileIds
     * @return array{
     *     paths: list<string>,
     *     pages_removed: int|null,
     *     output_path: string,
     *     output_relative_path: string,
     *     output_filename: string,
     *     files_metadata: list<array{
     *         original_name: string,
     *         position: int,
     *         size_bytes: int,
     *         page_count: int|null,
     *         label_width_pt: float,
     *         label_height_pt: float,
     *         orientation: 'P'|'L',
     *         normalized: bool
     *     }>
     * }
     */
    public function resolveMergeInputs(string $batchId, string $ownerHash, array $orderedFileIds): array
    {
        $manifest = $this->assertBatchAccess($batchId, $ownerHash);

        if ($orderedFileIds === []) {
            throw new PdfProcessingException('Select at least one valid PDF file to merge.', 422);
        }

        $uniqueIds = array_unique($orderedFileIds);
        if (count($uniqueIds) !== count($orderedFileIds)) {
            throw new PdfProcessingException('Duplicate file references detected in merge request.', 422);
        }

        $paths = [];
        $filesMetadata = [];
        $pagesRemoved = 0;
        $hasUnknownPageCount = false;
        $singleOriginalName = null;

        foreach ($orderedFileIds as $orderIndex => $fileId) {
            if (! isset($manifest['files'][$fileId])) {
                throw new PdfProcessingException('One or more uploaded PDF files are no longer available in this batch.', 422);
            }

            $file = $manifest['files'][$fileId];
            $paths[] = $file['effective_path'];
            $singleOriginalName = $file['original_name'];

            $filesMetadata[] = [
                'original_name' => (string) $file['original_name'],
                'position' => $orderIndex,
                'size_bytes' => (int) $file['size_bytes'],
                'page_count' => $file['page_count'] === null ? null : (int) $file['page_count'],
                'label_width_pt' => (float) $file['label_width_pt'],
                'label_height_pt' => (float) $file['label_height_pt'],
                'orientation' => $file['orientation'] === 'L' ? 'L' : 'P',
                'normalized' => (bool) $file['normalized'],
            ];

            if ($file['page_count'] === null) {
                $hasUnknownPageCount = true;
            } else {
                $pagesRemoved += max(0, $file['page_count'] - 1);
            }
        }

        $outputFilename = count($orderedFileIds) === 1 && $singleOriginalName !== null
            ? $this->buildSingleOutputFilename($singleOriginalName)
            : sprintf('amazon-shipping-labels-%s.pdf', now()->format('Ymd-His'));

        return [
            'paths' => $paths,
            'pages_removed' => $hasUnknownPageCount ? null : $pagesRemoved,
            'output_path' => $this->mergedOutputPath($batchId),
            'output_relative_path' => $this->relativeOutputPath($batchId),
            'output_filename' => $outputFilename,
            'files_metadata' => $filesMetadata,
        ];
    }

    /**
     * Save merged output metadata and immediately delete temporary source PDFs.
     */
    public function finalizeMerge(
        string $batchId,
        string $ownerHash,
        string $outputPath,
        string $outputFilename,
        int $outputSizeBytes,
        int $totalLabels,
        ?int $pagesRemoved,
    ): void {
        $this->withLockedManifest($batchId, function (array $manifest) use (
            $batchId,
            $ownerHash,
            $outputPath,
            $outputFilename,
            $outputSizeBytes,
            $totalLabels,
            $pagesRemoved,
        ): array {
            $this->verifyOwner($manifest, $ownerHash);

            foreach ($manifest['files'] as $file) {
                $this->unlinkIfExists($file['raw_path']);
                if ($file['effective_path'] !== $file['raw_path']) {
                    $this->unlinkIfExists($file['effective_path']);
                }
            }

            $this->removeDirectory($this->batchAbsolutePath($batchId).'/sources');
            $this->removeDirectory($this->batchAbsolutePath($batchId).'/normalized');
            $this->removeDirectory($this->batchAbsolutePath($batchId).'/chunks');

            $manifest['files'] = [];
            $manifest['output'] = [
                'path' => $outputPath,
                'filename' => $outputFilename,
                'size_bytes' => $outputSizeBytes,
                'total_labels' => $totalLabels,
                'pages_removed' => $pagesRemoved,
                'generated_at' => now()->toIso8601String(),
            ];

            return $manifest;
        });
    }

    /**
     * @return array{path: string, filename: string, size_bytes: int, total_labels: int, pages_removed: int|null}
     */
    public function getOutputForDownload(string $batchId, string $ownerHash): array
    {
        $manifest = $this->assertBatchAccess($batchId, $ownerHash);

        $output = $manifest['output'];
        if ($output === null || ! is_file($output['path'])) {
            throw new PdfProcessingException('The merged PDF is not available or has expired. Please upload again.', 404);
        }

        return $output;
    }

    public function absolutePathFromRelative(string $relativePath): string
    {
        return Storage::disk($this->disk)->path($relativePath);
    }

    public function deleteBatchDirectoryById(string $batchId): void
    {
        $this->assertUuid($batchId, 'batch ID');
        $this->removeDirectory($this->batchAbsolutePath($batchId));
    }

    public function deleteBatch(string $batchId, string $ownerHash): void
    {
        $this->assertUuid($batchId, 'batch ID');
        $batchDir = $this->batchAbsolutePath($batchId);

        if (! is_dir($batchDir)) {
            return;
        }

        $manifestPath = $this->manifestPath($batchId);
        if (is_file($manifestPath)) {
            $manifest = $this->readManifestFile($manifestPath);
            $this->verifyOwner($manifest, $ownerHash);

            if (($manifest['output'] ?? null) !== null) {
                throw new PdfProcessingException(
                    'This batch has already been saved to history. Delete it from History instead.',
                    409,
                );
            }
        }

        $this->removeDirectory($batchDir);
    }

    public function cleanupTempFiles(string ...$paths): void
    {
        foreach ($paths as $path) {
            $this->unlinkIfExists($path);
        }
    }

    /**
     * @param  (callable(string): bool)|null  $isPersistedHistoryBatch
     */
    public function purgeExpiredBatches(?callable $isPersistedHistoryBatch = null): int
    {
        $root = Storage::disk($this->disk)->path($this->basePath);
        if (! is_dir($root)) {
            return 0;
        }

        $cutoffTimestamp = now()->subMinutes($this->ttlMinutes)->getTimestamp();
        $deletedCount = 0;

        $entries = scandir($root);
        if ($entries === false) {
            return 0;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $dirPath = $root.'/'.$entry;
            if (! is_dir($dirPath)) {
                continue;
            }

            $lastModified = filemtime($dirPath);
            if ($lastModified === false || $lastModified >= $cutoffTimestamp) {
                continue;
            }

            if ($isPersistedHistoryBatch !== null && Str::isUuid($entry) && $isPersistedHistoryBatch($entry)) {
                continue;
            }

            $this->removeDirectory($dirPath);
            $deletedCount++;
        }

        return $deletedCount;
    }

    /**
     * @return array<string, mixed>
     */
    private function assertBatchAccess(string $batchId, string $ownerHash): array
    {
        $this->assertUuid($batchId, 'batch ID');
        $manifestPath = $this->manifestPath($batchId);

        if (! is_file($manifestPath)) {
            throw new PdfProcessingException('Upload session was not found or has expired.', 404);
        }

        $manifest = $this->readManifestFile($manifestPath);
        $this->verifyOwner($manifest, $ownerHash);

        return $manifest;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function verifyOwner(array $manifest, string $ownerHash): void
    {
        if (! isset($manifest['owner_hash']) || ! is_string($manifest['owner_hash'])) {
            throw new PdfProcessingException('Upload session state is invalid.', 403);
        }

        if (! hash_equals($manifest['owner_hash'], $ownerHash)) {
            throw new PdfProcessingException('You do not have access to this upload session.', 403);
        }
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutator
     */
    private function withLockedManifest(string $batchId, callable $mutator, bool $initialize = false): void
    {
        $manifestPath = $this->manifestPath($batchId);
        $lockPath = $manifestPath.'.lock';

        $this->ensureDirectoryExists(dirname($manifestPath));

        $lockHandle = fopen($lockPath, 'c+');
        if ($lockHandle === false) {
            throw new PdfProcessingException('Unable to lock batch state.', 500);
        }

        try {
            if (! flock($lockHandle, LOCK_EX)) {
                throw new PdfProcessingException('Unable to acquire batch state lock.', 500);
            }

            $current = $initialize ? [] : $this->readManifestFile($manifestPath);
            $updated = $mutator($current);

            try {
                $encoded = json_encode($updated, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new PdfProcessingException('Failed to serialize batch state.', 500, $e);
            }

            $tempManifestPath = $manifestPath.'.tmp';
            if (file_put_contents($tempManifestPath, $encoded, LOCK_EX) === false) {
                throw new PdfProcessingException('Failed to persist batch state.', 500);
            }

            if (! rename($tempManifestPath, $manifestPath)) {
                $this->unlinkIfExists($tempManifestPath);
                throw new PdfProcessingException('Failed to commit batch state.', 500);
            }
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifestFile(string $manifestPath): array
    {
        $contents = file_get_contents($manifestPath);
        if ($contents === false) {
            throw new PdfProcessingException('Unable to read upload session state.', 500);
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new PdfProcessingException('Upload session state is corrupted.', 500, $e);
        }

        if (! is_array($decoded)) {
            throw new PdfProcessingException('Upload session state is invalid.', 500);
        }

        return $decoded;
    }

    private function batchAbsolutePath(string $batchId): string
    {
        $this->assertUuid($batchId, 'batch ID');

        return Storage::disk($this->disk)->path($this->basePath.'/'.$batchId);
    }

    private function manifestPath(string $batchId): string
    {
        return $this->batchAbsolutePath($batchId).'/manifest.json';
    }

    private function sourceFilePath(string $batchId, string $fileId): string
    {
        $this->assertUuid($fileId, 'file ID');

        return $this->batchAbsolutePath($batchId).'/sources/'.$fileId.'.pdf';
    }

    private function mergedOutputPath(string $batchId): string
    {
        return $this->batchAbsolutePath($batchId).'/merged.pdf';
    }

    private function relativeOutputPath(string $batchId): string
    {
        $this->assertUuid($batchId, 'batch ID');

        return $this->basePath.'/'.$batchId.'/merged.pdf';
    }

    private function chunkDirectoryPath(string $batchId, string $uploadId): string
    {
        $this->assertUuid($uploadId, 'upload ID');

        return $this->batchAbsolutePath($batchId).'/chunks/'.$uploadId;
    }

    private function chunkFilePath(string $chunkDir, int $chunkIndex): string
    {
        return $chunkDir.'/part_'.$chunkIndex.'.bin';
    }

    private function sumExistingChunkBytes(string $chunkDir): int
    {
        $entries = scandir($chunkDir);
        if ($entries === false) {
            return 0;
        }

        $total = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $size = filesize($chunkDir.'/'.$entry);
            if ($size !== false) {
                $total += $size;
            }
        }

        return $total;
    }

    private function allChunksPresent(string $chunkDir, int $totalChunks): bool
    {
        for ($i = 0; $i < $totalChunks; $i++) {
            if (! is_file($this->chunkFilePath($chunkDir, $i))) {
                return false;
            }
        }

        return true;
    }

    private function assembleChunks(string $chunkDir, int $totalChunks, string $destinationPath): int
    {
        $outputHandle = fopen($destinationPath, 'wb');
        if ($outputHandle === false) {
            throw new PdfProcessingException('Unable to assemble uploaded PDF chunks.', 500);
        }

        $totalBytes = 0;

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $chunkPath = $this->chunkFilePath($chunkDir, $i);
                $chunkHandle = fopen($chunkPath, 'rb');
                if ($chunkHandle === false) {
                    throw new PdfProcessingException('A chunk of the uploaded PDF is missing.', 422);
                }

                try {
                    $copied = stream_copy_to_stream($chunkHandle, $outputHandle);
                    if ($copied === false) {
                        throw new PdfProcessingException('Failed while assembling uploaded PDF chunks.', 500);
                    }

                    $totalBytes += $copied;
                    if ($totalBytes > $this->maxFileSizeBytes) {
                        throw new PdfProcessingException('File exceeds the maximum allowed size.', 422);
                    }
                } finally {
                    fclose($chunkHandle);
                }
            }
        } finally {
            fclose($outputHandle);
        }

        return $totalBytes;
    }

    private function sanitizeDisplayFilename(string $filename): string
    {
        $basename = basename(str_replace('\\', '/', trim($filename)));
        $cleaned = preg_replace('/[^\w.\-() ]+/u', '_', $basename);

        if ($cleaned === null || $cleaned === '' || $cleaned === '.' || $cleaned === '..') {
            return 'shipping-label.pdf';
        }

        return Str::limit($cleaned, 120, '');
    }

    private function buildSingleOutputFilename(string $originalName): string
    {
        $base = pathinfo($originalName, PATHINFO_FILENAME);
        $safeBase = preg_replace('/[^\w.\-]+/u', '-', $base);
        $safeBase = trim((string) $safeBase, '-_.');

        if ($safeBase === '') {
            $safeBase = 'shipping-label';
        }

        return $safeBase.'-label-only.pdf';
    }

    private function assertUuid(string $value, string $label): void
    {
        if (! Str::isUuid($value)) {
            throw new PdfProcessingException(sprintf('Invalid %s.', $label), 422);
        }
    }

    private function ensureDirectoryExists(string $path): void
    {
        if (! is_dir($path) && ! mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new PdfProcessingException('Unable to create storage directory.', 500);
        }
    }

    private function unlinkIfExists(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $target = $path.'/'.$entry;
                if (is_dir($target)) {
                    $this->removeDirectory($target);
                } else {
                    @unlink($target);
                }
            }
        }

        @rmdir($path);
    }
}
