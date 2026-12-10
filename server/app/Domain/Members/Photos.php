<?php

namespace App\Domain\Members;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Photos of people (members, those who may collect a child): PNG, JPEG or WebP up to 2 MB, kept on the private disk. */
final class Photos
{
    public static function store(UploadedFile $file, string $folder): string
    {
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$file->getMimeType()] ?? null;
        if ($ext === null || $file->getSize() > 2 * 1024 * 1024 || @getimagesize($file->getRealPath()) === false) {
            throw new MemberException('Choose a PNG, JPEG or WebP photo of up to 2 MB.');
        }

        return $file->storeAs($folder, 'photo-'.Str::uuid7().'.'.$ext, 'local');
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            Storage::disk('local')->delete($path);
        }
    }
}
