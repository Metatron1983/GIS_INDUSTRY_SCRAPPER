<?php

namespace GispScraper\Tests\Unit;

use GispScraper\relevance\services\PageTextExtractor;
use PHPUnit\Framework\TestCase;

final class PageTextExtractorTest extends TestCase
{
    public function testExtractsMainContentWithoutScript(): void
    {
        $html = '<html><body><main><p>Привет</p><script>alert(1)</script></main><footer>Футер</footer></body></html>';

        $this->assertSame('Привет', (new PageTextExtractor())->extract($html));
    }

    public function testEmptyHtmlReturnsEmptyString(): void
    {
        $this->assertSame('', (new PageTextExtractor())->extract(''));
    }
}
