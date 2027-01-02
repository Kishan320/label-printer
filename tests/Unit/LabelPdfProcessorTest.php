<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\PdfProcessingException;
use App\Services\LabelPdf\LabelPdfProcessor;
use App\Services\LabelPdf\PhpUploadLimit;
use FPDF;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\Fpdi;

final class LabelPdfProcessorTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/label-cropper-unit-'.bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $entries = scandir($this->tempDir);
            if ($entries !== false) {
                foreach ($entries as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        @unlink($this->tempDir.'/'.$entry);
                    }
                }
            }
            @rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_it_parses_php_ini_upload_limits(): void
    {
        $this->assertSame(2 * 1024 * 1024, PhpUploadLimit::parseIniBytes('2M'));
        $this->assertSame(8 * 1024 * 1024, PhpUploadLimit::parseIniBytes('8M'));
        $this->assertSame(512 * 1024, PhpUploadLimit::parseIniBytes('512K'));
        $this->assertSame(1024 * 1024 * 1024, PhpUploadLimit::parseIniBytes('1G'));
        $this->assertSame(4096, PhpUploadLimit::parseIniBytes('4096'));
        $this->assertSame(0, PhpUploadLimit::parseIniBytes('0'));
        $this->assertSame(0, PhpUploadLimit::parseIniBytes('-1'));
        $this->assertSame(0, PhpUploadLimit::parseIniBytes(false));
    }

    public function test_it_extracts_only_page_one_from_a_single_multipage_pdf_and_preserves_dimensions(): void
    {
        $source = $this->createSyntheticPdf('order-1.pdf', [
            ['orientation' => 'P', 'width' => 288.0, 'height' => 432.0, 'label' => 'LABEL-ONE'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'label' => 'INVOICE-ONE'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'label' => 'EXTRA-ONE'],
        ]);
        $output = $this->tempDir.'/merged-single.pdf';

        $processor = $this->makeProcessor();
        $meta = $processor->inspectAndPrepare($source, $this->tempDir.'/norm-1.pdf');

        $this->assertSame(3, $meta['page_count']);
        $this->assertEqualsWithDelta(288.0, $meta['label_width_pt'], 0.5);
        $this->assertEqualsWithDelta(432.0, $meta['label_height_pt'], 0.5);
        $this->assertSame('P', $meta['orientation']);
        $this->assertFalse($meta['normalized']);

        $result = $processor->extractAndMergeFirstPages([$meta['effective_path']], $output);

        $this->assertSame(1, $result['total_labels']);
        $this->assertGreaterThan(0, $result['output_size_bytes']);

        $checker = new Fpdi('P', 'pt');
        try {
            $this->assertSame(1, $checker->setSourceFile($output));
            $tpl = $checker->importPage(1);
            $size = $checker->getTemplateSize($tpl);
            $this->assertIsArray($size);
            $this->assertEqualsWithDelta(288.0, $size['width'], 0.5);
            $this->assertEqualsWithDelta(432.0, $size['height'], 0.5);
            $this->assertSame('P', $size['orientation']);
        } finally {
            $checker->cleanUp(true);
        }
    }

    public function test_it_merges_multiple_pdfs_in_exact_order_preserving_mixed_dimensions(): void
    {
        $first = $this->createSyntheticPdf('first.pdf', [
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'label' => 'FIRST-A4'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'label' => 'INVOICE-FIRST'],
        ]);
        $second = $this->createSyntheticPdf('second.pdf', [
            ['orientation' => 'L', 'width' => 432.0, 'height' => 288.0, 'label' => 'SECOND-LANDSCAPE'],
            ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'label' => 'INVOICE-SECOND'],
        ]);
        $third = $this->createSyntheticPdf('third.pdf', [
            ['orientation' => 'P', 'width' => 288.0, 'height' => 432.0, 'label' => 'THIRD-THERMAL'],
        ]);
        $output = $this->tempDir.'/merged-multi.pdf';

        $processor = $this->makeProcessor();
        $result = $processor->extractAndMergeFirstPages([$first, $second, $third], $output);

        $this->assertSame(3, $result['total_labels']);

        $checker = new Fpdi('P', 'pt');
        try {
            $this->assertSame(3, $checker->setSourceFile($output));

            $s1 = $checker->getTemplateSize($checker->importPage(1));
            $s2 = $checker->getTemplateSize($checker->importPage(2));
            $s3 = $checker->getTemplateSize($checker->importPage(3));

            $this->assertIsArray($s1);
            $this->assertIsArray($s2);
            $this->assertIsArray($s3);

            $this->assertEqualsWithDelta(595.0, $s1['width'], 0.5);
            $this->assertEqualsWithDelta(842.0, $s1['height'], 0.5);
            $this->assertSame('P', $s1['orientation']);

            $this->assertEqualsWithDelta(432.0, $s2['width'], 0.5);
            $this->assertEqualsWithDelta(288.0, $s2['height'], 0.5);
            $this->assertSame('L', $s2['orientation']);

            $this->assertEqualsWithDelta(288.0, $s3['width'], 0.5);
            $this->assertEqualsWithDelta(432.0, $s3['height'], 0.5);
            $this->assertSame('P', $s3['orientation']);
        } finally {
            $checker->cleanUp(true);
        }
    }

    public function test_it_rejects_non_pdf_content_even_with_pdf_extension(): void
    {
        $fakePdf = $this->tempDir.'/fake.pdf';
        file_put_contents($fakePdf, 'This is plain text disguised as a PDF.');

        $this->expectException(PdfProcessingException::class);
        $this->expectExceptionMessage('Only genuine PDF documents are allowed');

        $this->makeProcessor()->inspectAndPrepare($fakePdf, $this->tempDir.'/norm-fake.pdf');
    }

    public function test_it_rejects_corrupted_pdf_data(): void
    {
        $corruptPdf = $this->tempDir.'/corrupt.pdf';
        file_put_contents($corruptPdf, "%PDF-1.4\n1 0 obj\n<< /Broken true >>\n%%EOF\n");

        $this->expectException(PdfProcessingException::class);

        $this->makeProcessor()->inspectAndPrepare($corruptPdf, $this->tempDir.'/norm-corrupt.pdf');
    }

    public function test_it_merges_batches_across_multiple_recursive_groups_in_exact_order_and_cleans_temp_files(): void
    {
        $sources = [];
        $expectedWidths = [];

        for ($i = 0; $i < 8; $i++) {
            $width = 250.0 + ($i * 20.0);
            $expectedWidths[] = $width;
            $sources[] = $this->createSyntheticPdf("group-{$i}.pdf", [
                ['orientation' => 'P', 'width' => $width, 'height' => 450.0, 'label' => "LABEL-{$i}"],
                ['orientation' => 'P', 'width' => 595.0, 'height' => 842.0, 'label' => "INVOICE-{$i}"],
            ]);
        }

        $output = $this->tempDir.'/grouped-merged.pdf';
        $processor = new LabelPdfProcessor(
            ghostscriptEnabled: true,
            ghostscriptBinary: 'gs',
            pdfinfoBinary: 'pdfinfo',
            processTimeoutSeconds: 30,
            mergeGroupSize: 3,
        );

        $result = $processor->extractAndMergeFirstPages($sources, $output);

        $this->assertSame(8, $result['total_labels']);

        // Ensure no intermediate .part-* or .tmp files remain.
        $leftovers = glob($output.'.*');
        $this->assertSame([], $leftovers === false ? [] : $leftovers);

        $checker = new Fpdi('P', 'pt');
        try {
            $this->assertSame(8, $checker->setSourceFile($output));
            foreach ($expectedWidths as $index => $expectedWidth) {
                $size = $checker->getTemplateSize($checker->importPage($index + 1));
                $this->assertIsArray($size);
                $this->assertEqualsWithDelta($expectedWidth, $size['width'], 0.5);
                $this->assertEqualsWithDelta(450.0, $size['height'], 0.5);
            }
        } finally {
            $checker->cleanUp(true);
        }
    }

    public function test_it_preserves_page_one_of_reference_amazon_label_pdf_losslessly(): void
    {
        $samplePath = '/home/pi-cpu-31/.paseo/uploads/upload_00e93696-a15f-482a-8390-1e56f019d066/label3.pdf';
        if (! is_file($samplePath)) {
            $this->markTestSkipped('Reference Amazon label3.pdf is not present on this host.');
        }

        $processor = $this->makeProcessor();
        $meta = $processor->inspectAndPrepare($samplePath, $this->tempDir.'/norm-amazon.pdf');

        $this->assertSame(2, $meta['page_count']);
        $this->assertEqualsWithDelta(595.0, $meta['label_width_pt'], 0.5);
        $this->assertEqualsWithDelta(842.0, $meta['label_height_pt'], 0.5);
        $this->assertSame('P', $meta['orientation']);
        $this->assertFalse($meta['normalized']);

        $output = $this->tempDir.'/amazon-label-only.pdf';
        $result = $processor->extractAndMergeFirstPages([$meta['effective_path']], $output);
        $this->assertSame(1, $result['total_labels']);

        $rawOutput = file_get_contents($output);
        $this->assertIsString($rawOutput);
        $this->assertStringContainsString('/CCITTFaxDecode', $rawOutput);
        $this->assertStringNotContainsString('Tax Invoice/Bill of Supply', $rawOutput);
    }

    private function makeProcessor(): LabelPdfProcessor
    {
        return new LabelPdfProcessor(
            ghostscriptEnabled: true,
            ghostscriptBinary: 'gs',
            pdfinfoBinary: 'pdfinfo',
            processTimeoutSeconds: 30,
        );
    }

    /**
     * @param  list<array{orientation: 'P'|'L', width: float, height: float, label: string}>  $pages
     */
    private function createSyntheticPdf(string $filename, array $pages): string
    {
        $pdf = new FPDF('P', 'pt');
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->SetMargins(0, 0, 0);

        foreach ($pages as $page) {
            $pdf->AddPage($page['orientation'], [$page['width'], $page['height']]);
            $pdf->SetFont('Helvetica', 'B', 16);
            $pdf->Text(24, 48, $page['label']);
        }

        $path = $this->tempDir.'/'.$filename;
        $pdf->Output('F', $path);

        return $path;
    }
}
