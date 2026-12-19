<?php

namespace Jtargosz\Wrapped\Story;

/**
 * Picks the badges a period earned, from resources/data/badges.php.
 */
final class Badges
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private array $config) {}

    public static function fromFile(?string $file = null): self
    {
        $config = require $file ?? __DIR__.'/../../resources/data/badges.php';

        return new self(is_array($config) ? $config : []);
    }

    /**
     * @param  array<string, float|int>  $metrics  e.g. ['night_share' => 0.31, 'commits' => 120]
     * @return list<array{id: string, name: string, metric: string, value: float|int, score: float}>
     *                                                                                               best first, at most "show"
     */
    public function earned(array $metrics): array
    {
        $earned = [];
        $commits = (int) ($metrics['commits'] ?? 0);

        foreach ((array) ($this->config['badges'] ?? []) as $id => $badge) {
            $metric = (string) ($badge['metric'] ?? '');
            $threshold = (float) ($badge['threshold'] ?? 0);

            if (! isset($metrics[$metric]) || $threshold <= 0) {
                continue;
            }

            $value = $metrics[$metric];

            if ($value < $threshold || $commits < (int) ($badge['min'] ?? 0)) {
                continue;
            }

            $earned[] = [
                'id' => (string) $id,
                'name' => (string) ($badge['name'] ?? $id),
                'metric' => $metric,
                'value' => $value,
                'score' => round($value / $threshold, 4),
            ];
        }

        usort($earned, static fn (array $a, array $b): int => [$b['score'], $a['id']] <=> [$a['score'], $b['id']]);

        return array_slice($earned, 0, (int) ($this->config['show'] ?? 3));
    }
}
