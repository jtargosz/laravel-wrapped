<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Cards\ShareText;
use Jtargosz\Wrapped\Cards\TextMetrics;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Snapshot\SnapshotStore;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Slide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Tests\Support\SnapshotFactory;
use Jtargosz\Wrapped\Tests\TestCase;

final class CardsTest extends TestCase
{
    private const PADDING = ['story' => 96, 'square' => 80, 'og' => 64];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_every_layout_is_valid_svg_in_every_format(): void
    {
        $story = $this->story();
        $layouts = [];

        foreach ($story->slides as $slide) {
            foreach (CardFormat::cases() as $format) {
                $root = $this->parse($this->cards()->render($story, $slide, $format))->documentElement;

                $this->assertInstanceOf(DOMElement::class, $root);
                $this->assertSame('svg', $root->localName);
                $this->assertSame('http://www.w3.org/2000/svg', $root->namespaceURI);
                $this->assertSame((string) $format->width(), $root->getAttribute('width'));
                $this->assertSame((string) $format->height(), $root->getAttribute('height'));
                $layouts[$slide->layout] = true;
            }
        }

        $this->assertEqualsCanonicalizing(['intro', 'big-number', 'heatmap', 'list', 'badges', 'outro'], array_keys($layouts));
    }

    public function test_text_stays_inside_the_padding(): void
    {
        $metrics = TextMetrics::inter();
        $story = $this->story(SnapshotFactory::make(
            ['activity' => ['topFiles' => [['path' => 'app/Http/Controllers/Api/V2/Admin/CustomerSubscriptionInvoiceController.php', 'commits' => 48]]]],
            ['project' => 'Acme Shop International Online Store With A Very Long Name']
        ));

        foreach ($story->slides as $slide) {
            foreach (CardFormat::cases() as $format) {
                $document = $this->parse($this->cards()->render($story, $slide, $format));
                $pad = self::PADDING[$format->value];

                foreach ($document->getElementsByTagName('text') as $text) {
                    $size = (float) $text->getAttribute('font-size');
                    $x = (float) $text->getAttribute('x');
                    $y = (float) $text->getAttribute('y');
                    $width = 0.0;

                    foreach ($text->getElementsByTagName('tspan') as $span) {
                        $width += $metrics->width($span->textContent, $size, (int) $span->getAttribute('font-weight'));
                    }

                    if ($width === 0.0) {
                        $width = $metrics->width($text->textContent, $size, (int) $text->getAttribute('font-weight'), (float) $text->getAttribute('letter-spacing'));
                    }

                    [$left, $right] = match ($text->getAttribute('text-anchor')) {
                        'end' => [$x - $width, $x],
                        'middle' => [$x - $width / 2, $x + $width / 2],
                        default => [$x, $x + $width],
                    };
                    $where = sprintf('%s/%s "%s"', $slide->id, $format->value, $text->textContent);

                    $this->assertGreaterThanOrEqual($pad - 0.5, $left, $where);
                    $this->assertLessThanOrEqual($format->width() - $pad + 0.5, $right, $where);
                    $this->assertGreaterThanOrEqual($pad, $y - $size * 0.73 + 0.5, $where);
                    $this->assertLessThanOrEqual($format->height() - $pad + 0.5, $y, $where);
                }
            }
        }
    }

    public function test_cards_match_the_snapshots(): void
    {
        $story = $this->story();
        $cases = [
            'intro' => CardFormat::Og,
            'commits' => CardFormat::Story,
            'rhythm' => CardFormat::Og,
            'built' => CardFormat::Square,
            'badges' => CardFormat::Square,
            'outro' => CardFormat::Story,
        ];

        foreach ($cases as $id => $format) {
            $slide = $story->slide($id);
            $this->assertNotNull($slide, $id);
            $svg = (string) preg_replace('/base64,[A-Za-z0-9+\/=]+/', 'base64,…', $this->cards()->render($story, $slide, $format));
            $expected = __DIR__.'/../Fixtures/cards/'.CardRenderer::fileName($id, $format);

            if (getenv('WRAPPED_UPDATE_SNAPSHOTS') === '1') {
                @mkdir(dirname($expected), 0775, true);
                file_put_contents($expected, $svg);
            }

            $this->assertSame(file_get_contents($expected), $svg, $id);
        }

        // WRAPPED_WRITE_CARDS=build/cards writes every card for a look in a browser.
        $review = getenv('WRAPPED_WRITE_CARDS');

        if (is_string($review) && $review !== '') {
            @mkdir($review, 0775, true);

            foreach ($story->slides as $slide) {
                foreach (CardFormat::cases() as $format) {
                    file_put_contents($review.'/'.CardRenderer::fileName($slide->id, $format), $this->cards()->render($story, $slide, $format));
                }
            }
        }
    }

