<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AcademyLogoImage
{
    public function normalize(UploadedFile $file): string
    {
        $path = $file->getRealPath();

        if (! is_string($path) || ! is_file($path)) {
            $this->invalid();
        }

        $size = filesize($path);

        if ($size === false || $size > 2097152) {
            $this->invalid();
        }

        $info = @getimagesize($path);

        if (
            $info === false
            || $info[2] !== IMAGETYPE_PNG
            || $info[0] < 32
            || $info[1] < 32
            || $info[0] > 2048
            || $info[1] > 2048
        ) {
            $this->invalid();
        }

        $image = @imagecreatefrompng($path);

        if ($image === false) {
            $this->invalid();
        }

        $temporary = tempnam(
            sys_get_temp_dir(),
            '1ma-logo-'
        );

        if ($temporary === false) {
            throw new RuntimeException(
                'Unable to prepare logo image.'
            );
        }

        try {
            chmod($temporary, 0600);

            imagealphablending($image, false);
            imagesavealpha($image, true);

            if (! imagepng($image, $temporary, 6)) {
                throw new RuntimeException(
                    'Logo normalization failed.'
                );
            }

            clearstatcache(true, $temporary);

            $outputSize = filesize($temporary);

            if (
                $outputSize === false
                || $outputSize < 1
                || $outputSize > 8388608
            ) {
                $this->invalid();
            }

            $contents = file_get_contents($temporary);

            if ($contents === false) {
                throw new RuntimeException(
                    'Unable to read normalized logo.'
                );
            }

            return $contents;
        } finally {
            unset($image);

            @unlink($temporary);
        }
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages([
            'logo' => 'Please upload a valid PNG logo.',
        ]);
    }
}
