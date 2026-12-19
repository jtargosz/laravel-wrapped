<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Report\JsonRenderer;
use Jtargosz\Wrapped\Sections\NpmSecuritySection;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\SectionStatus;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\Support\Locks;
use Jtargosz\Wrapped\Tests\TestCase;

final class NpmSecuritySectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
        $this->fakeOsv();
    }

    public function test_tinycolor_4_1_1_in_march_is_a_private_critical_finding(): void
    {
        $repository = $this->repository();
        $repository->write('package-lock.json', Locks::npm(['node_modules/vite' => '7.1.10']));
        $repository->commit('Start', '2026-01-10T10:00:00+01:00');
        $repository->write('package-lock.json', Locks::npm(['node_modules/vite' => '7.1.10', 'node_modules/@ctrl/tinycolor' => '4.1.1']));
        $repository->commit('Add tinycolor', '2026-03-04T10:00:00+01:00');
        $repository->write('package-lock.json', Locks::npm(['node_modules/vite' => '7.1.10', 'node_modules/@ctrl/tinycolor' => '4.1.0']));
        $repository->commit('Pin tinycolor', '2026-03-18T10:00:00+01:00');

        $result = $this->section($repository);
        $malicious = $result->data['malicious'];

        $this->assertSame(SectionStatus::Ok, $result->status);
        $this->assertCount(1, $malicious);
        $this->assertSame('2026-03-04', $malicious[0]['start']);
        $this->assertSame('2026-03-18', $malicious[0]['end']);
        $this->assertSame('critical', $malicious[0]['advisory']['severity']);
        $this->assertSame(1, $result->data['summary']['malicious']);
        $this->assertSame([], $result->data['exposures']);

        $story = $this->story($result);
        $slide = $story->slide('malicious');
        $this->assertNotNull($slide);
        $this->assertFalse($slide->isPublic());
        $this->assertSame('@ctrl/tinycolor 4.1.1 was in package-lock.json from 4 Mar 2026 to 18 Mar 2026 and is known malware (MAL-2025-47141).', $slide->lines[0]);
        $this->assertSame('First follow the steps on the "Malicious package" slide.', $story->slide('resolutions')?->lines[0]);

        // Nothing public says a word about it, not even "0 malicious".
        $public = $this->story($result, true);
        $this->assertNull($public->slide('supply-chain'));

        foreach ($public->slides as $card) {
            foreach (CardFormat::cases() as $format) {
                $svg = $this->app->make(CardRenderer::class)->render($public, $card, $format);
                $this->assertStringNotContainsString('tinycolor', $svg);
                $this->assertStringNotContainsString('alicious', $svg);
            }
        }

        $this->assertStringNotContainsString('tinycolor', (new JsonRenderer)->render($public, new Snapshot('t', 't', [])));
    }

    public function test_a_clean_lock_is_public_good_news(): void
    {
        $packages = [];

        foreach (range(1, 1240) as $i) {
            $packages['node_modules/pkg-'.$i] = '1.0.0';
        }

        $repository = $this->repository();
        $repository->write('package-lock.json', Locks::npm($packages));
        $repository->commit('Start', '2026-01-10T10:00:00+01:00');

        $result = $this->section($repository);
        $story = $this->story($result, true);
        $slide = $story->slide('supply-chain');

        $this->assertSame(1240, $result->data['versions']);
        $this->assertNotNull($slide);
        $this->assertTrue($slide->isPublic());
        $this->assertSame('1,240', $slide->headline);
        $this->assertSame(['1,240 npm versions checked on OSV.dev, 0 malicious.', 'Official registries only.'], $slide->lines);
    }

    public function test_lodash_4_17_20_patched_and_vite_still_open(): void
    {
        $repository = $this->repository();
        $repository->write('package-lock.json', Locks::npm(['node_modules/lodash' => '4.17.20', 'node_modules/vite' => '7.1.11']));
        $repository->commit('Start', '2026-01-10T10:00:00+01:00');
        $repository->write('package-lock.json', Locks::npm(['node_modules/lodash' => '4.18.0', 'node_modules/vite' => '7.1.11']));
        $repository->commit('npm update lodash', '2026-04-10T10:00:00+02:00');

        $result = $this->section($repository);
        $lodash = array_values(array_filter($result->data['exposures'], static fn (array $exposure): bool => $exposure['package'] === 'lodash'));

        $this->assertCount(4, $lodash);

        foreach ($lodash as $exposure) {
            $this->assertNotSame(ExposureCalculator::OPEN, $exposure['status'], $exposure['advisory']['id']);
        }

        $story = $this->story($result);
        $open = $story->slide('security-open');
        $resolutions = $story->slide('resolutions');

        $this->assertNotNull($open);
        $this->assertStringContainsString('vite 7.1.11: ', implode("\n", $open->lines));
        $this->assertNotNull($resolutions);
        $this->assertContains('Then check with: npm audit', $resolutions->lines);
        $this->assertContains('For packages that other packages pull in: npm audit fix', $resolutions->lines);
        $this->assertMatchesRegularExpression('/^Update vite to 7\.\d+\.\d+ or later: npm update vite$/m', implode("\n", $resolutions->lines));

        $patched = $this->story($result, true)->slide('security-patched');
        $this->assertNotNull($patched);
        $this->assertStringStartsWith('4 known vulnerabilities in npm packages were patched', $patched->lines[0]);
    }

    public function test_npm_signals(): void
    {
        $repository = $this->repository();
        $repository->write('package-lock.json', Locks::npm(['node_modules/vite' => '7.1.10']));
        $repository->commit('Start', '2026-01-10T10:00:00+01:00');

        $lock = json_decode(Locks::npm(['node_modules/vite' => '7.1.10', 'node_modules/esbuild' => '0.25.0', 'node_modules/fork' => '1.0.0', 'node_modules/mirror' => '2.0.0']), true);
        $lock['packages']['node_modules/esbuild']['hasInstallScript'] = true;
        $lock['packages']['node_modules/fork']['resolved'] = 'git+ssh://git@github.com/acme/fork.git#abc';
        unset($lock['packages']['node_modules/fork']['integrity']);
        unset($lock['packages']['node_modules/mirror']['integrity']);
        $repository->write('package-lock.json', (string) json_encode($lock));
        $repository->commit('More packages', '2026-05-04T10:00:00+02:00');

        $result = $this->section($repository);

        $this->assertSame([
            ['type' => 'install-script', 'package' => 'esbuild', 'version' => '0.25.0', 'date' => '2026-05-04'],
            ['type' => 'source', 'package' => 'fork', 'version' => '1.0.0', 'host' => 'git+ssh'],
            ['type' => 'no-integrity', 'package' => 'mirror', 'version' => '2.0.0'],
        ], $result->data['signals']);

        $story = $this->story($result);
        $this->assertSame([
            'npm package esbuild 0.25.0 runs an install script; it came in on 4 May 2026.',
            'npm package fork 1.0.0 comes from git+ssh, not the npm registry.',
            'npm package mirror 2.0.0 has no integrity hash in package-lock.json.',
        ], $story->slide('supply-chain-review')?->lines);

        // A package from outside the registry: still "0 malicious", but not "official registries only".
        $this->assertSame(['4 npm versions checked on OSV.dev, 0 malicious.'], $this->story($result, true)->slide('supply-chain')?->lines);
    }

    public function test_offline_without_saved_answers_claims_nothing(): void
    {
        $repository = $this->repository();
        $repository->write('package-lock.json', Locks::npm(['node_modules/vite' => '7.1.10']));
        $repository->commit('Start', '2026-01-10T10:00:00+01:00');

        $result = $this->section($repository, true);

        $this->assertSame(SectionStatus::Partial, $result->status);
        $this->assertSame('osv-unchecked', $result->notes[0]['code']);
        $this->assertNull($this->story($result, true)->slide('supply-chain'));
    }

    private function section(GitRepoBuilder $repository, bool $offline = false): SectionResult
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $this->app->instance(Git::class, $git);
        $clock = FixedClock::at('2026-12-15 10:00:00');
        $period = (new PeriodResolver($clock))->resolve(null);
        $info = (new RepositoryInspector($git))->inspect($repository->root(), new Notes);

        return $this->app->make(NpmSecuritySection::class)->run(new SectionContext($period, $info, $clock, new Snapshot('test', 'test', []), $offline));
    }

    private function story(SectionResult $npm, bool $public = false): Story
    {
        $snapshot = (new Snapshot('test', 'test', ['project' => 'Shop', 'period' => ['from' => '2026-01-01', 'to' => '2026-12-15', 'key' => '2026', 'label' => '2026 so far']]))->withSection($npm);

        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, new Hide, '2026-12-15');
    }
}
