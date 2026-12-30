<?php

namespace App\Services;

use App\Models\AcademyEquipmentProduct;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AcademyEquipmentImageService
{
    public function __construct(
        private AcademyEquipmentAuthorization $access,
        private AuditLogService $audit
    ) {}

    private function inspect(UploadedFile $file): string
    {
        if (
            ! $file->isValid()
            || $file->getSize() === false
            || $file->getSize() > 3145728
        ) {
            throw ValidationException::withMessages([
                'image' => 'Upload an image smaller than 3 MB.',
            ]);
        }

        $info = @getimagesize($file->getPathname());

        $formats = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
        ];

        $mime = [
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_WEBP => 'image/webp',
        ];

        if (
            ! $info
            || ! isset($formats[$info[2]])
            || $file->getMimeType() !== $mime[$info[2]]
            || $info[0] < 1
            || $info[1] < 1
            || $info[0] > 4096
            || $info[1] > 4096
            || $info[0] * $info[1] > 12000000
        ) {
            throw ValidationException::withMessages([
                'image' => 'Use a valid JPG, PNG or WebP image.',
            ]);
        }

        return $formats[$info[2]];
    }

    private function validPath(
        string $path,
        int $org,
        int $product
    ): bool {
        return preg_match(
            '#\Aequipment/'.$org.'/'.$product
            .'/[a-f0-9]{32}\.(jpg|png|webp)\z#',
            $path
        ) === 1;
    }

    public function upload(
        Request $request,
        int $org,
        int $productId,
        UploadedFile $file
    ): void {
        $this->access->authorize(
            $request,
            $org,
            'store.manage-products',
            true
        );

        $extension = $this->inspect($file);

        $disk = Storage::disk('local');

        $directory = 'equipment/'.$org.'/'.$productId;

        $name = str_replace('-', '', (string) Str::uuid())
            .'.'.$extension;

        $path = $directory.'/'.$name;

        try {
            $this->access->write(
                $request,
                $org,
                'store.manage-products',
                true,
                function ($organization, $actor) use (
                    $request,
                    $org,
                    $productId,
                    $file,
                    $disk,
                    $directory,
                    $name,
                    $path
                ) {
                    $product = AcademyEquipmentProduct::forOrganization($org)
                        ->whereKey($productId)
                        ->lockForUpdate()
                        ->firstOrFail();

                    abort_if($product->status === 'archived', 409);

                    $stored = $disk->putFileAs(
                        $directory,
                        $file,
                        $name,
                        ['visibility' => 'private']
                    );

                    if ($stored !== $path) {
                        throw new \RuntimeException('Image storage failed.');
                    }

                    $product->forceFill([
                        'image_path' => $path,
                    ])->saveOrFail();

                    $this->audit->record(
                        module: 'equipment',
                        action: 'product_image_updated',
                        actor: $actor,
                        subject: $product,
                        newValues: [
                            'product_id' => $productId,
                        ],
                        request: $request,
                        organizationId: $org
                    );
                }
            );
        } catch (Throwable $error) {
            try {
                if (
                    ! AcademyEquipmentProduct::forOrganization($org)
                        ->whereKey($productId)
                        ->where('image_path', $path)
                        ->exists()
                ) {
                    $disk->delete($path);
                }
            } catch (Throwable $cleanupError) {
                report($cleanupError);
            }

            throw $error;
        }
    }

    public function response(
        Request $request,
        int $org,
        int $productId
    ) {
        $this->access->authorize(
            $request,
            $org,
            'store.manage-products',
            true
        );

        $product = AcademyEquipmentProduct::forOrganization($org)
            ->whereKey($productId)
            ->firstOrFail();

        $path = (string) $product->image_path;

        abort_unless(
            $this->validPath($path, $org, $productId),
            404
        );

        $disk = Storage::disk('local');

        abort_unless($disk->exists($path), 404);

        $mime = match (pathinfo($path, PATHINFO_EXTENSION)) {
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        };

        return $disk->response(
            $path,
            basename($path),
            [
                'Content-Type' => $mime,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ],
            'inline'
        );
    }
}
