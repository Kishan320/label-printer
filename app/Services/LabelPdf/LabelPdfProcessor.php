<?php

declare(strict_types=1);

namespace App\Services\LabelPdf;

use App\Exceptions\PdfProcessingException;
use finfo;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\PdfParserException;
use setasign\Fpdi\PdfReader\PageBoundaries;
use setasign\Fpdi\PdfReader\PdfReaderException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class LabelPdfProcessor
{
    private const PDF_MAGIC_SEARCH_BYTES = 1024;

    public function __construct(
        private readonly bool $ghostscriptEnabled,
        private readonly string $ghostscriptBinary,
        private readonly string $pdfinfoBinary,
        private readonly int $processTimeoutSeconds,
        private readonly int $mergeGroupSize = 200,
    ) {}

    /**
     * Validate a PDF file, optionally normalizing compressed PDF 1.5+ streams
     * to a lossless vector PDF 1.4 temp file, and return page metadata.
     *
     * @return array{
     *     page_count: int|null,
     *     label_width_pt: float,
     *     label_height_pt: float,
     *     orientation: 'P'|'L',
     *     normalized: bool,
     *     effective_path: string
     * }
     */
    public function inspectAndPrepare(string $sourcePath, string $normalizedOutputPath): array
    {
        $this->assertLooksLikePdf($sourcePath);

        try {
            $meta = $this->readPageOneMetadata($sourcePath);

            return [
                'page_count' => $meta['page_count'],
                'label_width_pt' => $meta['label_width_pt'],
                'label_height_pt' => $meta['label_height_pt'],
                'orientation' => $meta['orientation'],
                'normalized' => false,
                'effective_path' => $sourcePath,
            ];
        } catch (CrossReferenceException $e) {
            if ($e->getCode() === CrossReferenceException::ENCRYPTED) {
                throw new PdfProcessingException(
                    'This PDF is password-protected or encrypted and cannot be processed.',
                    422,
                    $e,
                );
            }

            if ($e->getCode() === CrossReferenceException::COMPRESSED_XREF) {
                return $this->normalizeAndInspect($sourcePath, $normalizedOutputPath, $e);
            }

            throw new PdfProcessingException(
                'This PDF file appears corrupted or uses an unsupported cross-reference structure.',
                422,
                $e,
            );
        } catch (PdfParserException|PdfReaderException $e) {
            if ($this->isCompressionUnsupportedMessage($e->getMessage())) {
                return $this->normalizeAndInspect($sourcePath, $normalizedOutputPath, $e);
            }

            throw new PdfProcessingException(
                'Unable to parse this PDF file. Please verify it is a valid, unencrypted PDF.',
                422,
                $e,
            );
        }
    }

    /**
     * Extract only page 1 of each PDF in the exact order given and write a single merged PDF.
     * Merges in bounded groups so arbitrarily large label batches never exhaust open file descriptors.
     *
     * @param  list<string>  $orderedSourcePaths
     * @return array{total_labels: int, output_size_bytes: int}
     */
    public function extractAndMergeFirstPages(array $orderedSourcePaths, string $outputPath): array
    {
        if ($orderedSourcePaths === []) {
            throw new PdfProcessingException('At least one valid PDF file is required to merge.', 422);
        }

        $outputDirectory = dirname($outputPath);
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0755, true) && ! is_dir($outputDirectory)) {
            throw new PdfProcessingException('Unable to prepare output storage directory.', 500);
        }

        $groupSize = max(2, $this->mergeGroupSize);

        if (count($orderedSourcePaths) <= $groupSize) {
            return $this->mergePathsIntoFile($orderedSourcePaths, $outputPath, firstPageOnly: true);
        }

        /** @var list<string> $tempFiles */
        $tempFiles = [];
        $stageIndex = 0;

        try {
            $currentRoundPaths = [];

            foreach (array_chunk($orderedSourcePaths, $groupSize) as $chunkIndex => $group) {
                $partPath = $outputPath.'.part-'.$stageIndex.'-'.$chunkIndex.'.pdf';
                $tempFiles[] = $partPath;
                $this->mergePathsIntoFile($group, $partPath, firstPageOnly: true);
                $currentRoundPaths[] = $partPath;
            }

            while (count($currentRoundPaths) > $groupSize) {
                $stageIndex++;
                $nextRoundPaths = [];

                foreach (array_chunk($currentRoundPaths, $groupSize) as $chunkIndex => $group) {
                    $partPath = $outputPath.'.part-'.$stageIndex.'-'.$chunkIndex.'.pdf';
                    $tempFiles[] = $partPath;
                    $this->mergePathsIntoFile($group, $partPath, firstPageOnly: false);
                    $nextRoundPaths[] = $partPath;
                }

                $currentRoundPaths = $nextRoundPaths;
            }

            return $this->mergePathsIntoFile($currentRoundPaths, $outputPath, firstPageOnly: false);
        } finally {
            foreach ($tempFiles as $tempFile) {
                $this->unlinkIfExists($tempFile);
            }
        }
    }

    /**
     * @param  list<string>  $sourcePaths
     * @return array{total_labels: int, output_size_bytes: int}
     */
    private function mergePathsIntoFile(array $sourcePaths, string $outputPath, bool $firstPageOnly): array
    {
        $pdf = new Fpdi('P', 'pt');
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetCreator('Amazon Shipping Label Cropper');
        $pdf->SetTitle('Amazon Shipping Labels');

        $tempOutputPath = $outputPath.'.tmp';

        try {
            $addedPages = 0;

            foreach ($sourcePaths as $sourcePath) {
                if (! is_file($sourcePath) || ! is_readable($sourcePath)) {
                    throw new PdfProcessingException('One of the uploaded PDF files could not be read from temporary storage.', 422);
                }

                $pageCount = $pdf->setSourceFile($sourcePath);
                if ($pageCount < 1) {
                    throw new PdfProcessingException('One of the uploaded PDF files contains no pages.', 422);
                }

                $lastPage = $firstPageOnly ? 1 : $pageCount;

                for ($pageNumber = 1; $pageNumber <= $lastPage; $pageNumber++) {
                    $templateId = $pdf->importPage($pageNumber, PageBoundaries::CROP_BOX);
                    $size = $pdf->getTemplateSize($templateId);

                    if (! is_array($size) || $size['width'] <= 0 || $size['height'] <= 0) {
                        throw new PdfProcessingException('Could not determine the page dimensions of an uploaded PDF.', 422);
                    }

                    $orientation = $size['orientation'] === 'L' ? 'L' : 'P';
                    $pdf->AddPage($orientation, [(float) $size['width'], (float) $size['height']]);
                    $pdf->useTemplate($templateId, 0, 0, (float) $size['width'], (float) $size['height'], true);
                    $addedPages++;
                }
            }

            $pdf->Output('F', $tempOutputPath);

            if (! is_file($tempOutputPath) || filesize($tempOutputPath) === 0) {
                throw new PdfProcessingException('Generated PDF output is empty.', 500);
            }

            if (! rename($tempOutputPath, $outputPath)) {
                throw new PdfProcessingException('Failed to finalize the merged PDF file.', 500);
            }

            $outputSize = filesize($outputPath);
            if ($outputSize === false || $outputSize === 0) {
                throw new PdfProcessingException('Failed to read the generated PDF file size.', 500);
            }

            return [
                'total_labels' => $addedPages,
                'output_size_bytes' => $outputSize,
            ];
        } catch (PdfProcessingException $e) {
            $this->unlinkIfExists($tempOutputPath);
            throw $e;
        } catch (Throwable $e) {
            $this->unlinkIfExists($tempOutputPath);
            throw new PdfProcessingException(
                'Failed to merge shipping label pages. Please ensure all uploaded PDFs are valid.',
                422,
                $e,
            );
        } finally {
            $pdf->cleanUp(true);
        }
    }

    private function assertLooksLikePdf(string $filePath): void
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new PdfProcessingException('Uploaded file could not be read.', 422);
        }

        $fileSize = filesize($filePath);
        if ($fileSize === false || $fileSize === 0) {
            throw new PdfProcessingException('The uploaded PDF file is empty.', 422);
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new PdfProcessingException('Unable to open the uploaded file for inspection.', 422);
        }

        try {
            $header = fread($handle, self::PDF_MAGIC_SEARCH_BYTES);
        } finally {
            fclose($handle);
        }

        if ($header === false || ! str_contains($header, '%PDF-')) {
            throw new PdfProcessingException('Invalid file format. Only genuine PDF documents are allowed.', 422);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($filePath);
        if ($detectedMime !== 'application/pdf') {
            throw new PdfProcessingException('Invalid file content type. Expected a PDF document.', 422);
        }
    }

    /**
     * @return array{page_count: int, label_width_pt: float, label_height_pt: float, orientation: 'P'|'L'}
     */
    private function readPageOneMetadata(string $filePath): array
    {
        $pdf = new Fpdi('P', 'pt');

        try {
            $pageCount = $pdf->setSourceFile($filePath);
            if ($pageCount < 1) {
                throw new PdfProcessingException('This PDF contains no pages.', 422);
            }

            $templateId = $pdf->importPage(1, PageBoundaries::CROP_BOX);
            $size = $pdf->getTemplateSize($templateId);

            if (! is_array($size) || $size['width'] <= 0 || $size['height'] <= 0) {
                throw new PdfProcessingException('Unable to read page 1 dimensions from this PDF.', 422);
            }

            return [
                'page_count' => $pageCount,
                'label_width_pt' => round((float) $size['width'], 2),
                'label_height_pt' => round((float) $size['height'], 2),
                'orientation' => $size['orientation'] === 'L' ? 'L' : 'P',
            ];
        } finally {
            $pdf->cleanUp(true);
        }
    }

    /**
     * @return array{
     *     page_count: int|null,
     *     label_width_pt: float,
     *     label_height_pt: float,
     *     orientation: 'P'|'L',
     *     normalized: bool,
     *     effective_path: string
     * }
     */
    private function normalizeAndInspect(
        string $sourcePath,
        string $normalizedOutputPath,
        Throwable $previous,
    ): array {
        if (! $this->ghostscriptEnabled) {
            throw new PdfProcessingException(
                'This PDF uses PDF 1.5+ compressed streams which are not supported without normalization.',
                422,
                $previous,
            );
        }

        $originalPageCount = $this->readOriginalPageCountWithPdfinfo($sourcePath);
        if ($this->isEncryptedAccordingToPdfinfo($sourcePath)) {
            throw new PdfProcessingException(
                'This PDF is password-protected or encrypted and cannot be processed.',
                422,
                $previous,
            );
        }

        $this->normalizePageOneWithGhostscript($sourcePath, $normalizedOutputPath);

        try {
            $meta = $this->readPageOneMetadata($normalizedOutputPath);
        } catch (Throwable $e) {
            $this->unlinkIfExists($normalizedOutputPath);
            throw new PdfProcessingException(
                'Failed to read page 1 after normalizing this compressed PDF.',
                422,
                $e,
            );
        }

        return [
            'page_count' => $originalPageCount,
            'label_width_pt' => $meta['label_width_pt'],
            'label_height_pt' => $meta['label_height_pt'],
            'orientation' => $meta['orientation'],
            'normalized' => true,
            'effective_path' => $normalizedOutputPath,
        ];
    }

    private function normalizePageOneWithGhostscript(string $sourcePath, string $outputPath): void
    {
        $outputDirectory = dirname($outputPath);
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0755, true) && ! is_dir($outputDirectory)) {
            throw new PdfProcessingException('Unable to prepare temporary directory for PDF normalization.', 500);
        }

        $process = new Process([
            $this->ghostscriptBinary,
            '-q',
            '-dBATCH',
            '-dNOPAUSE',
            '-dSAFER',
            '-sDEVICE=pdfwrite',
            '-dCompatibilityLevel=1.4',
            '-dFirstPage=1',
            '-dLastPage=1',
            '-dDownsampleColorImages=false',
            '-dDownsampleGrayImages=false',
            '-dDownsampleMonoImages=false',
            '-dAutoFilterColorImages=false',
            '-dAutoFilterGrayImages=false',
            '-dColorImageFilter=/FlateEncode',
            '-dGrayImageFilter=/FlateEncode',
            '-sOutputFile='.$outputPath,
            $sourcePath,
        ]);
        $process->setTimeout($this->processTimeoutSeconds);

        try {
            $process->mustRun();
        } catch (ProcessFailedException|ProcessRuntimeException $e) {
            $this->unlinkIfExists($outputPath);
            throw new PdfProcessingException(
                'This PDF uses a compressed format that could not be normalized cleanly.',
                422,
                $e,
            );
        }

        if (! is_file($outputPath) || filesize($outputPath) === 0) {
            $this->unlinkIfExists($outputPath);
            throw new PdfProcessingException('Normalization produced an empty PDF file.', 422);
        }
    }

    private function readPdfinfoOutput(string $sourcePath): ?string
    {
        $process = new Process([$this->pdfinfoBinary, $sourcePath]);
        $process->setTimeout(min(10, $this->processTimeoutSeconds));

        try {
            $process->run();
        } catch (ProcessRuntimeException) {
            return null;
        }

        if (! $process->isSuccessful()) {
            return null;
        }

        return $process->getOutput();
    }

    private function readOriginalPageCountWithPdfinfo(string $sourcePath): ?int
    {
        $output = $this->readPdfinfoOutput($sourcePath);
        if ($output === null) {
            return null;
        }

        if (preg_match('/^Pages:\s+(\d+)\s*$/m', $output, $matches) !== 1) {
            return null;
        }

        $pages = (int) $matches[1];

        return $pages > 0 ? $pages : null;
    }

    private function isEncryptedAccordingToPdfinfo(string $sourcePath): bool
    {
        $output = $this->readPdfinfoOutput($sourcePath);
        if ($output === null) {
            return false;
        }

        return preg_match('/^Encrypted:\s+yes\b/mi', $output) === 1;
    }

    private function isCompressionUnsupportedMessage(string $message): bool
    {
        return str_contains(strtolower($message), 'compression technique');
    }

    private function unlinkIfExists(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
