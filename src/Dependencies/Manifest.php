<?php

namespace Jtargosz\Wrapped\Dependencies;

/**
 * The direct dependencies a project asks for in composer.json or package.json.
 */
final class Manifest
{
    /**
     * @return array{packages: array<string, array{constraint: string, dev: bool}>, php: string|null, platformPhp: string|null}|null
     */
    public static function composer(string $content): ?array
    {
        $data = json_decode($content, true);

        if (! is_array($data)) {
            return null;
        }

        $packages = [];

        foreach (['require' => false, 'require-dev' => true] as $key => $dev) {
            foreach (is_array($data[$key] ?? null) ? $data[$key] : [] as $name => $constraint) {
                $name = strtolower((string) $name);

                // php, ext-* and lib-* are the platform, not packages.
                if (! str_contains($name, '/')) {
                    continue;
                }

                $packages[$name] = ['constraint' => is_string($constraint) ? $constraint : '', 'dev' => $dev];
            }
        }

        ksort($packages);
        $platform = $data['config']['platform']['php'] ?? null;

        return [
            'packages' => $packages,
            'php' => is_string($data['require']['php'] ?? null) ? $data['require']['php'] : null,
            'platformPhp' => is_string($platform) ? $platform : null,
        ];
    }

    /**
     * @return array{packages: array<string, array{constraint: string, dev: bool}>}|null
     */
    public static function npm(string $content): ?array
    {
        $data = json_decode($content, true);

        if (! is_array($data)) {
            return null;
        }

        $packages = [];

        foreach (['dependencies' => false, 'devDependencies' => true] as $key => $dev) {
            foreach (is_array($data[$key] ?? null) ? $data[$key] : [] as $name => $constraint) {
                $packages[(string) $name] = ['constraint' => is_string($constraint) ? $constraint : '', 'dev' => $dev];
            }
        }

        ksort($packages);

        return ['packages' => $packages];
    }
}
