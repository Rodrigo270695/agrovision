<?php

namespace App\Support;

use Illuminate\Support\Carbon;

final class ChecklistPhotoRestamper
{
    /**
     * Redibuja la franja inferior con fecha/GPS (como en la subida desde el navegador).
     */
    public static function restamp(
        string $absolutePath,
        Carbon $capturedAt,
        ?float $latitude,
        ?float $longitude,
        ?float $accuracy,
    ): bool {
        if (! is_file($absolutePath) || ! function_exists('imagecreatefromstring')) {
            return false;
        }

        $binary = file_get_contents($absolutePath);

        if (! is_string($binary) || $binary === '') {
            return false;
        }

        $previous = ini_get('memory_limit');
        @ini_set('memory_limit', '512M');

        try {
            $image = @imagecreatefromstring($binary);

            if ($image === false) {
                return false;
            }

            $width = imagesx($image);
            $height = imagesy($image);

            if ($width < 1 || $height < 1) {
                imagedestroy($image);

                return false;
            }

            $timezone = config('app.timezone', 'America/Lima');
            $local = $capturedAt->copy()->timezone($timezone);

            $dateLine = $local->format('d/m/Y H:i:s');
            $gpsLine = ($latitude !== null && $longitude !== null)
                ? sprintf(
                    'GPS %.6f, %.6f%s',
                    $latitude,
                    $longitude,
                    $accuracy !== null ? ' (±'.(int) round($accuracy).'m)' : '',
                )
                : 'GPS no disponible';

            $fontSize = max(14, (int) round($width * 0.028));
            $padding = (int) round($fontSize * 0.7);
            $lineHeight = (int) round($fontSize * 1.35);
            $textBlockHeight = $padding * 2 + $lineHeight * 2;

            // Al re-sellar, tapar por completo la franja anterior (opaca y un poco más alta).
            $stripHeight = (int) max($textBlockHeight * 1.25, round($height * 0.12));
            $stripTop = $height - $stripHeight;
            $textTop = $height - $textBlockHeight;

            $black = imagecolorallocate($image, 0, 0, 0);
            imagefilledrectangle($image, 0, $stripTop, $width - 1, $height - 1, $black);

            $white = imagecolorallocate($image, 255, 255, 255);
            $font = self::fontPath();
            $boldFont = self::boldFontPath() ?? $font;

            if ($boldFont !== null && function_exists('imagettftext')) {
                $y1 = self::textBaselineY($boldFont, $fontSize, $dateLine, $textTop + $padding);
                imagettftext($image, (float) $fontSize, 0, $padding, $y1, $white, $boldFont, $dateLine);

                $regularSize = max(12, $fontSize - 1);
                $y2 = self::textBaselineY($font, $regularSize, $gpsLine, $textTop + $padding + $lineHeight);
                imagettftext($image, (float) $regularSize, 0, $padding, $y2, $white, $font, $gpsLine);
            } else {
                imagestring($image, 5, $padding, $textTop + $padding, $dateLine, $white);
                imagestring($image, 4, $padding, $textTop + $padding + $lineHeight, $gpsLine, $white);
            }

            $ok = imagejpeg($image, $absolutePath, 72);
            imagedestroy($image);

            return $ok;
        } finally {
            if (is_string($previous) && $previous !== '') {
                @ini_set('memory_limit', $previous);
            }
        }
    }

    private static function fontPath(): ?string
    {
        return self::firstExistingFile([
            public_path('fonts/certificates/Roboto-Regular.ttf'),
            base_path('public/fonts/certificates/Roboto-Regular.ttf'),
            storage_path('fonts/roboto_normal_6cb33f171cdd41e8ecabc22de2232f6f.ttf'),
        ]);
    }

    private static function boldFontPath(): ?string
    {
        return self::firstExistingFile([
            storage_path('fonts/roboto_bold_6cb33f171cdd41e8ecabc22de2232f6f.ttf'),
        ]);
    }

    /**
     * @param  list<string>  $paths
     */
    private static function firstExistingFile(array $paths): ?string
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private static function textBaselineY(string $font, int $fontSize, string $text, int $topY): int
    {
        if (! function_exists('imagettfbbox')) {
            return $topY + $fontSize;
        }

        $box = imagettfbbox((float) $fontSize, 0, $font, $text);

        if ($box === false) {
            return $topY + $fontSize;
        }

        $minY = min($box[1], $box[3], $box[5], $box[7]);

        return $topY - (int) $minY;
    }
}