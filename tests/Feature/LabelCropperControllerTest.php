<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LabelBatch;
use App\Models\User;
use FPDF;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

final class LabelCropperControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->user = User::factory()->create();
    }

    public function test_guests_cannot_access_cropper_or_api_routes(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->postJson(route('labels.batches.store'))->assertUnauthorized();
        $this->getJson(route('labels.history.index'))->assertUnauthorized();
    }

    public function test_authenticated_index_renders_vue_cropper_page_with_user_and_config(): void
    {
        $response = $this->actingAs($this->user)->get('/');

        $response->assertOk();
        $response->assertSee('label-cropper-config', false);
        $response->assertSee('csrf-token', false);
        $response->assertSee('id="app"', false);
        $response->assertSee($this->user->email, false);
    }

    public function test_it_uploads_single_multipage_pdf_merges_saves_history_and_downloads_only_first_page(): void
    {
        $batchId = $this->createBatch();

        $pdfBytes = $this->buildPdfBytes([
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'text' => 'SHIPPING-LABEL-1'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'text' => 'INVOICE-1'],
        ]);

        $fileResponse = $this->actingAs($this->user)->postJson(route('labels.batches.files.store', ['batchId' => $batchId]), [
            'file' => UploadedFile::fake()->createWithContent('amazon-order.pdf', $pdfBytes),
            'original_name' => 'amazon-order.pdf',
            'position' => 0,
            'chunk_index' => 0,
            'total_chunks' => 1,
        ]);

        $fileResponse->assertCreated();
        $fileResponse->assertJson([
            'status' => 'ready',
            'page_count' => 2,
            'orientation' => 'P',
            'normalized' => false,
        ]);

        $fileId = (string) $fileResponse->json('file_id');

        $mergeResponse = $this->actingAs($this->user)->postJson(route('labels.batches.merge', ['batchId' => $batchId]), [
            'file_ids' => [$fileId],
        ]);

        $mergeResponse->assertOk();
        $mergeResponse->assertJson([
            'total_labels' => 1,
            'pages_removed' => 1,
            'output_filename' => 'amazon-order-label-only.pdf',
        ]);

        $this->assertDatabaseHas('label_batches', [
            'id' => $batchId,
            'user_id' => $this->user->id,
            'total_labels' => 1,
            'pages_removed' => 1,
            'output_filename' => 'amazon-order-label-only.pdf',
        ]);

        $this->assertDatabaseHas('label_batch_files', [
            'label_batch_id' => $batchId,
            'original_name' => 'amazon-order.pdf',
            'position' => 0,
            'page_count' => 2,
        ]);

        $downloadResponse = $this->actingAs($this->user)->get(route('labels.batches.download', ['batchId' => $batchId]));
        $downloadResponse->assertOk();
        $downloadResponse->assertHeader('content-type', 'application/pdf');
        $downloadResponse->assertHeader('x-content-type-options', 'nosniff');

        $this->assertSame(1, $this->countPdfPages($downloadResponse->streamedContent()));
        $this->assertFalse(Storage::disk('local')->exists("label-cropper/batches/{$batchId}/sources/{$fileId}.pdf"));

        // Finalized history batch cannot be accidentally removed via unmerged batch delete endpoint.
        $this->actingAs($this->user)->deleteJson(route('labels.batches.destroy', ['batchId' => $batchId]))
            ->assertStatus(409);
    }

    public function test_it_merges_multiple_chunked_and_regular_pdfs_in_exact_order(): void
    {
        $batchId = $this->createBatch();

        $pdf1Bytes = $this->buildPdfBytes([
            ['orientation' => 'P', 'width' => 288.0, 'height' => 432.0, 'text' => 'LABEL-ONE'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'text' => 'INVOICE-ONE'],
        ]);
        $pdf2Bytes = $this->buildPdfBytes([
            ['orientation' => 'L', 'width' => 432.0, 'height' => 288.0, 'text' => 'LABEL-TWO'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'text' => 'INVOICE-TWO-A'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'text' => 'INVOICE-TWO-B'],
        ]);

        $uploadId = (string) Str::uuid();
        $splitAt = (int) floor(strlen($pdf1Bytes) / 2);

        $this->actingAs($this->user)->postJson(route('labels.batches.files.store', ['batchId' => $batchId]), [
            'file' => UploadedFile::fake()->createWithContent('chunk0.bin', substr($pdf1Bytes, 0, $splitAt)),
            'original_name' => 'first.pdf',
            'position' => 0,
            'upload_id' => $uploadId,
            'chunk_index' => 0,
            'total_chunks' => 2,
        ])->assertStatus(202)->assertJson(['status' => 'chunk_received']);

        $file1Id = (string) $this->actingAs($this->user)->postJson(route('labels.batches.files.store', ['batchId' => $batchId]), [
            'file' => UploadedFile::fake()->createWithContent('chunk1.bin', substr($pdf1Bytes, $splitAt)),
            'original_name' => 'first.pdf',
            'position' => 0,
            'upload_id' => $uploadId,
            'chunk_index' => 1,
            'total_chunks' => 2,
        ])->assertCreated()->json('file_id');

        $file2Id = (string) $this->actingAs($this->user)->postJson(route('labels.batches.files.store', ['batchId' => $batchId]), [
            'file' => UploadedFile::fake()->createWithContent('second.pdf', $pdf2Bytes),
            'original_name' => 'second.pdf',
            'position' => 1,
            'chunk_index' => 0,
            'total_chunks' => 1,
        ])->assertCreated()->json('file_id');

        $this->actingAs($this->user)->postJson(route('labels.batches.merge', ['batchId' => $batchId]), [
            'file_ids' => [$file1Id, $file2Id],
        ])->assertOk()->assertJson([
            'total_labels' => 2,
            'pages_removed' => 3,
        ]);

        $download = $this->actingAs($this->user)->get(route('labels.batches.download', ['batchId' => $batchId]))->assertOk();
        $tmpPdf = $this->writeTempPdf($download->streamedContent());

        try {
            $checker = new Fpdi('P', 'pt');
            $this->assertSame(2, $checker->setSourceFile($tmpPdf));

            $p1 = $checker->getTemplateSize($checker->importPage(1));
            $p2 = $checker->getTemplateSize($checker->importPage(2));
            $checker->cleanUp(true);

            $this->assertIsArray($p1);
            $this->assertIsArray($p2);
            $this->assertSame('P', $p1['orientation']);
            $this->assertEqualsWithDelta(288.0, $p1['width'], 0.5);
            $this->assertSame('L', $p2['orientation']);
            $this->assertEqualsWithDelta(432.0, $p2['width'], 0.5);
        } finally {
            @unlink($tmpPdf);
        }
    }

    public function test_it_rejects_invalid_and_non_pdf_uploads(): void
    {
        $batchId = $this->createBatch();

        $this->actingAs($this->user)->postJson(route('labels.batches.files.store', ['batchId' => $batchId]), [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello'),
            'original_name' => 'notes.txt',
            'position' => 0,
            'chunk_index' => 0,
            'total_chunks' => 1,
        ])->assertStatus(422);

        $this->actingAs($this->user)->postJson(route('labels.batches.files.store', ['batchId' => $batchId]), [
            'file' => UploadedFile::fake()->createWithContent('fake.pdf', 'not really a pdf'),
            'original_name' => 'fake.pdf',
            'position' => 0,
            'chunk_index' => 0,
            'total_chunks' => 1,
        ])->assertStatus(422)->assertJsonFragment([
            'message' => 'Invalid file format. Only genuine PDF documents are allowed.',
        ]);
    }

    public function test_it_returns_404_for_missing_batch_and_deletes_unmerged_batch(): void
    {
        $missingUuid = (string) Str::uuid();
        $this->actingAs($this->user)->get(route('labels.batches.download', ['batchId' => $missingUuid]))->assertStatus(404);

        $batchId = $this->createBatch();

        $this->actingAs($this->user)->deleteJson(route('labels.batches.destroy', ['batchId' => $batchId]))
            ->assertOk()
            ->assertJson(['deleted' => true]);

        $this->assertFalse(Storage::disk('local')->exists("label-cropper/batches/{$batchId}"));
    }

    public function test_another_user_cannot_access_or_delete_a_batch(): void
    {
        $batchId = $this->createBatch();
        $otherUser = User::factory()->create();

        $this->actingAs($otherUser)->deleteJson(route('labels.batches.destroy', ['batchId' => $batchId]))
            ->assertStatus(403);
    }

    public function test_it_uploads_and_merges_more_than_100_label_pdfs_without_a_count_limit(): void
    {
        $batchId = $this->createBatch();

        $pdfBytes = $this->buildPdfBytes([
            ['orientation' => 'P', 'width' => 288.0, 'height' => 432.0, 'text' => 'BULK-LABEL'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'text' => 'BULK-INVOICE'],
        ]);

        $fileIds = [];
        $totalFiles = 105;

        for ($i = 0; $i < $totalFiles; $i++) {
            $response = $this->actingAs($this->user)->postJson(route('labels.batches.files.store', ['batchId' => $batchId]), [
                'file' => UploadedFile::fake()->createWithContent("order-{$i}.pdf", $pdfBytes),
                'original_name' => "order-{$i}.pdf",
                'position' => $i,
                'chunk_index' => 0,
                'total_chunks' => 1,
            ])->assertCreated();

            $fileIds[] = (string) $response->json('file_id');
        }

        $this->actingAs($this->user)->postJson(route('labels.batches.merge', ['batchId' => $batchId]), [
            'file_ids' => $fileIds,
        ])->assertOk()->assertJson([
            'total_labels' => $totalFiles,
            'pages_removed' => $totalFiles,
        ]);

        $download = $this->actingAs($this->user)->get(route('labels.batches.download', ['batchId' => $batchId]))->assertOk();
        $this->assertSame($totalFiles, $this->countPdfPages($download->streamedContent()));
        $this->assertSame($totalFiles, LabelBatch::query()->whereKey($batchId)->firstOrFail()->files()->count());
    }

    public function test_it_rejects_duplicate_file_ids_on_merge(): void
    {
        $batchId = $this->createBatch();
        $fakeUuid = (string) Str::uuid();

        $this->actingAs($this->user)->postJson(route('labels.batches.merge', ['batchId' => $batchId]), [
            'file_ids' => [$fakeUuid, $fakeUuid],
        ])->assertStatus(422);
    }

    public function test_cleanup_command_removes_only_expired_abandoned_batches_and_keeps_history(): void
    {
        $abandonedId = (string) Str::uuid();
        $savedHistoryId = (string) Str::uuid();
        $freshId = (string) Str::uuid();

        $abandonedDir = Storage::disk('local')->path("label-cropper/batches/{$abandonedId}");
        $savedDir = Storage::disk('local')->path("label-cropper/batches/{$savedHistoryId}");
        $freshDir = Storage::disk('local')->path("label-cropper/batches/{$freshId}");

        mkdir($abandonedDir, 0755, true);
        mkdir($savedDir, 0755, true);
        mkdir($freshDir, 0755, true);

        file_put_contents($savedDir.'/merged.pdf', '%PDF-1.4');
        LabelBatch::query()->create([
            'id' => $savedHistoryId,
            'user_id' => $this->user->id,
            'output_filename' => 'saved.pdf',
            'output_path' => "label-cropper/batches/{$savedHistoryId}/merged.pdf",
            'output_size_bytes' => 8,
            'total_labels' => 1,
            'pages_removed' => 1,
        ]);

        touch($abandonedDir, now()->subHours(3)->getTimestamp());
        touch($savedDir, now()->subHours(3)->getTimestamp());
        touch($freshDir, now()->getTimestamp());

        $this->artisan('labels:cleanup')->assertSuccessful();

        $this->assertDirectoryDoesNotExist($abandonedDir);
        $this->assertDirectoryExists($savedDir);
        $this->assertDirectoryExists($freshDir);
    }

    private function createBatch(): string
    {
        return (string) $this->actingAs($this->user)
            ->postJson(route('labels.batches.store'))
            ->assertCreated()
            ->json('batch_id');
    }

    /**
     * @param  list<array{orientation: 'P'|'L', width: float, height: float, text: string}>  $pages
     */
    private function buildPdfBytes(array $pages): string
    {
        $pdf = new FPDF('P', 'pt');
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->SetMargins(0, 0, 0);

        foreach ($pages as $page) {
            $pdf->AddPage($page['orientation'], [$page['width'], $page['height']]);
            $pdf->SetFont('Helvetica', 'B', 14);
            $pdf->Text(20, 40, $page['text']);
        }

        return $pdf->Output('S');
    }

    private function countPdfPages(string $pdfBytes): int
    {
        $tmpPdf = $this->writeTempPdf($pdfBytes);
        try {
            $checker = new Fpdi('P', 'pt');
            $count = $checker->setSourceFile($tmpPdf);
            $checker->cleanUp(true);

            return $count;
        } finally {
            @unlink($tmpPdf);
        }
    }

    private function writeTempPdf(string $bytes): string
    {
        $tmpPdf = tempnam(sys_get_temp_dir(), 'label_test_');
        $this->assertIsString($tmpPdf);
        file_put_contents($tmpPdf, $bytes);

        return $tmpPdf;
    }
}
