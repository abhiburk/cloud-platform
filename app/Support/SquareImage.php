<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores an uploaded picture as a centred square WebP on the public disk (profile photos, project icons). Re-encoding
 * also drops anything hidden in the upload (EXIF, scripts).
 */
final class SquareImage
{
    /** @return list<mixed> the validation rules for such an upload */
    public static function rules(): array
    {
        return ['required', 'file', 'image', 'mimes:jpeg,png,webp', 'max:2048', 'dimensions:min_width=32,min_height=32,max_width=6000,max_height=6000'];
    }

    /**
     * @param  positive-int  $size  the square's side in pixels
     * @return string the stored path
     */
    public static function store(UploadedFile $file, string $directory, string $field, int $size = 256): string
    {
        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($source === false) {
            throw ValidationException::withMessages([$field => 'This image could not be read. Try a JPEG or PNG.']);
        }
        $side = min(imagesx($source), imagesy($source));
        $square = imagecreatetruecolor($size, $size);
        imagealphablending($square, false);
        imagesavealpha($square, true);
        imagecopyresampled($square, $source, 0, 0, intdiv(imagesx($source) - $side, 2), intdiv(imagesy($source) - $side, 2), $size, $size, $side, $side);
        ob_start();
        imagewebp($square, null, 85);
        $path = trim($directory, '/').'/'.Str::lower(Str::random(24)).'.webp';
        Storage::disk('public')->put($path, (string) ob_get_clean(), 'public');

        return $path;
    }
}
