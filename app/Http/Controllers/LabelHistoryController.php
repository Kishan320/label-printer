<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\LabelBatch;
use App\Models\LabelBatchFile;
use App\Models\User;
use App\Services\LabelPdf\LabelBatchStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LabelHistoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $perPage = min(50, max(1, $request->integer('per_page', 15)));

        $paginator = LabelBatch::query()
            ->with('files')
            ->where('user_id', $user->id)
            ->latest('created_at')
            ->paginate($perPage);

        $items = $paginator->getCollection()->map(static function (LabelBatch $batch): array {
            return [
                'batch_id' => $batch->id,
                'output_filename' => $batch->output_filename,
                'output_size_bytes' => $batch->output_size_bytes,
                'total_labels' => $batch->total_labels,
                'pages_removed' => $batch->pages_removed,
                'created_at' => $batch->created_at?->toIso8601String(),
                'download_url' => route('labels.batches.download', ['batchId' => $batch->id]),
                'files' => $batch->files->map(static fn (LabelBatchFile $file): array => [
                    'id' => $file->id,
                    'original_name' => $file->original_name,
                    'position' => $file->position,
                    'size_bytes' => $file->size_bytes,
                    'page_count' => $file->page_count,
                    'label_width_pt' => $file->label_width_pt,
                    'label_height_pt' => $file->label_height_pt,
                    'orientation' => $file->orientation,
                    'normalized' => $file->normalized,
                ])->values()->all(),
            ];
        })->values()->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function destroy(Request $request, string $batchId, LabelBatchStore $batchStore): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $batch = LabelBatch::query()->whereKey($batchId)->first();

        if ($batch === null) {
            return response()->json(['message' => 'History entry was not found.'], 404);
        }

        if ($batch->user_id !== $user->id) {
            return response()->json(['message' => 'You do not have access to this history entry.'], 403);
        }

        $batch->delete();
        $batchStore->deleteBatchDirectoryById($batchId);

        return response()->json(['deleted' => true]);
    }
}
