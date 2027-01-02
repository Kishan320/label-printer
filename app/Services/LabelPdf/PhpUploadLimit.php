<?php

declare(strict_types=1);

namespace App\Services\LabelPdf;

final class PhpUploadLimit
{
    /**
     * Reserve headroom for multipart/form-data boundaries and fields.
     */
    private const MULTIPART_HEADROOM_RATIO = 0.75;

    private const MIN_CHUNK_BYTES = 64 * 1024;

    public static function parseIniBytes(string|false $value): int
    {
        if ($value === false) {
            return 0;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '0' || $trimmed === '-1') {
            return 0;
        }

        if (! preg_match('/^(\d+(?:\.\d+)?)\s*([KMG]?)(?:B)?$/i', $trimmed, $matches)) {
            return 0;
        }

        $number = (float) $matches[1];
        $unit = strtoupper($matches[2]);

        $multiplier = match ($unit) {
            'G' => 1024 * 1024 * 1024,
            'M' => 1024 * 1024,
            'K' => 1024,
            default => 1,
        };

        return (int) floor($number * $multiplier);
    }

    public static function effectiveServerUploadBytes(): int
    {
        $uploadMax = self::parseIniBytes(ini_get('upload_max_filesize'));
        $postMax = self::parseIniBytes(ini_get('post_max_size'));

        $limits = array_values(array_filter(
            [$uploadMax, $postMax],
            static fn (int $bytes): bool => $bytes > 0,
        ));

        if ($limits === []) {
            return 0;
        }

        return min($limits);
    }

    public static function safeChunkBytes(int $preferredChunkBytes): int
    {
        $preferred = max(self::MIN_CHUNK_BYTES, $preferredChunkBytes);
        $serverLimit = self::effectiveServerUploadBytes();

        if ($serverLimit === 0) {
            return $preferred;
        }

        $safeLimit = (int) floor($serverLimit * self::MULTIPART_HEADROOM_RATIO);

        return max(self::MIN_CHUNK_BYTES, min($preferred, $safeLimit));
    }
}
