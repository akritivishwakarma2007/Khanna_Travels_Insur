<?php
/**
 * quotation_app/src/Services/OCR/ImagePreprocessor.php
 * Enforces passport image quality standards using PHP GD and EXIF:
 * - Checks dimensions: rejects width < 980 px with IMAGE_TOO_SMALL error.
 * - Auto-rotates using EXIF orientation metadata (tags 3, 6, 8).
 * - Enhances contrast/brightness.
 * - Crops bottom ~25% (the MRZ zone) with grayscale for OCR enhancement.
 */

declare(strict_types=1);

namespace Services\OCR;

use Exception;

class ImagePreprocessor {
    /**
     * Preprocesses raw passport image buffer.
     * 
     * @param string $buffer Raw binary image data
     * @param string $mime MIME type or file extension
     * @return array [
     *   'processedBuffer' => string,
     *   'mrzCropBuffer'   => ?string,
     *   'width'           => int,
     *   'height'          => int,
     *   'isPdf'           => bool,
     * ]
     * @throws Exception if image is too small
     */
    public static function preprocessPassportImage(string $buffer, string $mime = 'image/jpeg'): array {
        $isPdf = str_contains(strtolower($mime), 'pdf') || substr($buffer, 0, 5) === '%PDF-';
        if ($isPdf) {
            return [
                'processedBuffer' => $buffer,
                'mrzCropBuffer'   => null,
                'width'           => 0,
                'height'          => 0,
                'isPdf'           => true,
            ];
        }

        if (!function_exists('imagecreatefromstring')) {
            // If GD is unavailable, pass-through
            return [
                'processedBuffer' => $buffer,
                'mrzCropBuffer'   => null,
                'width'           => 0,
                'height'          => 0,
                'isPdf'           => false,
            ];
        }

        $img = @imagecreatefromstring($buffer);
        if (!$img) {
            return [
                'processedBuffer' => $buffer,
                'mrzCropBuffer'   => null,
                'width'           => 0,
                'height'          => 0,
                'isPdf'           => false,
            ];
        }

        $width = imagesx($img);
        $height = imagesy($img);

        // Enforce Rule 5: Reject images under 980 px wide
        if ($width > 0 && $width < 980) {
            imagedestroy($img);
            $err = new Exception('Image is too small. Upload a clearer photo or a 300 DPI scan.', 400);
            throw $err;
        }

        // Auto-rotate based on EXIF orientation if available
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($buffer));
            if (!empty($exif['Orientation'])) {
                $orientation = (int)$exif['Orientation'];
                switch ($orientation) {
                    case 3:
                        $rotated = imagerotate($img, 180, 0);
                        if ($rotated !== false) {
                            imagedestroy($img);
                            $img = $rotated;
                        }
                        break;
                    case 6: // 90 CW (imagerotate is CCW, so 270 or -90)
                        $rotated = imagerotate($img, -90, 0);
                        if ($rotated !== false) {
                            imagedestroy($img);
                            $img = $rotated;
                            $temp = $width;
                            $width = $height;
                            $height = $temp;
                        }
                        break;
                    case 8: // 90 CCW
                        $rotated = imagerotate($img, 90, 0);
                        if ($rotated !== false) {
                            imagedestroy($img);
                            $img = $rotated;
                            $temp = $width;
                            $width = $height;
                            $height = $temp;
                        }
                        break;
                }
            }
        }

        // Boost contrast / brightness slightly for clarity
        if (function_exists('imagefilter')) {
            // In GD, negative contrast values increase contrast (-10 to -25)
            @imagefilter($img, IMG_FILTER_CONTRAST, -15);
            @imagefilter($img, IMG_FILTER_BRIGHTNESS, 5);
        }

        // Output processed image
        ob_start();
        imagejpeg($img, null, 92);
        $processedBuffer = ob_get_clean();

        // Crop bottom ~25% for MRZ zone
        $mrzCropBuffer = null;
        if ($width > 0 && $height > 0 && function_exists('imagecrop')) {
            $cropHeight = (int)floor($height * 0.25);
            $cropTop = $height - $cropHeight;
            $cropped = imagecrop($img, [
                'x'      => 0,
                'y'      => $cropTop,
                'width'  => $width,
                'height' => $cropHeight,
            ]);

            if ($cropped !== false) {
                if (function_exists('imagefilter')) {
                    @imagefilter($cropped, IMG_FILTER_GRAYSCALE);
                    @imagefilter($cropped, IMG_FILTER_CONTRAST, -25);
                }
                ob_start();
                imagejpeg($cropped, null, 90);
                $mrzCropBuffer = ob_get_clean();
                imagedestroy($cropped);
            }
        }

        imagedestroy($img);

        return [
            'processedBuffer' => $processedBuffer ?: $buffer,
            'mrzCropBuffer'   => $mrzCropBuffer,
            'width'           => $width,
            'height'          => $height,
            'isPdf'           => false,
        ];
    }
}
