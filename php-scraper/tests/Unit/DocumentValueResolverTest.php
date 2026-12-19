<?php

namespace GispScraper\Tests\Unit;

use GispScraper\core\DateExtractor;
use GispScraper\relevance\services\DocumentValueResolver;
use PHPUnit\Framework\TestCase;

final class DocumentValueResolverTest extends TestCase
{
    public function testValueTypes(): void
    {
        $this->assertTrue(DocumentValueResolver::isDate('2024-09-09'));
        $this->assertTrue(DocumentValueResolver::isEditionLike('8.0'));
        $this->assertSame(DocumentValueResolver::TYPE_DATE, DocumentValueResolver::type('2024-09-09'));
        $this->assertSame(DocumentValueResolver::TYPE_EDITION, DocumentValueResolver::type('8.0'));
        $this->assertSame(DocumentValueResolver::TYPE_NUMBER, DocumentValueResolver::type('ФРПЧОПТ-001'));
    }

    public function testResolvesDateFromText(): void
    {
        $resolver = new DocumentValueResolver(new DateExtractor());

        $this->assertSame('2024-09-09', $resolver->resolve('Текст с изменениями на 09.09.2024.'));
    }
}
