<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Alexander Manhart IT
// SPDX-License-Identifier: MIT

namespace Manhart\Fmp;

/** An undecoded response stored on disk; the caller owns its lifetime and checks the HTTP status. */
final readonly class FileHttpResponse
{
    public function __construct(
        public string $filePath,
        public int $status,
        public string $contentType,
        public int $receivedBytes,
        public string $sha256,
    ) {}
}
