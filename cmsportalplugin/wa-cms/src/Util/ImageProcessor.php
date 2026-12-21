<?php

declare(strict_types=1);

namespace App\Util;

class ImageProcessor
{
    private int $maxDimension;
    private int $quality;

    public function __construct(int $maxDimension = 1600, int $quality = 85)
    {
        $this->maxDimension = $maxDimension;
        $this->quality = $quality;
    }

    /**
     * @return array{name: string, mime: string, base64: string}
     */
    public function process(string $binary, string $mime, string $name): array
    {
        $image = @imagecreatefromstring($binary);
        if ($image === false) {
            throw new \RuntimeException('Unsupported or corrupt image.');
        }

        $image = $this->applyOrientation($image, $binary, $mime);

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, $this->maxDimension / max($width, $height));

        $targetWidth = $scale < 1.0 ? max(1, (int) round($width * $scale)) : $width;
        $targetHeight = $scale < 1.0 ? max(1, (int) round($height * $scale)) : $height;

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, $this->quality);
        $data = (string) ob_get_clean();

        return [
            'name' => $this->safeName($name) . '.jpg',
            'mime' => 'image/jpeg',
            'base64' => base64_encode($data),
        ];
    }

    /**
     * Produce a smaller copy for the vision model only. The original processed
     * image is still uploaded to WooCommerce at full quality; analysis latency
     * and token cost drop because the model does not need a 1600px JPEG.
     *
     * @param array{name?: string, mime?: string, base64?: string} $image
     * @return array{name: string, mime: string, base64: string}
     */
    public function forAnalysis(array $image): array
    {
        $binary = base64_decode((string) ($image['base64'] ?? ''), true);
        if ($binary === false || $binary === '') {
            return [
                'name' => (string) ($image['name'] ?? 'product.jpg'),
                'mime' => (string) ($image['mime'] ?? 'image/jpeg'),
                'base64' => (string) ($image['base64'] ?? ''),
            ];
        }

        $source = @imagecreatefromstring($binary);
        if ($source === false) {
            return [
                'name' => (string) ($image['name'] ?? 'product.jpg'),
                'mime' => (string) ($image['mime'] ?? 'image/jpeg'),
                'base64' => (string) ($image['base64'] ?? ''),
            ];
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1.0, 1024 / max(1, max($width, $height)));

        if ($scale >= 1.0) {
            return [
                'name' => (string) ($image['name'] ?? 'product.jpg'),
                'mime' => (string) ($image['mime'] ?? 'image/jpeg'),
                'base64' => (string) ($image['base64'] ?? ''),
            ];
        }

        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, 78);
        $data = (string) ob_get_clean();

        return [
            'name' => (string) ($image['name'] ?? 'product.jpg'),
            'mime' => 'image/jpeg',
            'base64' => base64_encode($data),
        ];
    }

    private function applyOrientation(\GdImage $image, string $binary, string $mime): \GdImage
    {
        if (!in_array(strtolower($mime), ['image/jpeg', 'image/jpg', 'image/tiff'], true)
            || !function_exists('exif_read_data')) {
            return $image;
        }

        try {
            $exif = @exif_read_data('data://application/octet-stream;base64,' . base64_encode($binary));
        } catch (\Throwable $e) {
            return $image;
        }

        $orientation = (int) ($exif['Orientation'] ?? 0);
        if ($orientation < 2 || $orientation > 8) {
            return $image;
        }

        $rotate = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
        if ($rotate !== 0) {
            $image = imagerotate($image, $rotate, 0);
        } elseif ($orientation === 2) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        return $image;
    }

    private function safeName(string $name): string
    {
        $name = pathinfo($name, PATHINFO_FILENAME);
        $name = preg_replace('/[^a-zA-Z0-9\-_]/', '-', $name);
        $name = trim((string) preg_replace('/-+/', '-', $name), '-');

        return $name !== '' ? $name : 'product';
    }
}