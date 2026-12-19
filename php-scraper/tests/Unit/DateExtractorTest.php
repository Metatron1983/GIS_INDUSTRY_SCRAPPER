<?php

namespace GispScraper\Tests\Unit;

use GispScraper\core\DateExtractor;
use PHPUnit\Framework\TestCase;

final class DateExtractorTest extends TestCase
{
    public function testTakesLatestDateFromText(): void
    {
        $extractor = new DateExtractor();

        $this->assertSame('2024-05-09', $extractor->extractFromText('01.01.2024 и 09.05.2024'));
    }

    public function testExtractsEditionNumber(): void
    {
        $this->assertSame('8.0', (new DateExtractor())->getVersion('Редакция 8.0'));
    }
}
