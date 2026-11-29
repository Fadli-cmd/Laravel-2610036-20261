<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ProfilePhotoService
{
    public function storeAndOptimize(UploadedFile $file, User $user): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('Ekstensi PHP GD belum aktif di server.');
        }

        $rawBinary = file_get_contents($file->getRealPath());
        if ($rawBinary === false) {
            throw new RuntimeException('Gagal membaca file gambar yang diunggah.');
        }

        $sourceImage = @imagecreatefromstring($rawBinary);
        if (! $sourceImage instanceof \GdImage) {
            throw new RuntimeException('Isi file bukan gambar yang valid atau file rusak.');
        }

        $canvas = null;

        try {
            $sourceImage = $this->fixExifOrientation($sourceImage, $file);
            $width = imagesx($sourceImage);
            $height = imagesy($sourceImage);
            $cropSize = min($width, $height);
            $sourceX = (int) floor(($width - $cropSize) / 2);
            $sourceY = (int) floor(($height - $cropSize) / 2);
            $targetSize = min($cropSize, 512);

            $canvas = imagecreatetruecolor($targetSize, $targetSize);
            if (! $canvas instanceof \GdImage) {
                throw new RuntimeException('Gagal menyiapkan foto untuk dioptimasi.');
            }

            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefilledrectangle($canvas, 0, 0, $targetSize, $targetSize, $transparent);

            if (! imagecopyresampled(
                $canvas,
                $sourceImage,
                0,
                0,
                $sourceX,
                $sourceY,
                $targetSize,
                $targetSize,
                $cropSize,
                $cropSize
            )) {
                throw new RuntimeException('Gagal mengoptimasi foto profil.');
            }

            ob_start();
            $extension = function_exists('imagewebp') ? 'webp' : 'jpg';
            $encoded = $extension === 'webp'
                ? imagewebp($canvas, null, 80)
                : imagejpeg($canvas, null, 82);
            $optimizedBinary = ob_get_clean();

            if (! $encoded || $optimizedBinary === false || $optimizedBinary === '') {
                throw new RuntimeException('Gagal mengonversi foto profil di server.');
            }

            $fileName = sprintf(
                'profiles/user_%d_%s.%s',
                $user->id,
                bin2hex(random_bytes(6)),
                $extension
            );

            if (! Storage::disk('public')->put($fileName, $optimizedBinary)) {
                throw new RuntimeException('Gagal menyimpan foto profil di server.');
            }

            return $fileName;
        } finally {
            imagedestroy($sourceImage);
            if ($canvas instanceof \GdImage) {
                imagedestroy($canvas);
            }
        }
    }

    private function fixExifOrientation(\GdImage $image, UploadedFile $file): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $mime = strtolower((string) $file->getMimeType());
        if (! in_array($mime, ['image/jpeg', 'image/jpg'], true)) {
            return $image;
        }

        $exif = @exif_read_data($file->getRealPath());
        $orientation = $exif['Orientation'] ?? 1;
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);
        if (! $rotated instanceof \GdImage) {
            return $image;
        }

        imagedestroy($image);

        return $rotated;
    }
}
