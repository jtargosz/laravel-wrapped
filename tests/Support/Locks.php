<?php

namespace Jtargosz\Wrapped\Tests\Support;

/**
 * Minimal lock and manifest files for tests.
 */
final class Locks
{
    /**
     * @param  array<string, string>  $packages  name => version
     * @param  array<string, string>  $dev
     */
    public static function composer(array $packages, array $dev = []): string
    {
        $entry = static fn (string $name, string $version): array => [
            'name' => $name,
            'version' => $version,
            'source' => ['type' => 'git', 'url' => 'https://github.com/'.$name.'.git', 'reference' => 'abc'],
            'dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/'.$name.'/zipball/abc'],
        ];

        return (string) json_encode([
            'content-hash' => md5(serialize([$packages, $dev])),
            'packages' => array_map($entry, array_keys($packages), array_values($packages)),
            'packages-dev' => array_map($entry, array_keys($dev), array_values($dev)),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * @param  array<string, string>  $require
     * @param  array<string, string>  $requireDev
     */
    public static function composerJson(array $require, array $requireDev = []): string
    {
        return (string) json_encode([
            'name' => 'acme/shop',
            'require' => ['php' => '^8.2'] + $require,
            'require-dev' => $requireDev,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * lockfileVersion 3, as npm 7+ writes it.
     *
     * @param  array<string, string>  $packages  "node_modules/name" path => version
     */
    public static function npm(array $packages): string
    {
        $entries = ['' => ['name' => 'shop']];

        foreach ($packages as $path => $version) {
            $name = substr($path, (int) strrpos($path, 'node_modules/') + 13);
            $entries[$path] = [
                'version' => $version,
                'resolved' => 'https://registry.npmjs.org/'.$name.'/-/'.basename($name).'-'.$version.'.tgz',
                'integrity' => 'sha512-'.base64_encode(md5($name.$version)),
                'dev' => true,
            ];
        }

        return (string) json_encode(['name' => 'shop', 'lockfileVersion' => 3, 'requires' => true, 'packages' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * @param  array<string, string>  $devDependencies
     */
    public static function packageJson(array $devDependencies): string
    {
        return (string) json_encode(['private' => true, 'type' => 'module', 'devDependencies' => $devDependencies], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }
}
