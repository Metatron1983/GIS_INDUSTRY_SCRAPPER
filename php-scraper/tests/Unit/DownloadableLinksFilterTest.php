<?php

namespace GispScraper\Tests\Unit;

use GispScraper\scrapers\gisp\services\DownloadableLinksFilter;
use PHPUnit\Framework\TestCase;

final class DownloadableLinksFilterTest extends TestCase
{
    public function testKeepsOnlyDownloadableScenarios(): void
    {
        $filter = new DownloadableLinksFilter();

        $result = $filter->filter([
            ['link' => ['url' => 'https://example.test/a.pdf'], 'scenario' => 'FRP_online_update'],
            ['link' => ['url' => 'https://example.test/b.pdf'], 'scenario' => 'untraceable_DOC'],
            ['link' => ['url' => 'https://example.test/c'], 'scenario' => 'legal_act_online_update'],
        ]);

        $this->assertCount(1, $result);
        $this->assertSame('https://example.test/a.pdf', $result[0]['url']);
    }
}
