<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Git\Automation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AutomationTest extends TestCase
{
    #[DataProvider('known')]
    public function test_agents_and_bots_are_recognized(string $name, string $email, string $kind, string $label): void
    {
        $this->assertSame(['kind' => $kind, 'name' => $label], Automation::fromFile()->classify($name, $email));
    }

    /**
     * Signatures copied from real commits (see automation.php).
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function known(): array
    {
        return [
            'Claude Code co-author' => ['Claude Opus 5.5', 'noreply@anthropic.com', Automation::AI_AGENT, 'Claude Code'],
            'Claude GitHub app' => ['claude[bot]', '209825114+claude[bot]@users.noreply.github.com', Automation::AI_AGENT, 'Claude Code'],
            'Cursor co-author' => ['Cursor', 'cursoragent@cursor.com', Automation::AI_AGENT, 'Cursor'],
            'Copilot coding agent' => ['copilot-swe-agent[bot]', '198982749+Copilot@users.noreply.github.com', Automation::AI_AGENT, 'GitHub Copilot'],
            'Copilot co-author' => ['Copilot', '223556219+Copilot@users.noreply.github.com', Automation::AI_AGENT, 'GitHub Copilot'],
            'Codex co-author' => ['Codex', 'noreply@openai.com', Automation::AI_AGENT, 'OpenAI Codex'],
            'Aider co-author' => ['aider', 'noreply@aider.chat', Automation::AI_AGENT, 'Aider'],
            'Jules' => ['google-labs-jules[bot]', '161369871+google-labs-jules[bot]@users.noreply.github.com', Automation::AI_AGENT, 'Jules'],
            'Devin' => ['devin-ai-integration[bot]', '158243242+devin-ai-integration[bot]@users.noreply.github.com', Automation::AI_AGENT, 'Devin'],
            'Devin by name only' => ['Devin AI', '158243242+devin-ai-integration[bot]@users.noreply.github.com', Automation::AI_AGENT, 'Devin'],
            'Dependabot' => ['dependabot[bot]', '49699333+dependabot[bot]@users.noreply.github.com', Automation::DEPENDENCY_BOT, 'Dependabot'],
            'Renovate' => ['renovate[bot]', '29139614+renovate[bot]@users.noreply.github.com', Automation::DEPENDENCY_BOT, 'Renovate'],
            'Laravel Shift' => ['Shift', 'shift@laravelshift.com', Automation::DEPENDENCY_BOT, 'Laravel Shift'],
            'GitHub Actions' => ['github-actions[bot]', '41898282+github-actions[bot]@users.noreply.github.com', Automation::CI_BOT, 'GitHub Actions'],
            'any other app' => ['imgbot[bot]', '31301654+imgbot[bot]@users.noreply.github.com', Automation::CI_BOT, 'imgbot'],
        ];
    }

    #[DataProvider('people')]
    public function test_people_are_not_bots(string $name, string $email): void
    {
        $this->assertNull(Automation::fromFile()->classify($name, $email));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function people(): array
    {
        return [
            'a person called Claude' => ['Claude Monet', 'claude@monet.fr'],
            'a person called Devin' => ['Devin Smith', 'devin@example.com'],
            'someone at Anthropic' => ['Jane Doe', 'jane@anthropic.com'],
            'a person with a GitHub noreply address' => ['Ada', '1234+ada@users.noreply.github.com'],
            'a person named Copilot' => ['Copilot Fan', 'copilot@example.com'],
        ];
    }

    public function test_agents_of_a_commit_come_from_the_author_and_trailers(): void
    {
        $automation = Automation::fromFile();

        $agents = $automation->agentsOf('Ada', 'ada@example.com', [
            ['name' => 'Claude Opus 5.5', 'email' => 'noreply@anthropic.com'],
            ['name' => 'Bob', 'email' => 'bob@example.com'],
            ['name' => 'Claude', 'email' => 'noreply@anthropic.com'],
            ['name' => 'Cursor', 'email' => 'cursoragent@cursor.com'],
        ]);

        $this->assertSame(['Claude Code', 'Cursor'], $agents);
        $this->assertSame(['GitHub Copilot'], $automation->agentsOf('copilot-swe-agent[bot]', '198982749+copilot@users.noreply.github.com', []));
        $this->assertSame([], $automation->agentsOf('dependabot[bot]', '49699333+dependabot[bot]@users.noreply.github.com', []));
    }

    public function test_data_file_has_a_verification_date(): void
    {
        $data = require __DIR__.'/../../resources/data/automation.php';

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $data['verified_at']);
    }
}
