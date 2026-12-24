<?php

declare(strict_types=1);

namespace MinecraftContent\Content;

use Illuminate\Support\Facades\Cache;
use MinecraftContent\Panel\Panel;
use MinecraftContent\Sources\Sources;
use MinecraftContent\Support\Murmur2;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Recognises files that were uploaded by hand by their hashes, so they can be updated like everything else.
 */
final readonly class Scanner
{
    private const int MAX_FILE_BYTES = 48 * 1024 * 1024;

    private const int TIME_BUDGET_SECONDS = 20;

    public function __construct(private Panel $panel, private Installed $installed, private Installer $installer, private Sources $sources) {}

    /** @return array{recognised: list<string>, unknown: list<string>, remaining: int} */
    public function scan(Server $server, ContentType $type): array
    {
        $key = "ext:mcc:scanned:{$server->uuid}";
        $known = (array) Cache::get($key, []);
        $pending = array_values(array_filter(
            $this->installer->list($server, $type),
            static fn (array $file): bool => ! $file['tracked'] && ! isset($known[$file['path'].':'.$file['size']]),
        ));

        $started = microtime(true);
        $hashes = [];
        $sizes = [];
        $attempted = 0;

        foreach ($pending as $index => $file) {
            if ($attempted > 0 && microtime(true) - $started > self::TIME_BUDGET_SECONDS) {
                break;
            }

            $attempted++;
            $sizes[$file['path']] = $file['size'];
            $result = $file['size'] <= self::MAX_FILE_BYTES
                ? $this->hashFile($server, dirname($file['path']).'/'.$file['file'])
                : ['state' => 'oversized', 'hash' => null];

            if ($result['state'] !== 'error') {
                $hashes[$file['path']] = $result['hash'];
            }

            unset($pending[$index]);
        }

        $recognised = $this->recognise($server, $type, array_filter($hashes));
        $unknown = array_values(array_diff(array_keys($hashes), $recognised));

        foreach ($unknown as $path) {
            $known[$path.':'.$sizes[$path]] = true;
        }

        Cache::put($key, $known, 86400);

        return ['recognised' => $recognised, 'unknown' => $unknown, 'remaining' => count($pending)];
    }

    /** @return array{state: 'ok'|'oversized'|'error', hash: array{sha1: string, fingerprint: int|null}|null} */
    private function hashFile(Server $server, string $path): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'mcc-scan-');

        if ($temp === false) {
            return ['state' => 'error', 'hash' => null];
        }

        try {
            if (! $this->panel->download($server, $path, $temp, self::MAX_FILE_BYTES)) {
                return ['state' => 'oversized', 'hash' => null];
            }

            $sha1 = sha1_file($temp);

            if ($sha1 === false) {
                return ['state' => 'error', 'hash' => null];
            }

            return [
                'state' => 'ok',
                'hash' => [
                    'sha1' => $sha1,
                    'fingerprint' => $this->sources->curseForge->enabled() ? Murmur2::curseForgeFile($temp) : null,
                ],
            ];
        } catch (Throwable $exception) {
            report($exception);

            return ['state' => 'error', 'hash' => null];
        } finally {
            @unlink($temp);
        }
    }

    /**
     * @param  array<string, array{sha1: string, fingerprint: int|null}>  $hashes
     * @return list<string> Paths that were recognised.
     */
    private function recognise(Server $server, ContentType $type, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $matches = [];
        $modrinth = $this->sources->modrinth->versionsByHash(array_values(array_column($hashes, 'sha1')));

        foreach ($hashes as $path => $hash) {
            $version = $modrinth[$hash['sha1']] ?? null;

            if ($version !== null) {
                $matches[$path] = ['source' => 'modrinth', 'version' => $version, 'sha1' => $hash['sha1']];
            }
        }

        $fingerprints = array_filter(array_column(array_diff_key($hashes, $matches), 'fingerprint', 'sha1'));

        if ($fingerprints !== []) {
            $curseForge = $this->sources->curseForge->versionsByFingerprint(array_values($fingerprints));

            foreach (array_diff_key($hashes, $matches) as $path => $hash) {
                $version = $curseForge[$hash['fingerprint'] ?? -1] ?? null;

                if ($version !== null) {
                    $matches[$path] = ['source' => 'curseforge', 'version' => $version, 'sha1' => $hash['sha1']];
                }
            }
        }

        return $this->trackBatch($server, $type, $matches);
    }

    /**
     * @param  array<string, array{source: string, version: array<string, mixed>, sha1: string}>  $matches
     * @return list<string>
     */
    private function trackBatch(Server $server, ContentType $type, array $matches): array
    {
        if ($matches === []) {
            return [];
        }

        $projects = [
            'modrinth' => $this->loadProjects('modrinth', array_values(array_filter(array_map(
                static fn (array $match): ?string => $match['source'] === 'modrinth' ? (string) $match['version']['project'] : null,
                $matches,
            )))),
            'curseforge' => $this->loadProjects('curseforge', array_values(array_filter(array_map(
                static fn (array $match): ?string => $match['source'] === 'curseforge' ? (string) $match['version']['project'] : null,
                $matches,
            )))),
        ];

        $items = [];
        $recognised = [];

        foreach ($matches as $path => $match) {
            $source = $match['source'];
            $projectId = (string) $match['version']['project'];
            $project = $projects[$source][$projectId] ?? $this->loadSingleProject($source, $projectId);

            if ($project === null) {
                continue;
            }

            $items[] = ['sha1' => $match['sha1']] + $this->installer->item($type, $path, $project, $match['version']);
            $recognised[] = $path;
        }

        if ($items !== []) {
            $this->installed->putMany($server, $items);
        }

        return $recognised;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    private function loadProjects(string $source, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        try {
            return $source === 'modrinth'
                ? $this->sources->modrinth->projects($ids)
                : $this->sources->curseForge->projects(array_map(intval(...), $ids));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    private function loadSingleProject(string $source, string $id): ?array
    {
        try {
            return $this->sources->get($source)->project($id);
        } catch (Throwable) {
            return null;
        }
    }
}
