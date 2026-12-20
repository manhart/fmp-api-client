<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Alexander Manhart IT
// SPDX-License-Identifier: MIT

namespace Manhart\Fmp\Tests;

use Manhart\Fmp\Exception\ResponseException;
use Manhart\Fmp\Response\PayloadDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StreamingCsvTest extends TestCase
{
    #[DataProvider('csvCases')]
    public function testFileAndBufferedDecodersAgree(string $csv): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fmp-csv-');
        file_put_contents($file, $csv);
        try {
            self::assertSame(PayloadDecoder::decode($csv), iterator_to_array(PayloadDecoder::iterateCsv($file), false));
        } finally { unlink($file); }
    }

    public static function csvCases(): array
    {
        return [
            [''], ["symbol,name\n"], [" \r\n\xEF\xBB\xBFsymbol,Ａname\nAAA,Company\n"],
            ["symbol,description\r\nAAA,\"first line\nsecond, line\"\r\n\r\nBBB,\"a \"\"quote\"\"\"\n"],
        ];
    }

    #[DataProvider('invalidCases')]
    public function testFileDecoderRejectsErrorsAndMalformedRows(string $body): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fmp-csv-');
        file_put_contents($file, $body);
        try {
            $this->expectException(ResponseException::class);
            iterator_to_array(PayloadDecoder::iterateCsv($file));
        } finally { unlink($file); }
    }

    public static function invalidCases(): array
    {
        return [['Restricted Endpoint: unavailable, contact support'], ['<html>error</html>'], ['{"error":"denied"}'], ["a,a\nx,y\n"], ["a,b\nx,y,z\n"], ['plain text']];
    }

    public function testRecordingHelpersCannotStartLiveFileDownloads(): void
    {
        $folder = sys_get_temp_dir().'/fmp-offline-'.bin2hex(random_bytes(8));
        $cache = new \Manhart\Fmp\Recording\CaptureCache($folder);
        try {
            foreach ([new \Manhart\Fmp\Recording\ReplayClient($cache), new \Manhart\Fmp\Recording\LegacyReplayClient($cache), new \Manhart\Fmp\Recording\RequestPlanner(), new \Manhart\Fmp\Recording\LegacyRequestPlanner()] as $client) {
                try { $client->download('stable/profile', [], "$folder/output"); self::fail('Expected offline refusal.'); }
                catch (\LogicException $exception) { self::assertStringContainsString('unavailable', $exception->getMessage()); }
                self::assertSame(0, $client->getRequests());
                self::assertFileDoesNotExist("$folder/output");
            }
        } finally { rmdir($folder); }
    }

    public function testLargeCsvUnder128MegabyteLimit(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fmp-large-csv-');
        $stream = fopen($file, 'wb');
        fwrite($stream, "symbol,description\n");
        $line = 'AAA,'.str_repeat('x', 1024)."\n";
        for ($i = 0; $i < 150000; ++$i) fwrite($stream, $line);
        fclose($stream);
        $script = 'require $argv[1]; $count=0; foreach (\\Manhart\\Fmp\\Response\\PayloadDecoder::iterateCsv($argv[2]) as $row) ++$count; echo json_encode([$count,memory_get_peak_usage(true)]);';
        try {
            $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script, dirname(__DIR__).'/vendor/autoload.php', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) fclose($pipe);
            self::assertSame(0, proc_close($process), $error);
            [$count, $peak] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(150000, $count);
            self::assertLessThan(16 * 1024 * 1024, $peak);
        } finally { unlink($file); }
    }
}
