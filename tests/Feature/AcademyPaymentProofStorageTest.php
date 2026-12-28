<?php

namespace Tests\Feature;

use App\Services\AcademyPaymentProofStorage;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AcademyPaymentProofStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    private function proof(): UploadedFile
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aSioAAAAASUVORK5CYII=',
            true
        );

        return UploadedFile::fake()
            ->createWithContent(
                'bank-transfer.png',
                $png
            );
    }

    public function test_proof_is_stored_privately_with_checksum(): void
    {
        $service = app(AcademyPaymentProofStorage::class);

        $result = $service->store(
            10,
            $this->proof()
        );

        $this->assertStringStartsWith(
            'payment-proofs/10/',
            $result['proof_path']
        );

        $this->assertStringEndsWith(
            '.png',
            $result['proof_path']
        );

        $this->assertSame(
            'image/png',
            $result['mime_type']
        );

        $this->assertSame(
            64,
            strlen($result['proof_sha256'])
        );

        Storage::disk('local')->assertExists(
            $result['proof_path']
        );

        Storage::disk('public')->assertMissing(
            $result['proof_path']
        );

        $service->verify(
            10,
            $result['proof_path'],
            $result['proof_sha256']
        );
    }

    public function test_original_filename_is_not_used(): void
    {
        $service = app(AcademyPaymentProofStorage::class);

        $first = $service->store(
            10,
            $this->proof()
        );

        $second = $service->store(
            10,
            $this->proof()
        );

        $this->assertNotSame(
            $first['proof_path'],
            $second['proof_path']
        );

        $this->assertStringNotContainsString(
            'bank-transfer',
            $first['proof_path']
        );
    }

    public function test_html_disguised_as_image_is_rejected(): void
    {
        $this->expectException(DomainException::class);

        app(AcademyPaymentProofStorage::class)->store(
            10,
            UploadedFile::fake()->createWithContent(
                'receipt.png',
                '<html><script>alert(1)</script></html>'
            )
        );
    }

    public function test_svg_payment_proof_is_rejected(): void
    {
        $this->expectException(DomainException::class);

        app(AcademyPaymentProofStorage::class)->store(
            10,
            UploadedFile::fake()->createWithContent(
                'receipt.svg',
                '<svg xmlns="http://www.w3.org/2000/svg"></svg>'
            )
        );
    }

    public function test_oversized_payment_proof_is_rejected(): void
    {
        $this->expectException(DomainException::class);

        app(AcademyPaymentProofStorage::class)->store(
            10,
            UploadedFile::fake()->create(
                'receipt.pdf',
                10241,
                'application/pdf'
            )
        );
    }

    public function test_external_organization_proof_is_rejected(): void
    {
        $service = app(AcademyPaymentProofStorage::class);

        $result = $service->store(
            10,
            $this->proof()
        );

        $this->expectException(DomainException::class);

        $service->verify(
            20,
            $result['proof_path'],
            $result['proof_sha256']
        );
    }

    public function test_path_traversal_is_rejected(): void
    {
        $this->expectException(DomainException::class);

        app(AcademyPaymentProofStorage::class)->verify(
            10,
            'payment-proofs/10/../../.env',
            str_repeat('a', 64)
        );
    }

    public function test_modified_proof_fails_integrity_check(): void
    {
        $service = app(AcademyPaymentProofStorage::class);

        $result = $service->store(
            10,
            $this->proof()
        );

        Storage::disk('local')->put(
            $result['proof_path'],
            'modified content'
        );

        $this->expectException(DomainException::class);

        $service->verify(
            10,
            $result['proof_path'],
            $result['proof_sha256']
        );
    }

    public function test_missing_proof_is_rejected(): void
    {
        $service = app(AcademyPaymentProofStorage::class);

        $result = $service->store(
            10,
            $this->proof()
        );

        Storage::disk('local')->delete(
            $result['proof_path']
        );

        $this->expectException(DomainException::class);

        $service->verify(
            10,
            $result['proof_path'],
            $result['proof_sha256']
        );
    }

    public function test_uncommitted_proof_can_be_cleaned_up(): void
    {
        $service = app(AcademyPaymentProofStorage::class);

        $result = $service->store(
            10,
            $this->proof()
        );

        $service->discardUncommitted(
            10,
            $result['proof_path']
        );

        Storage::disk('local')->assertMissing(
            $result['proof_path']
        );
    }

    public function test_external_proof_cannot_be_discarded(): void
    {
        $service = app(AcademyPaymentProofStorage::class);

        $result = $service->store(
            10,
            $this->proof()
        );

        try {
            $service->discardUncommitted(
                20,
                $result['proof_path']
            );

            $this->fail(
                'External proof deletion should be rejected.'
            );
        } catch (DomainException) {
            Storage::disk('local')->assertExists(
                $result['proof_path']
            );
        }
    }
}