    public function test_no_card_shows_a_private_detail(): void
    {
        $story = $this->story();

        $this->assertNull($story->slide('people'));

        foreach ($story->slides as $slide) {
            foreach (CardFormat::cases() as $format) {
                $this->assertStringNotContainsString('PRIVATE-', $this->cards()->render($story, $slide, $format), $slide->id);
            }
        }
    }

    public function test_only_a_public_story_can_be_drawn(): void
    {
        $private = $this->app->make(StoryBuilder::class)->build(SnapshotFactory::make(), false, new Hide, '2026-12-15');
        $lines = $private->slide('lines');
        $this->assertNotNull($lines);

        $this->expectException(InvalidArgumentException::class);

        // Its public "lines" slide names the biggest commit.
        $this->cards()->render($private, $lines, CardFormat::Og);
    }

    public function test_inter_is_embedded_for_the_weights_in_use(): void
    {
        $story = $this->story();
        $commits = $story->slide('commits');
        $rhythm = $story->slide('rhythm');
        $this->assertNotNull($commits);
        $this->assertNotNull($rhythm);

        $svg = $this->cards()->render($story, $commits, CardFormat::Story);
        preg_match_all('/font-weight:(\d+);src:url\(data:font\/woff2;base64,([A-Za-z0-9+\/=]+)\)/', $svg, $faces, PREG_SET_ORDER);

        $this->assertStringContainsString("text{font-family:'Wrapped Inter', Inter, system-ui", $svg);
        $this->assertSame(['400', '700', '900'], array_column($faces, 1));

        foreach ($faces as $face) {
            $this->assertSame('wOF2', substr((string) base64_decode($face[2], true), 0, 4));
        }

        // The heatmap card has no headline, so no Black (900).
        $this->assertStringNotContainsString('font-weight:900', $this->cards()->render($story, $rhythm, CardFormat::Og));
    }

    public function test_latin_extended_is_embedded_only_when_the_text_needs_it(): void
    {
        $plain = $this->story();
        $polish = $this->story(SnapshotFactory::make([], ['project' => 'Sklep Łódź']));
        $plainCommits = $plain->slide('commits');
        $polishCommits = $polish->slide('commits');
        $this->assertNotNull($plainCommits);
        $this->assertNotNull($polishCommits);

        $this->assertStringNotContainsString('U+0100-02BA', $this->cards()->render($plain, $plainCommits, CardFormat::Og));

        $svg = $this->cards()->render($polish, $polishCommits, CardFormat::Og);
        $this->assertStringContainsString('Sklep Łódź', $svg);
        // Only the project name in the header (bold) needs it.
        $this->assertSame(1, substr_count($svg, 'U+0100-02BA'));
        $this->assertStringContainsString('font-weight:700;src:url(data:font/woff2;base64,d09GMg', $svg);
    }

    public function test_cards_stay_below_300_kb(): void
    {
        // Latin Extended in every weight: the largest a card gets.
        $slide = new Slide('commits', 'big-number', Slide::PUBLIC, 'Zażółć', ['Gęślą jaźń: 1 commit.'], [], '1 łabędź');
        $story = new Story(true, [$slide], [], ['project' => 'Łódź', 'period' => ['label' => '2026']]);

        foreach (CardFormat::cases() as $format) {
            $svg = $this->cards()->render($story, $slide, $format);

            $this->assertSame(6, substr_count($svg, '@font-face'));
            $this->assertLessThan(300 * 1024, strlen($svg), $format->value);
        }

        $story = $this->story(SnapshotFactory::make([], ['project' => 'Sklep Łódź']));

        foreach ($story->slides as $slide) {
            foreach (CardFormat::cases() as $format) {
                $this->assertLessThan(300 * 1024, strlen($this->cards()->render($story, $slide, $format)), $slide->id.'/'.$format->value);
            }
        }
    }

