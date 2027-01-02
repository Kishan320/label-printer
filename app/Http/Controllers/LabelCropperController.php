<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\PdfProcessingException;
use App\Http\Requests\MergeLabelBatchRequest;
use App\Http\Requests\UploadLabelChunkRequest;
use App\Models\LabelBatch;
use App\Models\LabelBatchFile;
use App\Models\User;
use App\Services\LabelPdf\LabelBatchStore;
use App\Services\LabelPdf\LabelPdfProcessor;
use App\Services\LabelPdf\PhpUploadLimit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class LabelCropperController extends Controller
{
    private const FILE_INSERT_CHUNK_SIZE = 250;

    public function __construct(
        private readonly LabelBatchStore $batchStore,
        private readonly LabelPdfProcessor $pdfProcessor,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $preferredChunkBytes = (int) config('label_cropper.preferred_chunk_bytes');
        $historyCount = LabelBatch::query()
            ->where('user_id', $user->id)
            ->count();

        return view('label-cropper', [
            'cropperConfig' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ],
                'historyCount' => $historyCount,
                'maxFileSizeBytes' => (int) config('label_cropper.max_file_size_bytes'),
                'chunkSizeBytes' => PhpUploadLimit::safeChunkBytes($preferredChunkBytes),
                'endpoints' => [
                    'createBatch' => route('labels.batches.store'),
                    'uploadBase' => url('/labels/batches'),
                    'history' => route('labels.history.index'),
                    'historyBase' => url('/labels/history'),
                    'logout' => route('logout'),
                ],
            ],
        ]);
    }

    public function createBatch(Request $request): JsonResponse
    {
        $ownerHash = $this->ownerHash($request);

        try {
            $batchId = $this->batchStore->createBatch($ownerHash);
        } catch (PdfProcessingException $e) {
            return response()->json(['message' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json([
            'batch_id' => $batchId,
        ], 201);
    }

    public function uploadFile(UploadLabelChunkRequest $request, string $batchId): JsonResponse
    {
        $uploadedFile = $request->file('file');
        if (! $uploadedFile instanceof UploadedFile) {
            return response()->json(['message' => 'Uploaded file is missing.'], 422);
        }

        $ownerHash = $this->ownerHash($request);
        $validated = $request->validated();
        $chunkIndex = (int) $validated['chunk_index'];
        $totalChunks = (int) $validated['total_chunks'];
        $position = (int) $validated['position'];
        $originalName = (string) $validated['original_name'];
        $uploadId = isset($validated['upload_id']) ? (string) $validated['upload_id'] : null;

        try {
            $assembled = $this->batchStore->storeUploadOrChunk(
                batchId: $batchId,
                ownerHash: $ownerHash,
                uploadedChunk: $uploadedFile,
                originalName: $originalName,
                uploadId: $uploadId,
                chunkIndex: $chunkIndex,
                totalChunks: $totalChunks,
            );
        } catch (PdfProcessingException $e) {
            return response()->json(['message' => $e->getMessage()], $e->httpStatus);
        }

        if ($assembled === null) {
            return response()->json([
                'status' => 'chunk_received',
                'chunk_index' => $chunkIndex,
                'total_chunks' => $totalChunks,
            ], 202);
        }

        $normalizedPath = $this->batchStore->normalizedFilePath($batchId, $assembled['file_id']);

        try {
            $inspection = $this->pdfProcessor->inspectAndPrepare(
                sourcePath: $assembled['absolute_path'],
                normalizedOutputPath: $normalizedPath,
            );

            $this->batchStore->recordReadyFile($batchId, $ownerHash, [
                'file_id' => $assembled['file_id'],
                'original_name' => $assembled['original_name'],
                'position' => $position,
                'size_bytes' => $assembled['size_bytes'],
                'page_count' => $inspection['page_count'],
                'label_width_pt' => $inspection['label_width_pt'],
                'label_height_pt' => $inspection['label_height_pt'],
                'orientation' => $inspection['orientation'],
                'normalized' => $inspection['normalized'],
                'effective_path' => $inspection['effective_path'],
                'raw_path' => $assembled['absolute_path'],
            ]);
        } catch (PdfProcessingException $e) {
            $this->batchStore->cleanupTempFiles($assembled['absolute_path'], $normalizedPath);

            return response()->json(['message' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json([
            'status' => 'ready',
            'file_id' => $assembled['file_id'],
            'original_name' => $assembled['original_name'],
            'position' => $position,
            'size_bytes' => $assembled['size_bytes'],
            'page_count' => $inspection['page_count'],
            'label_width_pt' => $inspection['label_width_pt'],
            'label_height_pt' => $inspection['label_height_pt'],
            'orientation' => $inspection['orientation'],
            'normalized' => $inspection['normalized'],
        ], 201);
    }

    public function merge(MergeLabelBatchRequest $request, string $batchId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $ownerHash = $this->ownerHash($request);
        /** @var list<string> $orderedFileIds */
        $orderedFileIds = array_values($request->validated('file_ids'));

        try {
            $inputs = $this->batchStore->resolveMergeInputs($batchId, $ownerHash, $orderedFileIds);
            $result = $this->pdfProcessor->extractAndMergeFirstPages($inputs['paths'], $inputs['output_path']);

            DB::transaction(static function () use ($batchId, $user, $inputs, $result): void {
                LabelBatch::query()->create([
                    'id' => $batchId,
                    'user_id' => $user->id,
                    'output_filename' => $inputs['output_filename'],
                    'output_path' => $inputs['output_relative_path'],
                    'output_size_bytes' => $result['output_size_bytes'],
                    'total_labels' => $result['total_labels'],
                    'pages_removed' => $inputs['pages_removed'],
                ]);

                $timestamp = now();
                $rows = array_map(
                    static fn (array $file): array => [
                        'label_batch_id' => $batchId,
                        'original_name' => $file['original_name'],
                        'position' => $file['position'],
                        'size_bytes' => $file['size_bytes'],
                        'page_count' => $file['page_count'],
                        'label_width_pt' => $file['label_width_pt'],
                        'label_height_pt' => $file['label_height_pt'],
                        'orientation' => $file['orientation'],
                        'normalized' => $file['normalized'],
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ],
                    $inputs['files_metadata'],
                );

                foreach (array_chunk($rows, self::FILE_INSERT_CHUNK_SIZE) as $chunk) {
                    LabelBatchFile::query()->insert($chunk);
                }
            });

            $this->batchStore->finalizeMerge(
                batchId: $batchId,
                ownerHash: $ownerHash,
                outputPath: $inputs['output_path'],
                outputFilename: $inputs['output_filename'],
                outputSizeBytes: $result['output_size_bytes'],
                totalLabels: $result['total_labels'],
                pagesRemoved: $inputs['pages_removed'],
            );
        } catch (PdfProcessingException $e) {
            return response()->json(['message' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json([
            'batch_id' => $batchId,
            'output_filename' => $inputs['output_filename'],
            'output_size_bytes' => $result['output_size_bytes'],
            'total_labels' => $result['total_labels'],
            'pages_removed' => $inputs['pages_removed'],
            'download_url' => route('labels.batches.download', ['batchId' => $batchId]),
        ]);
    }

    public function download(Request $request, string $batchId): BinaryFileResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $batch = LabelBatch::query()->whereKey($batchId)->first();

        if ($batch === null) {
            return response()->json(['message' => 'The merged PDF was not found or has expired.'], 404);
        }

        if ($batch->user_id !== $user->id) {
            return response()->json(['message' => 'You do not have access to this shipping label batch.'], 403);
        }

        $absolutePath = $this->batchStore->absolutePathFromRelative($batch->output_path);
        if (! is_file($absolutePath)) {
            return response()->json(['message' => 'The merged PDF file is no longer available on disk.'], 404);
        }

        return response()->download($absolutePath, $batch->output_filename, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function destroy(Request $request, string $batchId): JsonResponse
    {
        $ownerHash = $this->ownerHash($request);

        try {
            $this->batchStore->deleteBatch($batchId, $ownerHash);
        } catch (PdfProcessingException $e) {
            return response()->json(['message' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json(['deleted' => true]);
    }

    private function ownerHash(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return hash('sha256', 'user:'.$user->id);
    }
}
