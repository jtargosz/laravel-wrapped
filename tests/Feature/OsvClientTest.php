<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Jtargosz\Wrapped\Security\Advisory;
use Jtargosz\Wrapped\Security\OsvClient;
use Jtargosz\Wrapped\Tests\TestCase;

final class OsvClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_recorded_lodash_and_tinycolor(): void
    {
        $this->fakeOsv();

        $lookup = $this->osv()->lookup(['lodash' => ['4.17.20'], '@ctrl/tinycolor' => ['4.1.1'], 'left-pad' => ['1.3.0']]);
        $lodash = $this->byId($lookup->advisories['lodash']);
        $tinycolor = $lookup->advisories['@ctrl/tinycolor'][0];

        $this->assertTrue($lookup->complete());
        $this->assertNull($lookup->error);
        $this->assertCount(4, $lodash);
        $this->assertSame('high', $lodash['GHSA-35jh-r3h4-6jhm']->severity);
        $this->assertSame('CVE-2021-23337', $lodash['GHSA-35jh-r3h4-6jhm']->cve);
        $this->assertSame('2021-05-06', $lodash['GHSA-35jh-r3h4-6jhm']->published);
        $this->assertSame('<4.17.21', $lodash['GHSA-35jh-r3h4-6jhm']->affected);
        // MODERATE on GitHub is medium here.
        $this->assertSame('medium', $lodash['GHSA-29mw-wpgm-hmr9']->severity);
        $this->assertFalse($lodash['GHSA-35jh-r3h4-6jhm']->malicious);

        $this->assertSame('MAL-2025-47141', $tinycolor->id);
        $this->assertTrue($tinycolor->malicious);
        $this->assertSame('critical', $tinycolor->severity);
        $this->assertSame('GHSA-qjqf-7j6f-82c4', $tinycolor->ghsa);
        $this->assertSame('2025-09-15', $tinycolor->published);
        $this->assertSame('>=4.1.1,<=4.1.2', $tinycolor->affected);
        $this->assertSame(['4.1.1'], $tinycolor->versions);
        $this->assertArrayNotHasKey('left-pad', $lookup->advisories);

        Http::assertSent(static fn (Request $request): bool => $request->url() === OsvClient::BATCH_URL
            && $request['queries'][0] === ['package' => ['ecosystem' => 'npm', 'name' => '@ctrl/tinycolor'], 'version' => '4.1.1']);
    }

    public function test_queries_go_in_batches_of_500_and_details_are_fetched_once(): void
    {
        $this->fakeOsv();
        $packages = ['lodash' => ['4.17.20']];

        foreach (range(1, 1100) as $i) {
            $packages['pkg-'.$i] = ['1.0.0'];
        }

        $this->osv()->lookup($packages);
        $this->osv()->lookup($packages);

        $batches = Http::recorded(static fn (Request $request): bool => $request->url() === OsvClient::BATCH_URL);
        $details = Http::recorded(static fn (Request $request): bool => str_starts_with($request->url(), OsvClient::VULN_URL));

        $this->assertCount(3, $batches);
        $this->assertLessThanOrEqual(500, max(array_map(static fn (array $pair): int => count($pair[0]['queries']), $batches->all())));
        $this->assertCount(4, $details);
    }

    public function test_next_page_token_asks_again_for_that_query_only(): void
    {
        $this->fakeOsv([
            'big@1.0.0' => ['vulns' => [['id' => 'GHSA-35jh-r3h4-6jhm', 'modified' => 'x']], 'next_page_token' => 'p2'],
            'big@1.0.0#p2' => ['vulns' => [['id' => 'GHSA-29mw-wpgm-hmr9', 'modified' => 'y']]],
        ]);

        $lookup = $this->osv()->lookup(['big' => ['1.0.0'], 'small' => ['2.0.0']]);

        $this->assertSame(['GHSA-29mw-wpgm-hmr9', 'GHSA-35jh-r3h4-6jhm'], array_keys($this->byId($lookup->advisories['big'])));
        $second = Http::recorded(static fn (Request $request): bool => $request->url() === OsvClient::BATCH_URL)->all()[1][0];
        $this->assertSame([['package' => ['ecosystem' => 'npm', 'name' => 'big'], 'version' => '1.0.0', 'page_token' => 'p2']], $second['queries']);
    }

    public function test_a_bad_query_splits_the_batch_until_it_is_found(): void
    {
        Http::fake([
            'api.osv.dev/v1/querybatch' => static function (Request $request) {
                $queries = (array) $request['queries'];

                foreach ($queries as $query) {
                    if ($query['version'] === 'not a version') {
                        return Http::response(['code' => 3, 'message' => 'Invalid query.'], 400);
                    }
                }

                return Http::response(['results' => array_map(static fn (): array => [], $queries)]);
            },
        ]);
        $packages = ['bad' => ['not a version']];

        foreach (range(1, 7) as $i) {
            $packages['ok-'.$i] = ['1.0.0'];
        }

        $lookup = $this->osv()->lookup($packages);

        $this->assertSame(['bad@not a version'], $lookup->unchecked);
        $this->assertSame('OSV.dev did not accept the query for bad@not a version.', $lookup->error);
    }

    public function test_withdrawn_entries_are_left_out(): void
    {
        $this->fakeOsv(['old@1.0.0' => ['vulns' => [['id' => 'GHSA-gone-0000-0000', 'modified' => 'z']]]], [
            'GHSA-gone-0000-0000' => ['id' => 'GHSA-gone-0000-0000', 'summary' => 'Not a bug', 'withdrawn' => '2026-05-01T00:00:00Z', 'affected' => []],
        ]);

        $lookup = $this->osv()->lookup(['old' => ['1.0.0']]);

        $this->assertSame([], $lookup->advisories);
        $this->assertTrue($lookup->complete());
    }

    public function test_partial_failures(): void
    {
        $calls = 0;
        Http::fake([
            'api.osv.dev/v1/querybatch' => static function () use (&$calls) {
                if ($calls++ > 0) {
                    throw new ConnectionException('cURL error 6: could not resolve api.osv.dev for SECRET');
                }

                return Http::response(['results' => array_fill(0, 500, [])]);
            },
        ]);
        $packages = [];

        foreach (range(1, 600) as $i) {
            $packages['pkg-'.$i] = ['1.0.0'];
        }

        $lookup = $this->osv()->lookup($packages);

        $this->assertCount(100, $lookup->unchecked);
        $this->assertStringStartsWith('OSV.dev could not be reached (', (string) $lookup->error);
        $this->assertStringNotContainsString('SECRET', (string) $lookup->error);
    }

    public function test_missing_details_are_noted_and_the_id_is_kept(): void
    {
        $this->fakeOsv(['x@1.0.0' => ['vulns' => [['id' => 'GHSA-none-0000-0000', 'modified' => 'z']]]]);
        $missing = $this->osv()->lookup(['x' => ['1.0.0']]);

        $this->assertTrue($missing->complete());
        $this->assertSame('GHSA-none-0000-0000', $missing->advisories['x'][0]->id);
        $this->assertSame('OSV.dev did not send the details of 1 entry.', $missing->error);
    }

    public function test_offline_uses_saved_answers(): void
    {
        $this->fakeOsv();
        $this->osv()->lookup(['lodash' => ['4.17.20']]);

        $lookup = $this->osv()->lookup(['lodash' => ['4.17.20'], 'vite' => ['7.1.11']], 'npm', true);

        Http::assertSentCount(5);
        $this->assertCount(4, $lookup->advisories['lodash']);
        $this->assertSame(['vite@7.1.11'], $lookup->unchecked);
        $this->assertSame('Offline: OSV.dev was not asked.', $lookup->error);
    }

    /**
     * @param  list<Advisory>  $advisories
     * @return array<string, Advisory>
     */
    private function byId(array $advisories): array
    {
        $byId = [];

        foreach ($advisories as $advisory) {
            $byId[$advisory->id] = $advisory;
        }

        ksort($byId);

        return $byId;
    }

    private function osv(): OsvClient
    {
        return $this->app->make(OsvClient::class);
    }
}