    public function test_text_from_the_repository_is_escaped(): void
    {
        $story = $this->story(SnapshotFactory::make(
            ['activity' => ['topFiles' => [['path' => 'app/<img src=x onerror=alert(1)>.php', 'commits' => 48]]]],
            ['project' => "<script>alert(\"x\")</script> & Co\x01\x1F"]
        ));

        foreach (['intro', 'commits', 'hotspot'] as $id) {
            $slide = $story->slide($id);
            $this->assertNotNull($slide);

            foreach (CardFormat::cases() as $format) {
                $svg = $this->cards()->render($story, $slide, $format);

                $this->parse($svg);
                $this->assertStringNotContainsString('<script', $svg);
                $this->assertStringNotContainsString('<img', $svg);
                $this->assertStringNotContainsString("\x01", $svg);
            }
        }

        $commits = $story->slide('commits');
        $this->assertNotNull($commits);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; Co', $this->cards()->render($story, $commits, CardFormat::Og));
    }

    public function test_branding_can_be_turned_off(): void
    {
        $this->app['config']->set('wrapped.cards.branding', false);
        $story = $this->story();
        $outro = $story->slide('outro');
        $commits = $story->slide('commits');
        $this->assertNotNull($outro);
        $this->assertNotNull($commits);

        foreach ([$outro, $commits] as $slide) {
            $svg = $this->cards()->render($story, $slide, CardFormat::Og);

            $this->assertStringNotContainsString('github.com/jtargosz', $svg);
            $this->assertStringNotContainsString('#LaravelWrapped', $svg);
            $this->assertStringNotContainsString('Made with Laravel Wrapped', $svg);
        }

        $this->assertStringEndsWith(' #LaravelWrapped', $this->app->make(ShareText::class)->make($story));
    }

    public function test_summary_fits_a_post_and_has_the_hashtag(): void
    {
        $summary = $this->app->make(ShareText::class)->make($this->story());

        $this->assertLessThanOrEqual(ShareText::LIMIT, mb_strlen($summary));
        $this->assertStringStartsWith('Acme Shop · 2026 so far Wrapped: 220 commits on 151 days. Upgraded from Laravel 12 to 13 on 20 Mar 2026.', $summary);
        $this->assertStringEndsWith(' #LaravelWrapped https://github.com/jtargosz/laravel-wrapped', $summary);
        $this->assertStringNotContainsString('PRIVATE-', $summary);
    }

    public function test_summary_follows_hide(): void
    {
        $summary = $this->app->make(ShareText::class)->make($this->story(null, 'name,numbers'));

        $this->assertStringStartsWith('Our Laravel app · 2026 so far Wrapped: ~220 commits on ~150 days.', $summary);
        $this->assertStringNotContainsString('Acme', $summary);
    }

    public function test_summary_needs_a_public_story(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(ShareText::class)->make($this->app->make(StoryBuilder::class)->build(SnapshotFactory::make(), false, new Hide, '2026-12-15'));
    }

