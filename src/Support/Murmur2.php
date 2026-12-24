<?php

declare(strict_types=1);

namespace MinecraftContent\Support;

use RuntimeException;

/**
 * The file fingerprint CurseForge uses: MurmurHash2 with seed 1 over the file without whitespace bytes.
 */
final class Murmur2
{
    private const int M = 0x5BD1E995;

    /** Processed in 64 KiB slices so large JARs never allocate multi-megabyte unpack arrays. */
    private const int CHUNK_BYTES = 65536;

    /** @var list<string> */
    private const array WHITESPACE = ["\t", "\n", "\r", ' '];

    public static function curseForge(string $data): int
    {
        $total = mb_strlen($data, '8bit');
        $length = 0;

        for ($offset = 0; $offset < $total; $offset += self::CHUNK_BYTES) {
            $chunk = str_replace(self::WHITESPACE, '', mb_substr($data, $offset, self::CHUNK_BYTES, '8bit'));
            $length += mb_strlen($chunk, '8bit');
        }

        $hash = (1 ^ $length) & 0xFFFFFFFF;
        $carry = '';

        for ($offset = 0; $offset < $total; $offset += self::CHUNK_BYTES) {
            $chunk = $carry.str_replace(self::WHITESPACE, '', mb_substr($data, $offset, self::CHUNK_BYTES, '8bit'));
            [$hash, $carry] = self::mixBlocks($hash, $chunk);
        }

        return self::finish($hash, $carry);
    }

    public static function curseForgeFile(string $path): int
    {
        $stream = fopen($path, 'rb');

        if ($stream === false) {
            throw new RuntimeException('The file could not be opened for hashing.');
        }

        try {
            return self::curseForgeStream($stream);
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    public static function curseForgeStream($stream): int
    {
        rewind($stream);
        $length = 0;

        while (! feof($stream)) {
            $raw = fread($stream, self::CHUNK_BYTES);

            if ($raw === false || $raw === '') {
                break;
            }

            $length += mb_strlen(str_replace(self::WHITESPACE, '', $raw), '8bit');
        }

        rewind($stream);
        $hash = (1 ^ $length) & 0xFFFFFFFF;
        $carry = '';

        while (! feof($stream)) {
            $raw = fread($stream, self::CHUNK_BYTES);

            if ($raw === false || $raw === '') {
                break;
            }

            $chunk = $carry.str_replace(self::WHITESPACE, '', $raw);
            [$hash, $carry] = self::mixBlocks($hash, $chunk);
        }

        return self::finish($hash, $carry);
    }

    public static function hash(string $data, int $seed): int
    {
        $length = mb_strlen($data, '8bit');
        $hash = ($seed ^ $length) & 0xFFFFFFFF;
        $carry = '';

        for ($offset = 0; $offset < $length; $offset += self::CHUNK_BYTES) {
            $chunk = $carry.mb_substr($data, $offset, self::CHUNK_BYTES, '8bit');
            [$hash, $carry] = self::mixBlocks($hash, $chunk);
        }

        return self::finish($hash, $carry);
    }

    /** @return array{0: int, 1: string} */
    private static function mixBlocks(int $hash, string $chunk): array
    {
        $length = mb_strlen($chunk, '8bit');
        $blocks = intdiv($length, 4);

        if ($blocks === 0) {
            return [$hash, $chunk];
        }

        $aligned = $blocks * 4;
        $words = unpack('V*', $aligned === $length ? $chunk : mb_substr($chunk, 0, $aligned, '8bit')) ?: [];

        foreach ($words as $k) {
            $k = self::multiply($k, self::M);
            $k ^= $k >> 24;
            $k = self::multiply($k, self::M);
            $hash = self::multiply($hash, self::M) ^ $k;
        }

        return [$hash, $aligned === $length ? '' : mb_substr($chunk, $aligned, null, '8bit')];
    }

    private static function finish(int $hash, string $tail): int
    {
        switch (mb_strlen($tail, '8bit')) {
            case 3:
                $hash ^= ord($tail[2]) << 16;
                // no break
            case 2:
                $hash ^= ord($tail[1]) << 8;
                // no break
            case 1:
                $hash ^= ord($tail[0]);
                $hash = self::multiply($hash, self::M);
        }

        $hash ^= $hash >> 13;
        $hash = self::multiply($hash, self::M);

        return ($hash ^ ($hash >> 15)) & 0xFFFFFFFF;
    }

    private static function multiply(int $a, int $b): int
    {
        return ((($a & 0xFFFF) * $b) + ((((($a >> 16) & 0xFFFF) * $b) & 0xFFFF) << 16)) & 0xFFFFFFFF;
    }
}
