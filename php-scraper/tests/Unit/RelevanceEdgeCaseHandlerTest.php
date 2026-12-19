<?php

namespace GispScraper\Tests\Unit;

use GispScraper\relevance\services\RelevanceEdgeCaseHandler;
use PHPUnit\Framework\TestCase;

final class RelevanceEdgeCaseHandlerTest extends TestCase
{
    public function testEmptyJsonReturnsZeroDocuments(): void
    {
        $result = (new RelevanceEdgeCaseHandler())->handle('1', []);

        $this->assertNotNull($result);
        $this->assertSame(0, $result->documentsTotal);
        $this->assertFalse($result->llmReady);
    }

    public function testAllUntraceableReturnsSkippedDocuments(): void
    {
        $result = (new RelevanceEdgeCaseHandler())->handle('1', [
            ['scenario' => 'untraceable_DOC'],
            ['scenario' => 'untraceable_DOC'],
        ]);

        $this->assertNotNull($result);
        $this->assertSame(2, $result->documentsTotal);
        $this->assertSame(2, $result->documentsSkipped);
        $this->assertFalse($result->llmReady);
    }
}