    public function test_card_route_serves_a_public_slide_as_svg(): void
    {
        $this->saveSnapshot();
        $this->open();

        $response = $this->get('/wrapped/cards/commits.svg?format=story');

        $response->assertOk();
        $this->assertSame('image/svg+xml; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame("default-src 'none'; style-src 'unsafe-inline'; font-src data:; img-src data:", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('filename="commits-story.svg"', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('width="1080" height="1920"', (string) $response->getContent());
        $this->assertStringNotContainsString('PRIVATE-', (string) $response->getContent());

        // Without ?format= a card is a link preview, the README size.
        $this->assertStringContainsString('width="1200" height="630"', (string) $this->get('/wrapped/cards/commits.svg')->getContent());
    }

    public function test_private_and_unknown_slides_have_no_card(): void
    {
        $this->saveSnapshot();
        $this->open();

        $this->get('/wrapped/cards/people.svg')->assertNotFound();
        $this->get('/wrapped/cards/secrets.svg')->assertNotFound();
        $this->get('/wrapped/cards/Commits.svg')->assertNotFound();
        $this->get('/wrapped/cards/commits.svg?format=poster')->assertStatus(422);
        $this->get('/wrapped/cards/commits.svg?hide=emails')->assertStatus(422);
    }

    public function test_without_a_snapshot_there_is_no_card(): void
    {
        $this->useEmptyFolder();
        $this->open();

        $this->get('/wrapped/cards/commits.svg')->assertNotFound();
    }

    public function test_card_route_is_behind_the_gate(): void
    {
        $this->saveSnapshot();
        Gate::define('viewWrapped', static fn ($user = null): bool => false);

        $this->get('/wrapped/cards/commits.svg')->assertForbidden();
    }

    public function test_hide_reaches_the_card(): void
    {
        $this->saveSnapshot();
        $this->open();

        $hotspot = (string) $this->get('/wrapped/cards/hotspot.svg?hide=name,files')->getContent();

        $this->assertStringNotContainsString('Acme Shop', $hotspot);
        $this->assertStringNotContainsString('CheckoutController', $hotspot);
        $this->assertStringContainsString('Our Laravel app', $hotspot);
        $this->assertStringContainsString('one file changed in 48 commits.', $hotspot);
    }

    public function test_page_offers_cards_for_public_slides_only(): void
    {
        $this->saveSnapshot();
        $this->open();

        $page = $this->get('/wrapped?hide=numbers');
        $html = (string) $page->getContent();

        $page->assertOk();
        $this->assertStringContainsString('data-share-card="commits"', $html);
        $this->assertStringContainsString('data-share-card="outro"', $html);
        // The private slide is on the page, without a card.
        $this->assertStringContainsString('data-hide-slide="people"', $html);
        $this->assertStringNotContainsString('data-share-card="people"', $html);
        $this->assertStringContainsString('data-card-format', $html);
        $this->assertStringContainsString('<option value="story">Story 1080×1920</option>', $html);
        $this->assertStringContainsString('data-action="copy-summary"', $html);
        $this->assertStringContainsString('cards\/xslide.svg?hide=numbers', $html);

        $this->assertSame(1, preg_match('/<textarea[^>]*data-summary-text[^>]*>([^<]*)<\/textarea>/', $html, $summary));
        $this->assertStringContainsString('~220 commits', $summary[1]);
        $this->assertStringContainsString('#LaravelWrapped', $summary[1]);
        $this->assertStringNotContainsString('PRIVATE-', $summary[1]);
    }

    private function story(?Snapshot $snapshot = null, string $hide = ''): Story
    {
        return $this->app->make(StoryBuilder::class)->build($snapshot ?? SnapshotFactory::make(), true, Hide::parse($hide), '2026-12-15');
    }

    private function cards(): CardRenderer
    {
        return $this->app->make(CardRenderer::class);
    }

    private function parse(string $svg): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($svg, LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->assertTrue($loaded, 'The card is not well-formed XML.');
        $this->assertSame([], array_map(static fn ($error): string => trim($error->message), $errors));

        return $document;
    }

    /**
     * The page and the card route read the snapshot of the app's folder;
     * a folder outside any repository gives the same key, "2026".
     */
    private function saveSnapshot(): void
    {
        $this->useEmptyFolder();
        $this->app->make(SnapshotStore::class)->save(SnapshotFactory::make());
    }

    private function useEmptyFolder(): void
    {
        $folder = $this->temporaryDirectory();
        $this->app->instance(Git::class, $this->isolatedGit(dirname($folder)));
        $this->app['config']->set('wrapped.repository', $folder);
    }

    private function open(): void
    {
        Gate::define('viewWrapped', static fn ($user = null): bool => true);
    }
}
