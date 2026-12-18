<?php

namespace App\Services;

use GdImage;
use Throwable;

// Optimiza imagenes de productos para documentos PDF.
class PdfImageOptimizer
{
    // Prepara una imagen de producto para insertarla en el PDF.
    public function optimizeProduct(string $dataUri): string
    {
        if (
            !config('pdf_optimization.enabled', true)
            || !extension_loaded('gd')
        ) {
            return $dataUri;
        }

        $source = null;
        $target = null;

        try {
            // Admitir únicamente imágenes rasterizadas en Base64.
            if (!preg_match(
                '#^data:image/(jpeg|jpg|png|webp|avif|gif);base64,#i',
                $dataUri,
                $matches
            )) {
                return $dataUri;
            }

            $maxBytes = (int) config(
                'pdf_optimization.limits.max_input_bytes',
                15 * 1024 * 1024
            );

            if (strlen($dataUri) > ($maxBytes * 4 / 3) + 128) {
                return $dataUri;
            }

            $base64 = substr($dataUri, strlen($matches[0]));
            $binary = base64_decode($base64, true);

            if (
                $binary === false
                || strlen($binary) > $maxBytes
            ) {
                return $dataUri;
            }

            $info = @getimagesizefromstring($binary);

            if ($info === false) {
                return $dataUri;
            }

            $width = (int) $info[0];
            $height = (int) $info[1];

            $maxPixels = (int) config(
                'pdf_optimization.limits.max_pixels',
                16_000_000
            );

            if (
                $width <= 0
                || $height <= 0
                || ($width * $height) > $maxPixels
            ) {
                return $dataUri;
            }

            $maxWidth = max(1, (int) config(
                'pdf_optimization.products.max_width',
                180
            ));

            $maxHeight = max(1, (int) config(
                'pdf_optimization.products.max_height',
                180
            ));

            // Mantener proporciones y evitar ampliar imágenes.
            $scale = min(
                $maxWidth / $width,
                $maxHeight / $height,
                1
            );

            $newWidth = max(1, (int) round($width * $scale));
            $newHeight = max(1, (int) round($height * $scale));

            $source = @imagecreatefromstring($binary);

            if (!$source instanceof GdImage) {
                return $dataUri;
            }

            $target = imagecreatetruecolor(
                $newWidth,
                $newHeight
            );

            if (!$target instanceof GdImage) {
                return $dataUri;
            }

            // Conservar transparencia de la imagen.
            imagealphablending($target, false);
            imagesavealpha($target, true);

            $transparent = imagecolorallocatealpha(
                $target,
                0,
                0,
                0,
                127
            );

            imagefill($target, 0, 0, $transparent);

            $resampled = imagecopyresampled(
                $target,
                $source,
                0,
                0,
                0,
                0,
                $newWidth,
                $newHeight,
                $width,
                $height
            );

            if (!$resampled) {
                return $dataUri;
            }

            $hasTransparency = $this->hasTransparency($target);

            // PNG para transparencia; JPEG para imágenes opacas.
            $mime = $hasTransparency
                ? 'image/png'
                : 'image/jpeg';

            $bufferLevel = ob_get_level();

            ob_start();

            try {
                if ($hasTransparency) {
                    $success = imagepng(
                        $target,
                        null,
                        max(0, min(9, (int) config(
                            'pdf_optimization.products.png_compression',
                            9
                        )))
                    );
                } else {
                    $success = imagejpeg(
                        $target,
                        null,
                        max(1, min(100, (int) config(
                            'pdf_optimization.products.jpeg_quality',
                            85
                        )))
                    );
                }

                $optimized = ob_get_contents();
            } finally {
                while (ob_get_level() > $bufferLevel) {
                    ob_end_clean();
                }
            }

            if (!$success || !$optimized) {
                return $dataUri;
            }

            // No aumentar el peso de imágenes ya optimizadas.
            if (
                strlen($optimized) >= strlen($binary)
                && in_array(
                    $info['mime'] ?? '',
                    ['image/jpeg', 'image/png'],
                    true
                )
            ) {
                return $dataUri;
            }

            return 'data:' . $mime . ';base64,'
                . base64_encode($optimized);
        } catch (Throwable $e) {
            // Un fallo de optimización no debe impedir la exportación.
            return $dataUri;
        } finally {
            if ($source instanceof GdImage) {
                imagedestroy($source);
            }

            if ($target instanceof GdImage) {
                imagedestroy($target);
            }
        }
    }

    private function hasTransparency(GdImage $image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgba = imagecolorat($image, $x, $y);

                $alpha = ($rgba >> 24) & 0x7F;

                if ($alpha > 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
