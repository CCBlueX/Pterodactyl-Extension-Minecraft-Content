<?php

declare(strict_types=1);

namespace MinecraftContent\Tests\Unit;

use MinecraftContent\Support\Murmur2;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Murmur2Test extends TestCase
{
    /** @return array<string, array{string, int, int}> */
    public static function hashes(): array
    {
        return [
            'empty' => ['', 1540447798, 1540447798],
            'one byte' => ['a', 626045324, 626045324],
            'two bytes' => ['ab', 1692487918, 1692487918],
            'three bytes' => ['abc', 1621425345, 1621425345],
            'one block' => ['abcd', 3376380438, 3376380438],
            'text' => ['Hello, World!', 613646864, 1961219979],
            'whitespace' => ["line one\nline two\r\n\tindented  spaces", 3564381245, 851151926],
            'binary' => [str_repeat(implode('', array_map(chr(...), range(0, 255))), 3), 3832168824, 137755623],
        ];
    }

    #[DataProvider('hashes')]
    public function test_matches_the_reference_implementation(string $data, int $hash, int $fingerprint): void
    {
        $this->assertSame($hash, Murmur2::hash($data, 1));
        $this->assertSame($fingerprint, Murmur2::curseForge($data));
    }

    public function test_matches_across_chunk_boundaries_and_streams(): void
    {
        $reference = static function (string $input): int {
            $clean = str_replace(["\t", "\n", "\r", ' '], '', $input);
            $len = mb_strlen($clean, '8bit');
            $h = (1 ^ $len) & 0xFFFFFFFF;
            $mul = static fn (int $a, int $b): int => ((($a & 0xFFFF) * $b) + ((((($a >> 16) & 0xFFFF) * $b) & 0xFFFF) << 16)) & 0xFFFFFFFF;

            for ($i = 0; $i + 4 <= $len; $i += 4) {
                $k = unpack('V', mb_substr($clean, $i, 4, '8bit'))[1];
                $k = $mul($k, 0x5BD1E995);
                $k ^= $k >> 24;
                $k = $mul($k, 0x5BD1E995);
                $h = $mul($h, 0x5BD1E995) ^ $k;
            }

            $tail = mb_substr($clean, $len - ($len % 4), null, '8bit');
            switch (mb_strlen($tail, '8bit')) {
                case 3:
                    $h ^= ord($tail[2]) << 16;
                    // no break
                case 2:
                    $h ^= ord($tail[1]) << 8;
                    // no break
                case 1:
                    $h ^= ord($tail[0]);
                    $h = $mul($h, 0x5BD1E995);
            }

            $h ^= $h >> 13;
            $h = $mul($h, 0x5BD1E995);

            return ($h ^ ($h >> 15)) & 0xFFFFFFFF;
        };

        $samples = [
            str_repeat('a', 65535),
            str_repeat('b', 65536),
            str_repeat('c', 65537),
            str_repeat("abc \t\r\ndef", 15000).'xy',
            str_repeat(implode('', array_map(chr(...), range(0, 255))), 600).'!',
        ];

        foreach ($samples as $sample) {
            $expected = $reference($sample);
            $this->assertSame($expected, Murmur2::curseForge($sample));

            $temp = tempnam(sys_get_temp_dir(), 'murmur2-test-');
            $this->assertNotFalse($temp);

            try {
                file_put_contents($temp, $sample);
                $this->assertSame($expected, Murmur2::curseForgeFile($temp));
            } finally {
                @unlink($temp);
            }
        }
    }

    public function test_streams_large_file_with_bounded_memory(): void
    {
        $temp = tempnam(sys_get_temp_dir(), 'murmur2-large-');
        $this->assertNotFalse($temp);

        try {
            $handle = fopen($temp, 'wb');
            $this->assertNotFalse($handle);
            $block = str_repeat("A1b2 \n\t\r", 8192);

            for ($i = 0; $i < 320; $i++) {
                fwrite($handle, $block);
            }

            fclose($handle);

            $before = memory_get_usage(true);
            $fingerprint = Murmur2::curseForgeFile($temp);
            $after = memory_get_usage(true);

            $this->assertGreaterThan(0, $fingerprint);
            $this->assertLessThan(8 * 1024 * 1024, $after - $before);
        } finally {
            @unlink($temp);
        }
    }
}
