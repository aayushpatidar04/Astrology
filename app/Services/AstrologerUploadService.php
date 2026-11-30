<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AstrologerUploadService
{
    public function store(UploadedFile $file, string $directory): string
    {
        File::ensureDirectoryExists(public_path($directory));

        $filename = Str::uuid().'.'.$file->extension();
        $file->move(public_path($directory), $filename);

        return $directory.'/'.$filename;
    }

    /**
     * @param  array<int, string>  $paths
     */
    public function delete(array $paths): void
    {
        foreach ($paths as $path) {
            $directory = dirname($path);
            $filename = basename($path);

            if (! \in_array($directory, [
                'uploads/astrologer_profile',
                'uploads/documents',
            ], true) || \in_array($filename, ['.', '..'], true)) {
                continue;
            }

            $rootPath = realpath(public_path($directory));
            $absolutePath = realpath(public_path($path));

            if (
                $rootPath !== false
                && $absolutePath !== false
                && str_starts_with($absolutePath, $rootPath.DIRECTORY_SEPARATOR)
                && File::exists($absolutePath)
                && ! File::delete($absolutePath)
            ) {
                Log::warning('Failed to remove an astrologer upload.', [
                    'path' => $path,
                ]);
            }
        }
    }
}
