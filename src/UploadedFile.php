<?php

declare(strict_types=1);

namespace Pipe;

use RuntimeException;

/**
 * One file from a multipart upload.
 *
 * clientName() and clientType() come from the browser and must not be trusted:
 * never use them as a filesystem path, and check the content yourself if the type matters.
 */
final class UploadedFile
{
    public function __construct(
        private string $clientName,
        private string $clientType,
        private string $tmpPath,
        private int $error,
        private int $size,
    ) {
    }

    /** @param array{name?: mixed, type?: mixed, tmp_name?: mixed, error?: mixed, size?: mixed} $spec one $_FILES entry */
    public static function fromSpec(array $spec): self
    {
        return new self(
            (string) ($spec['name'] ?? ''),
            (string) ($spec['type'] ?? ''),
            (string) ($spec['tmp_name'] ?? ''),
            (int) ($spec['error'] ?? UPLOAD_ERR_NO_FILE),
            (int) ($spec['size'] ?? 0),
        );
    }

    /** True when PHP accepted the upload without error. */
    public function ok(): bool
    {
        return $this->error === UPLOAD_ERR_OK;
    }

    /** One of PHP's UPLOAD_ERR_* constants. */
    public function error(): int
    {
        return $this->error;
    }

    public function size(): int
    {
        return $this->size;
    }

    /** Base name sent by the client, with any directory part removed. Untrusted. */
    public function clientName(): string
    {
        return basename(str_replace('\\', '/', $this->clientName));
    }

    /** MIME type sent by the client. Untrusted. */
    public function clientType(): string
    {
        return $this->clientType;
    }

    /** Temporary path PHP stored the upload at. */
    public function path(): string
    {
        return $this->tmpPath;
    }

    /**
     * Move the upload to $destination using move_uploaded_file(), which refuses
     * anything PHP did not receive as an upload in this request.
     *
     * @throws RuntimeException when the upload failed or cannot be moved
     */
    public function moveTo(string $destination): void
    {
        if (!$this->ok()) {
            throw new RuntimeException("Upload failed with error code {$this->error}.");
        }
        if (!move_uploaded_file($this->tmpPath, $destination)) {
            throw new RuntimeException('The uploaded file could not be moved.');
        }
    }
}
