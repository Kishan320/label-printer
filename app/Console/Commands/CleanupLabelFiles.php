<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\LabelBatch;
use App\Services\LabelPdf\LabelBatchStore;
use Illuminate\Console\Command;

final class CleanupLabelFiles extends Command
{
    protected $signature = 'labels:cleanup';

    protected $description = 'Remove expired abandoned shipping label uploads while keeping saved history PDFs';

    public function handle(LabelBatchStore $batchStore): int
    {
        $deletedCount = $batchStore->purgeExpiredBatches(
            static fn (string $batchId): bool => LabelBatch::query()->whereKey($batchId)->exists(),
        );
        $this->info(sprintf('Removed %d expired temporary label batch(es).', $deletedCount));

        return self::SUCCESS;
    }
}
