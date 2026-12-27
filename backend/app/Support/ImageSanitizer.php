<?php

namespace App\Support;

use Throwable;

/**
 * Quita los metadatos (EXIF: ubicación GPS, modelo del móvil, fecha) de una foto subida re-codificándola con GD,
 * respetando la orientación para que el revisor no vea el documento girado. Solo JPEG y PNG; best-effort: si GD no está o
 * la imagen no se puede leer, el archivo queda como llegó (nunca falla la subida por esto).
 */
final class ImageSanitizer
{
    public static function stripMetadata(string $path) : void
    {
        if (! function_exists('imagecreatefromstring') || ! is_file($path)) {
            return;
        }

        try {
            $mime = mime_content_type($path);
            if (! in_array($mime, ['image/jpeg', 'image/png'], true)) {
                return;
            }

            $image = @imagecreatefromstring((string) file_get_contents($path));
            if ($image === false) {
                return;
            }

            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
                $angle = match ($orientation) {
                    3 => 180,
                    6 => -90,
                    8 => 90,
                    default => 0,
                };
                if ($angle !== 0) {
                    $rotated = imagerotate($image, $angle, 0);
                    if ($rotated !== false) {
                        $image = $rotated;
                    }
                }
            }

            $mime === 'image/jpeg' ? imagejpeg($image, $path, 92) : imagepng($image, $path, 6);
        } catch (Throwable) {
            // best-effort
        }
    }
}
