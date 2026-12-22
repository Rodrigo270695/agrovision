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
            $boxHeight = $padding * 2 + $lineHeight * 2;
            $boxY = $height - $boxHeight;

            $bar = imagecolorallocatealpha($image, 0, 0, 0, 90);
            imagefilledrectangle($image, 0, $boxY, $width, $height, $bar);

            $white = imagecolorallocate($image, 255, 255, 255);
            $font = self::fontPath();

            if ($font !== null && function_exists('imagettftext')) {
                imagettftext(
                    $image,
                    (float) $fontSize,
                    0,
                    $padding,
                    $boxY + $padding + $fontSize,
                    $white,
                    $font,
                    $dateLine,
                );
                imagettftext(
                    $image,
                    (float) $fontSize,
                    0,
                    $padding,
                    $boxY + $padding + $lineHeight + $fontSize,
                    $white,
                    $font,
                    $gpsLine,
                );
            } else {
                imagestring($image, 5, $padding, $boxY + $padding, $dateLine, $white);
                imagestring($image, 4, $padding, $boxY + $padding + $lineHeight, $gpsLine, $white);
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
        $candidates = [
            public_path('fonts/certificates/Roboto-Regular.ttf'),
            base_path('public/fonts/certificates/Roboto-Regular.ttf'),
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}