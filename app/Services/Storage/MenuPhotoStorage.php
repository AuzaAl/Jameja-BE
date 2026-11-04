<?php

namespace App\Services\Storage;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class MenuPhotoStorage
{
    public const DIRECTORY = 'menus';

    public function store(UploadedFile $photo, int $menuId): string
    {
        $extension = $photo->guessExtension() ?: $photo->getClientOriginalExtension() ?: 'jpg';
        $filename = Str::uuid()->toString().'.'.$extension;

        $stored = $this->disk()->putFileAs(
            self::DIRECTORY.'/'.$menuId,
            $photo,
            $filename,
        );

        if ($stored === false) {
            throw new RuntimeException('Gagal mengunggah foto menu ke storage cloud.');
        }

        return self::DIRECTORY.'/'.$menuId.'/'.$filename;
    }

    public function delete(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $this->disk()->delete($path);
    }

    public function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return $this->disk()->url($path);
    }

    public function diskName(): string
    {
        return (string) config('filesystems.menu_disk', 's3');
    }

    private function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }
}
