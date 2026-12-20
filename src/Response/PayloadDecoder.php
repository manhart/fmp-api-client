<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Alexander Manhart IT
// SPDX-License-Identifier: MIT

namespace Manhart\Fmp\Response;

use Manhart\Fmp\Exception\ResponseException;

/** Decode FMP JSON/CSV while rejecting provider error messages and unexpected HTML/XML. */
final class PayloadDecoder
{
    /**
     * Preserve JSON object/list shape; CSV becomes associative rows with string values.
     * Empty bodies yield an empty array. Scalar conversion belongs to response getters.
     *
     * @throws \JsonException If a JSON body cannot be decoded.
     * @throws ResponseException For provider errors or invalid/non-CSV text payloads.
     */
    public static function decode(string $payload): array
    {
        $trimmed = ltrim($payload, " \t\r\n");
        if (str_starts_with($trimmed, "\xEF\xBB\xBF")) {
            $trimmed = ltrim(substr($trimmed, 3), " \t\r\n");
        }
        if ($trimmed === '') {
            return [];
        }
        if ($trimmed[0] === '[' || $trimmed[0] === '{') {
            $data = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            self::throwApiErrors($data);
            return $data;
        }
        if (self::isTextApiError($payload)) {
            throw new ResponseException(substr($trimmed, 0, strcspn($trimmed, "\r\n")));
        }
        if ($trimmed[0] === '<') {
            throw new ResponseException('Unexpected HTML/XML response.');
        }

        $stream = fopen('php://temp/maxmemory:8388608', 'w+b');
        if ($stream === false) {
            throw new ResponseException('Unable to allocate CSV parser stream.');
        }
        try {
            fwrite($stream, $trimmed);
            rewind($stream);
            return iterator_to_array(self::csvRows($stream, str_contains($trimmed, ',')), false);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Iterate a CSV file without retaining its body or previous rows in memory.
     * Provider errors and JSON/HTML responses are rejected rather than treated as headers.
     * @return \Generator<int, array<string, string|null>>
     * @throws ResponseException For unreadable files, provider errors or malformed CSV.
     */
    public static function iterateCsv(string $file): \Generator
    {
        if (!is_file($file) || !is_readable($file)) throw new ResponseException('CSV file is missing or unreadable.');
        $stream = fopen($file, 'rb');
        if ($stream === false) throw new ResponseException('Cannot open CSV file.');
        try {
            $prefix = fread($stream, 8192);
            $trimmed = ltrim($prefix, " \t\r\n");
            if (str_starts_with($trimmed, "\xEF\xBB\xBF")) $trimmed = ltrim(substr($trimmed, 3), " \t\r\n");
            if ($trimmed === '' && feof($stream)) return;
            if (self::isTextApiError($prefix)) throw new ResponseException('FMP returned a text API error instead of CSV.');
            if ($trimmed === '' || in_array($trimmed[0], ['[', '{', '<'], true)) throw new ResponseException('Expected CSV response, received JSON/HTML or an invalid header.');
            fseek($stream, strlen($prefix) - strlen($trimmed));
            yield from self::csvRows($stream, str_contains($trimmed, ','));
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream @return \Generator<int, array<string, string|null>> */
    private static function csvRows(mixed $stream, bool $hasComma): \Generator
    {
        $headers = fgetcsv($stream, separator: ',', enclosure: '"', escape: '');
        if ($headers === false || $headers === [null]) return;
        if (count($headers) === 1 && !$hasComma) throw new ResponseException('Unexpected non-JSON/non-CSV response.');
        if (count(array_unique($headers)) !== count($headers) || in_array('', $headers, true)) throw new ResponseException('Invalid CSV header.');
        while (($row = fgetcsv($stream, separator: ',', enclosure: '"', escape: '')) !== false) {
            if ($row === [null]) continue;
            if (count($row) !== count($headers)) throw new ResponseException('CSV row does not match the header.');
            yield array_combine($headers, $row);
        }
    }

    /** @internal Match known provider text errors using the decoder's whitespace/BOM rules. */
    public static function isTextApiError(string $payload): bool
    {
        return preg_match('/\A[ \t\r\n]*(?:\xEF\xBB\xBF[ \t\r\n]*)?(?:Query Error:|Restricted Endpoint:)/', $payload) === 1;
    }

    public static function throwApiErrors(array $data): void
    {
        if (isset($data['Error Message']) && is_string($data['Error Message'])) {
            throw new ResponseException($data['Error Message']);
        }
        if (isset($data['error'])) {
            $message = $data['message'] ?? $data['error'];
            throw new ResponseException(is_string($message) ? $message : 'FMP returned an API error.');
        }
    }
}
