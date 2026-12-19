<?php

namespace Jtargosz\Wrapped\Git;

/**
 * Recognizes AI agents and bots from resources/data/automation.php.
 */
final class Automation
{
    public const AI_AGENT = 'ai_agent';

    public const DEPENDENCY_BOT = 'dependency_bot';

    public const CI_BOT = 'ci_bot';

    private const KINDS = [self::AI_AGENT, self::DEPENDENCY_BOT, self::CI_BOT];

    /**
     * @param  array<string, mixed>  $data  the contents of automation.php
     */
    public function __construct(private array $data) {}

    public static function fromFile(?string $file = null): self
    {
        $data = require $file ?? __DIR__.'/../../resources/data/automation.php';

        return new self(is_array($data) ? $data : []);
    }

    /**
     * @return array{kind: string, name: string}|null
     */
    public function classify(string $name, string $email): ?array
    {
        $name = strtolower(trim($name));
        $email = strtolower(trim($email));

        foreach (self::KINDS as $kind) {
            foreach ($this->entries($kind) as $entry) {
                if ($this->matches($entry, $name, $email)) {
                    return ['kind' => $kind, 'name' => (string) $entry['name']];
                }
            }
        }

        // Any other GitHub app, e.g. "imgbot[bot]".
        if (str_ends_with($name, '[bot]')) {
            return ['kind' => self::CI_BOT, 'name' => substr($name, 0, -5)];
        }

        return null;
    }

    /**
     * The AI agent among a commit's author and co-authors, if any.
     *
     * @param  list<array{name: string, email: string}>  $coAuthors
     * @return list<string> agent names, author first
     */
    public function agentsOf(string $authorName, string $authorEmail, array $coAuthors): array
    {
        $agents = [];
        $people = [['name' => $authorName, 'email' => $authorEmail], ...$coAuthors];

        foreach ($people as $person) {
            $match = $this->classify($person['name'], $person['email']);

            if ($match !== null && $match['kind'] === self::AI_AGENT && ! in_array($match['name'], $agents, true)) {
                $agents[] = $match['name'];
            }
        }

        return $agents;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(string $kind): array
    {
        $entries = $this->data[$kind] ?? [];

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function matches(array $entry, string $name, string $email): bool
    {
        foreach ((array) ($entry['emails'] ?? []) as $candidate) {
            if ($email !== '' && $email === strtolower((string) $candidate)) {
                return true;
            }
        }

        foreach ((array) ($entry['email_patterns'] ?? []) as $pattern) {
            if ($email !== '' && preg_match((string) $pattern, $email) === 1) {
                return true;
            }
        }

        foreach ((array) ($entry['names'] ?? []) as $candidate) {
            if ($name !== '' && $name === strtolower((string) $candidate)) {
                return true;
            }
        }

        return false;
    }
}
