<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Tests;

use PHPUnit\Framework\TestCase;
use SilaSeo\Statamic\EntryMapper;

final class EntryMapperTest extends TestCase
{
    private EntryMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new EntryMapper();
    }

    public function testUsesSeoTitleAndBuildsArticleSchema(): void
    {
        $payload = $this->mapper->toPayload(
            ['seo_title' => 'Custom SEO', 'seo_description' => 'A summary'],
            ['fallback_title' => 'Entry Title', 'schema_type' => 'BlogPosting', 'url' => 'https://x/p', 'locale' => 'ar'],
        );

        // The visible meta <title> uses the SEO title, but the schema headline is
        // the CLEAN entry title so a "%title% | Brand" pattern never leaks into
        // structured data.
        self::assertSame('Custom SEO', $payload['title']);
        self::assertSame('article', $payload['og_type']);
        self::assertSame('BlogPosting', $payload['schema'][0]['@type']);
        self::assertSame('Entry Title', $payload['schema'][0]['headline']);
        self::assertSame('ar', $payload['schema'][0]['inLanguage']);
        self::assertSame('https://x/p', $payload['schema'][0]['mainEntityOfPage']);
    }

    public function testBlogPostingCarriesDatesAuthorSectionAndPublisher(): void
    {
        $payload = $this->mapper->toPayload(
            ['seo_title' => 'Post SEO', 'seo_description' => 'Summary'],
            [
                'fallback_title' => 'The Post',
                'schema_type' => 'BlogPosting',
                'url' => 'https://x/blog/the-post',
                'locale' => 'ar',
                'date_published' => '2026-03-05T00:00:00+00:00',
                'date_modified' => '2026-03-06T10:00:00+00:00',
                'author' => 'Sara',
                'author_url' => 'https://x/authors/sara',
                'article_section' => 'Design',
                'publisher_id' => 'https://x/#organization',
            ],
        );

        $node = $payload['schema'][0];

        self::assertSame('BlogPosting', $node['@type']);
        self::assertSame('The Post', $node['headline']);
        self::assertSame('2026-03-05T00:00:00+00:00', $node['datePublished']);
        self::assertSame('2026-03-06T10:00:00+00:00', $node['dateModified']);
        self::assertSame('Person', $node['author']['@type']);
        self::assertSame('Sara', $node['author']['name']);
        self::assertSame('https://x/authors/sara', $node['author']['url']);
        self::assertSame('Design', $node['articleSection']);
        self::assertSame('https://x/#organization', $node['publisher']['@id']);
    }

    public function testBlogListingUsesBlogType(): void
    {
        $payload = $this->mapper->toPayload(
            ['seo_title' => 'Blog'],
            [
                'fallback_title' => 'News',
                'schema_type' => 'Blog',
                'url' => 'https://x/blog',
                'locale' => 'ar',
                'publisher_id' => 'https://x/#organization',
            ],
        );

        $node = $payload['schema'][0];

        self::assertSame('Blog', $node['@type']);
        self::assertSame('News', $node['name']);
        self::assertSame('https://x/blog', $node['url']);
        self::assertSame('https://x/#organization', $node['publisher']['@id']);
        self::assertArrayNotHasKey('headline', $node);
    }

    public function testHeadlineIsCappedAt110Characters(): void
    {
        $long = str_repeat('a', 200);

        $payload = $this->mapper->toPayload(
            ['seo_title' => 'T'],
            ['fallback_title' => $long, 'schema_type' => 'BlogPosting'],
        );

        self::assertSame(110, mb_strlen($payload['schema'][0]['headline']));
    }

    public function testSchemaHeadlinePrefersCleanContentTitleOverSeoTitle(): void
    {
        // The meta <title> keeps the SEO title (with its "| Brand" suffix), but
        // the schema headline uses the clean content title.
        $payload = $this->mapper->toPayload(
            ['seo_title' => 'Clean Post | Brand'],
            [
                'content_title' => 'Clean Post',
                'fallback_title' => 'Clean Post | Brand',
                'schema_type' => 'BlogPosting',
            ],
        );

        self::assertSame('Clean Post | Brand', $payload['title']);
        self::assertSame('Clean Post', $payload['schema'][0]['headline']);
    }

    public function testFallsBackToEntryTitleWhenSeoTitleBlank(): void
    {
        $payload = $this->mapper->toPayload(['seo_title' => '   '], ['fallback_title' => 'Entry Title']);

        self::assertSame('Entry Title', $payload['title']);
    }

    public function testNoindexProducesRobots(): void
    {
        $payload = $this->mapper->toPayload(['seo_title' => 'T', 'noindex' => true], []);

        self::assertSame(['noindex', 'follow'], $payload['robots']);
    }

    public function testNofollowAloneAndWithNoindex(): void
    {
        self::assertSame(['nofollow'], $this->mapper->toPayload(['seo_title' => 'T', 'nofollow' => true], [])['robots']);
        self::assertSame(
            ['noindex', 'nofollow'],
            $this->mapper->toPayload(['seo_title' => 'T', 'noindex' => true, 'nofollow' => true], [])['robots'],
        );
        self::assertArrayNotHasKey('robots', $this->mapper->toPayload(['seo_title' => 'T'], []));
    }

    public function testDropsEmptyCanonicalAndDescription(): void
    {
        $payload = $this->mapper->toPayload(
            ['seo_title' => 'T', 'seo_canonical' => '', 'seo_description' => null],
            [],
        );

        self::assertArrayNotHasKey('canonical', $payload);
        self::assertArrayNotHasKey('description', $payload);
    }

    public function testImageFallsBackToContext(): void
    {
        $payload = $this->mapper->toPayload(['seo_title' => 'T'], ['fallback_image' => 'https://x/og.jpg']);

        self::assertSame('https://x/og.jpg', $payload['image']);
    }

    public function testRawSchemaJsonOfAnotherKindIsAddedBesideTheAutoNode(): void
    {
        $payload = $this->mapper->toPayload(
            ['seo_title' => 'T', 'schema_json' => '{"@type":"FAQPage","mainEntity":[]}'],
            ['schema_type' => 'BlogPosting'],
        );

        self::assertSame(['FAQPage', 'BlogPosting'], array_column($payload['schema'], '@type'));
    }

    public function testRawSchemaJsonOfTheSameKindReplacesTheAutoNode(): void
    {
        $course = $this->mapper->toPayload(
            ['seo_title' => 'T', 'schema_json' => '{"@type":"Course","name":"Mine","description":"D"}'],
            ['schema_type' => 'Course'],
        );
        self::assertSame(['Course'], array_column($course['schema'], '@type'));
        self::assertSame('Mine', $course['schema'][0]['name']);

        // Article-family types count as one kind.
        $article = $this->mapper->toPayload(
            ['seo_title' => 'T', 'schema_json' => '{"@type":"NewsArticle","headline":"N"}'],
            ['schema_type' => 'BlogPosting'],
        );
        self::assertSame(['NewsArticle'], array_column($article['schema'], '@type'));
    }

    public function testRawSchemaJsonAcceptsGraphWrapperAndArray(): void
    {
        $graph = $this->mapper->toPayload(
            ['schema_json' => '{"@graph":[{"@type":"Product","name":"A"},{"@type":"Offer","price":"1"}]}'],
            [],
        );
        self::assertCount(2, $graph['schema']);

        $list = $this->mapper->toPayload(['schema_json' => '[{"@type":"Event","name":"E"}]'], []);
        self::assertSame('Event', $list['schema'][0]['@type']);
    }

    public function testRawSchemaJsonAcceptsStringableCodeFieldValue(): void
    {
        // Statamic's `code` fieldtype augments to a stringable object
        // (ArrayableString), not a bare string. The override must still be parsed
        // instead of silently falling back to the auto-generated node.
        $value = new class ('{"@type":"Product","name":"P"}') implements \Stringable {
            public function __construct(private string $json)
            {
            }

            public function __toString(): string
            {
                return $this->json;
            }
        };

        $payload = $this->mapper->toPayload(
            ['seo_title' => 'T', 'schema_json' => $value],
            ['schema_type' => 'Article'],
        );

        self::assertSame(['Product', 'Article'], array_column($payload['schema'], '@type'));
    }

    public function testInvalidRawSchemaJsonIsIgnoredAndAutoNodeKept(): void
    {
        $payload = $this->mapper->toPayload(
            ['seo_title' => 'T', 'schema_json' => 'not json {'],
            ['schema_type' => 'Article'],
        );

        self::assertCount(1, $payload['schema']);
        self::assertSame('Article', $payload['schema'][0]['@type']);
    }

    private const LEGACY = <<<'HTML'
        <meta name="description" content="Legacy description">
        <meta name="author" content="Pro Team">
        <meta property="og:title" content="Legacy OG title">
        <script type="application/ld+json">{"@context":"https://schema.org","@type":"Course","name":"Accounting","provider":{"@type":"Organization","name":"P"}}</script>
        محاسبة, دورات, كورسات
        HTML;

    public function testLegacyMetaFillsGapsAndReplacesTheAutoNode(): void
    {
        $payload = $this->mapper->toPayload(['seo_title' => 'T', 'legacy_meta' => self::LEGACY], ['fallback_title' => 'T', 'schema_type' => 'Course']);

        self::assertSame('Legacy description', $payload['description']);
        self::assertSame(['Course'], array_column($payload['schema'], '@type'), 'no automatic Course beside the hand-written one');
        self::assertSame([['key' => 'author', 'content' => 'Pro Team', 'property' => false]], $payload['meta'],
            'already-rendered keys are not printed twice and the loose keyword text is dropped');
    }

    public function testStructuredFieldsBeatLegacyMeta(): void
    {
        $payload = $this->mapper->toPayload([
            'seo_title' => 'T',
            'seo_description' => 'Structured',
            'schema_json' => '{"@type":"FAQPage","mainEntity":[]}',
            'legacy_meta' => self::LEGACY,
        ], []);

        self::assertSame('Structured', $payload['description']);
        self::assertSame(['FAQPage', 'Article'], array_column($payload['schema'], '@type'), 'the schema field wins over the legacy Course');
    }

    public function testLegacyRobotsAndPlainTextOnly(): void
    {
        $robots = $this->mapper->toPayload(['seo_title' => 'T', 'legacy_meta' => '<meta name="robots" content="NOINDEX, nofollow">'], []);
        self::assertSame(['noindex', 'nofollow'], $robots['robots']);

        $text = $this->mapper->toPayload(['seo_title' => 'T', 'legacy_meta' => 'just, some, keywords'], ['fallback_title' => 'T']);
        self::assertArrayNotHasKey('meta', $text);
        self::assertArrayNotHasKey('description', $text);
        self::assertSame(['Article'], array_column($text['schema'], '@type'));
    }

    public function testWebPageNode(): void
    {
        $payload = $this->mapper->toPayload(['seo_title' => 'Home | Brand', 'seo_description' => 'D'], ['content_title' => 'Home', 'schema_type' => 'WebPage', 'url' => 'https://x/', 'in_language' => 'ar']);

        self::assertSame(['@type' => 'WebPage', 'name' => 'Home', 'description' => 'D', 'url' => 'https://x/', 'inLanguage' => 'ar'], $payload['schema'][0]);
    }

    public function testCourseNodeReferencesTheOrganizationAsProvider(): void
    {
        $payload = $this->mapper->toPayload(
            ['seo_title' => 'Accounting | Brand', 'seo_description' => 'Learn accounting', 'seo_image' => 'https://x/c.jpg'],
            ['content_title' => 'Accounting', 'schema_type' => 'Course', 'url' => 'https://x/accounting', 'in_language' => 'ar', 'publisher_id' => 'https://x/#organization'],
        );

        self::assertSame([
            '@type' => 'Course',
            'name' => 'Accounting',
            'description' => 'Learn accounting',
            'url' => 'https://x/accounting',
            'image' => 'https://x/c.jpg',
            'inLanguage' => 'ar',
            'provider' => ['@id' => 'https://x/#organization'],
        ], $payload['schema'][0]);
    }
}
