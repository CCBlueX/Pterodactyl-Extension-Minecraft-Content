<?php

declare(strict_types=1);

namespace MinecraftContent\Sources;

use MinecraftContent\Content\ContentType;
use MinecraftContent\Platform\Platform;
use MinecraftContent\Support\Text;
use Pterodactyl\Services\Extensions\ExtensionSettingsRegistry;
use RuntimeException;

/**
 * CurseForge needs an API key from console.curseforge.com, set in the extension's settings.
 */
final readonly class CurseForge implements Source
{
    private const string API = 'https://api.curseforge.com/v1';

    private const int MINECRAFT = 432;

    private const array CLASSES = ['mod' => 6, 'plugin' => 5, 'modpack' => 4471, 'resourcepack' => 12, 'datapack' => 6945];

    private const int WORLDS = 17;

    private const array LOADERS = ['forge' => 1, 'fabric' => 4, 'quilt' => 5, 'neoforge' => 6];

    private const array SORTS = ['relevance' => 2, 'downloads' => 6, 'updated' => 3, 'newest' => 11, 'follows' => 2];

    private const array RELEASE_TYPES = [1 => 'release', 2 => 'beta', 3 => 'alpha'];

    public function __construct(private ExtensionSettingsRegistry $settings) {}

    /** @return array<string, mixed> */
    public static function searchQuery(ContentType $type, Filters $filters, string $query, string $sort, int $page): array
    {
        $parameters = [
            'gameId' => self::MINECRAFT,
            'classId' => self::CLASSES[$type->value],
            'searchFilter' => $query,
            'sortField' => self::SORTS[$sort] ?? 2,
            'sortOrder' => 'desc',
            'pageSize' => 20,
            'index' => max(0, $page - 1) * 20,
        ];

        if ($filters->version !== null) {
            $parameters['gameVersion'] = $filters->version;
        }

        if (in_array($type, [ContentType::Mod, ContentType::Modpack], true) && isset(self::LOADERS[$filters->loader ?? ''])) {
            $parameters['modLoaderType'] = self::LOADERS[$filters->loader];
        }

        if ($filters->category !== null && ctype_digit($filters->category)) {
            $parameters['categoryId'] = (int) $filters->category;
        }

        return array_filter($parameters, static fn (mixed $value): bool => $value !== '');
    }

    /**
     * @param  array<array-key, mixed>  $categories
     * @return list<array{value: string, label: string}>
     */
    public static function categoryOptions(array $categories): array
    {
        $options = [];

        foreach ($categories as $category) {
            if (is_array($category) && isset($category['id'], $category['name']) && ! ($category['isClass'] ?? false)) {
                $options[] = ['value' => (string) $category['id'], 'label' => (string) $category['name']];
            }
        }

        usort($options, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return $options;
    }

    public function name(): string
    {
        return 'curseforge';
    }

    public function enabled(): bool
    {
        return $this->key() !== '';
    }

    public function supports(ContentType $type, Platform $platform): bool
    {
        return $this->enabled() && $platform->supports($type) && ($type !== ContentType::Plugin || $platform->kind() === 'plugins');
    }

    public function search(ContentType $type, Platform $platform, Filters $filters, string $query, string $sort, int $page): array
    {
        $result = $this->get('/mods/search', self::searchQuery($type, $filters, $query, $sort, $page));

        return [
            'total' => min(10000, (int) ($result['pagination']['totalCount'] ?? 0)),
            'projects' => array_map($this->normalizeProject(...), $result['data'] ?? []),
        ];
    }

    public function filters(ContentType $type, Platform $platform): array
    {
        return [
            'version' => null,
            'loader' => $type === ContentType::Plugin ? 'CurseForge does not tag plugins by server software.' : null,
            'category' => null,
        ];
    }

    public function categories(ContentType $type): array
    {
        return self::categoryOptions($this->get('/categories', ['gameId' => self::MINECRAFT, 'classId' => self::CLASSES[$type->value]])['data'] ?? []);
    }

    public function versions(ContentType $type, Platform $platform, string $project): array
    {
        $parameters = ['pageSize' => 50];

        if ($platform->minecraft !== null && $type !== ContentType::Modpack) {
            $parameters['gameVersion'] = $platform->minecraft;
        }

        if (($loader = $this->loader($type, $platform)) !== null) {
            $parameters['modLoaderType'] = $loader;
        }

        return array_map($this->file(...), $this->get('/mods/'.(int) $project.'/files', $parameters)['data'] ?? []);
    }

    /**
     * Downloadable worlds (maps) for the server's Minecraft version.
     *
     * @return array{total: int, projects: list<array<string, mixed>>}
     */
    public function worlds(Platform $platform, string $query, int $page): array
    {
        $result = $this->get('/mods/search', array_filter([
            'gameId' => self::MINECRAFT,
            'classId' => self::WORLDS,
            'searchFilter' => $query,
            'sortField' => 2,
            'sortOrder' => 'desc',
            'pageSize' => 20,
            'index' => max(0, $page - 1) * 20,
            'gameVersion' => $platform->minecraft ?? '',
        ], static fn (mixed $value): bool => $value !== ''));

        return [
            'total' => min(10000, (int) ($result['pagination']['totalCount'] ?? 0)),
            'projects' => array_map(fn (array $mod): array => $this->normalizeProject($mod) + ['downloadable' => ($mod['allowModDistribution'] ?? null) !== false], $result['data'] ?? []),
        ];
    }

    /** @return list<array<string, mixed>> Newest first; `file` is null when the author does not allow third-party downloads. */
    public function worldFiles(string $project): array
    {
        return array_map($this->file(...), $this->get('/mods/'.(int) $project.'/files', ['pageSize' => 20])['data'] ?? []);
    }

    public function project(string $project): array
    {
        return $this->normalizeProject($this->get('/mods/'.(int) $project)['data'] ?? []);
    }

    public function details(string $project): array
    {
        $data = $this->get('/mods/'.(int) $project)['data'] ?? [];

        return [
            'description' => Text::plain((string) ($this->get('/mods/'.(int) $project.'/description')['data'] ?? $data['summary'] ?? '')),
            'followers' => null,
            'updated' => $data['dateModified'] ?? null,
            'license' => null,
            'categories' => array_values(array_filter(array_column($data['categories'] ?? [], 'name'), is_string(...))),
            'links' => Text::links(['Source code' => $data['links']['sourceUrl'] ?? null, 'Issues' => $data['links']['issuesUrl'] ?? null, 'Wiki' => $data['links']['wikiUrl'] ?? null]),
            'gallery' => Text::gallery(array_map(static fn (array $image): array => [$image['url'] ?? null, $image['title'] ?? ''], $data['screenshots'] ?? [])),
        ];
    }

    /** @return array<string, mixed> */
    public function version(string $project, string $file): array
    {
        return $this->file($this->get('/mods/'.(int) $project.'/files/'.(int) $file)['data'] ?? []);
    }

    /**
     * @param  list<int>  $files
     * @return list<array<string, mixed>>
     */
    public function files(array $files): array
    {
        if ($files === []) {
            return [];
        }

        return array_map($this->file(...), Api::post(self::API.'/mods/files', ['fileIds' => $files], $this->headers())['data'] ?? []);
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, array<string, mixed>> Projects keyed by id.
     */
    public function projects(array $ids): array
    {
        $unique = array_values(array_unique($ids));

        if ($unique === []) {
            return [];
        }

        $projects = [];

        foreach (array_chunk($unique, 100) as $chunk) {
            foreach (Api::post(self::API.'/mods', ['modIds' => $chunk], $this->headers())['data'] ?? [] as $mod) {
                $projects[(string) $mod['id']] = $this->normalizeProject($mod);
            }
        }

        return $projects;
    }

    /**
     * @param  list<int>  $fingerprints
     * @return array<int, array<string, mixed>> Versions keyed by fingerprint.
     */
    public function versionsByFingerprint(array $fingerprints): array
    {
        $unique = array_values(array_unique($fingerprints));

        if ($unique === []) {
            return [];
        }

        $versions = [];

        foreach (array_chunk($unique, 100) as $chunk) {
            $result = Api::post(self::API.'/fingerprints/'.self::MINECRAFT, ['fingerprints' => $chunk], $this->headers());

            foreach ($result['data']['exactMatches'] ?? [] as $match) {
                $versions[(int) $match['file']['fileFingerprint']] = $this->file($match['file']);
            }
        }

        return $versions;
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>
     */
    private function file(array $file): array
    {
        $sha1 = collect($file['hashes'] ?? [])->firstWhere('algo', 1)['value'] ?? null;
        $versions = array_values(array_filter($file['gameVersions'] ?? [], static fn (string $value): bool => preg_match('/^\d/', $value) === 1));
        $loaders = array_values(array_map('mb_strtolower', array_filter($file['gameVersions'] ?? [], static fn (string $value): bool => preg_match('/^\d/', $value) !== 1)));

        return [
            'source' => $this->name(),
            'project' => (string) ($file['modId'] ?? ''),
            'id' => (string) ($file['id'] ?? ''),
            'name' => (string) ($file['displayName'] ?? $file['fileName'] ?? ''),
            'number' => (string) ($file['displayName'] ?? ''),
            'type' => self::RELEASE_TYPES[(int) ($file['releaseType'] ?? 1)] ?? 'release',
            'game_versions' => $versions,
            'loaders' => $loaders,
            'published' => $file['fileDate'] ?? null,
            'server_pack' => isset($file['serverPackFileId']) ? (string) $file['serverPackFileId'] : null,
            'file' => empty($file['downloadUrl']) ? null : [
                'url' => (string) $file['downloadUrl'],
                'name' => (string) $file['fileName'],
                'size' => (int) ($file['fileLength'] ?? 0),
                'sha1' => $sha1,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $mod
     * @return array<string, mixed>
     */
    private function normalizeProject(array $mod): array
    {
        return [
            'source' => $this->name(),
            'id' => (string) ($mod['id'] ?? ''),
            'slug' => (string) ($mod['slug'] ?? ''),
            'name' => (string) ($mod['name'] ?? ''),
            'author' => (string) ($mod['authors'][0]['name'] ?? ''),
            'description' => (string) ($mod['summary'] ?? ''),
            'icon' => $mod['logo']['thumbnailUrl'] ?? null,
            'downloads' => (int) ($mod['downloadCount'] ?? 0),
            'followers' => null,
            'url' => (string) ($mod['links']['websiteUrl'] ?? ''),
        ];
    }

    private function loader(ContentType $type, Platform $platform): ?int
    {
        return $type === ContentType::Mod ? (self::LOADERS[$platform->software] ?? null) : null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<array-key, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        return Api::get(self::API.$path, $query, $this->headers(), ttl: 300);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        $key = $this->key();

        if ($key === '') {
            throw new RuntimeException('CurseForge needs an API key in the extension settings.');
        }

        return ['x-api-key' => $key];
    }

    private function key(): string
    {
        return (string) ($this->settings->get('minecraft-content')?->get('curseforge_api_key') ?? '');
    }
}
