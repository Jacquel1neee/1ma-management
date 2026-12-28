<?php

namespace App\Services;

use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class AcademyPaymentProofStorage
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    private const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'application/pdf' => 'pdf',
    ];

    public function store(
        int $organizationId,
        UploadedFile $file
    ): array {
        if (
            $organizationId <= 0
            || ! $file->isValid()
            || ! $file->getSize()
            || $file->getSize() > self::MAX_BYTES
        ) {
            throw new DomainException(
                'Invalid payment proof or file size exceeds 10 MB.'
            );
        }

        $mime = $file->getMimeType();

        if (! isset(self::TYPES[$mime])) {
            throw new DomainException(
                'Payment proof must be JPG, PNG or PDF.'
            );
        }

        $source = $file->getRealPath();

        if (! $source || ! is_file($source)) {
            throw new DomainException(
                'Payment proof is unavailable.'
            );
        }

        if (str_starts_with($mime, 'image/')) {
            $image = @getimagesize($source);

            if (
                ! $image
                || ($image['mime'] ?? null) !== $mime
                || $image[0] > 12000
                || $image[1] > 12000
                || $image[0] * $image[1] > 40000000
            ) {
                throw new DomainException(
                    'Invalid payment proof image.'
                );
            }
        }

        $hash = hash_file('sha256', $source);

        if ($hash === false) {
            throw new RuntimeException(
                'Unable to calculate payment proof integrity.'
            );
        }

        $directory = 'payment-proofs/'.$organizationId;

        $filename = Str::uuid().'.'.self::TYPES[$mime];

        $path = $directory.'/'.$filename;

        $disk = Storage::disk('local');

        try {
            $stored = $disk->putFileAs(
                $directory,
                $file,
                $filename,
                ['visibility' => 'private']
            );

            if ($stored !== $path) {
                throw new RuntimeException(
                    'Unable to store payment proof.'
                );
            }

            $this->verify(
                $organizationId,
                $path,
                $hash
            );
        } catch (\Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }

        return [
            'proof_path' => $path,
            'proof_sha256' => $hash,
            'mime_type' => $mime,
            'size_bytes' => (int) $file->getSize(),
        ];
    }

    private function assertPath(
        int $organizationId,
        string $path
    ): void {
        if ($organizationId <= 0) {
            throw new DomainException(
                'Invalid payment proof organization.'
            );
        }

        $pattern = '~\Apayment-proofs/'
            .$organizationId
            .'/[a-f0-9]{8}-[a-f0-9]{4}-'
            .'[a-f0-9]{4}-[a-f0-9]{4}-'
            .'[a-f0-9]{12}\.(jpg|png|pdf)\z~';

        if (! preg_match($pattern, $path)) {
            throw new DomainException(
                'Invalid payment proof path.'
            );
        }
    }

    public function verify(
        int $organizationId,
        string $path,
        string $expectedHash
    ): void {
        $this->assertPath(
            $organizationId,
            $path
        );

        if (! preg_match('/\A[a-f0-9]{64}\z/', $expectedHash)) {
            throw new DomainException(
                'Invalid payment proof checksum.'
            );
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($path)) {
            throw new DomainException(
                'Payment proof is unavailable.'
            );
        }

        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException(
                'Unable to read payment proof.'
            );
        }

        try {
            $context = hash_init('sha256');

            $bytes = hash_update_stream(
                $context,
                $stream
            );

            $actualHash = hash_final($context);

            if (
                $bytes <= 0
                || $bytes > self::MAX_BYTES
                || ! hash_equals(
                    $expectedHash,
                    $actualHash
                )
            ) {
                throw new DomainException(
                    'Payment proof integrity check failed.'
                );
            }
        } finally {
            fclose($stream);
        }
    }

    public function discardUncommitted(
        int $organizationId,
        string $path
    ): void {
        $this->assertPath(
            $organizationId,
            $path
        );

        if (! Storage::disk('local')->delete($path)) {
            throw new RuntimeException(
                'Unable to clean up uncommitted payment proof.'
            );
        }
    }
}
