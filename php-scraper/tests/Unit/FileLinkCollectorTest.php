<?php

namespace GispScraper\Tests\Unit;

use GispScraper\core\DateExtractor;
use GispScraper\relevance\services\FileLinkCollector;
use PHPUnit\Framework\TestCase;

final class FileLinkCollectorTest extends TestCase
{
    public function testCollectsFileByTargetWord(): void
    {
        $collector = new FileLinkCollector(new DateExtractor());

        $links = $collector->collect(
            '<html><body><a href="/files/document.pdf">document</a></body></html>',
            'https://example.test/page',
            'document',
            '',
            ''
        );

        $this->assertSame(['https://example.test/files/document.pdf'], $links);
    }
}
