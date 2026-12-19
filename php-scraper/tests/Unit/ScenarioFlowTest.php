<?php

namespace GispScraper\Tests\Unit;

use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\scenarios\ScenarioFlow;
use GispScraper\relevance\scenarios\ValueProviderInterface;
use GispScraper\relevance\services\RelevanceResultBuilder;
use PHPUnit\Framework\TestCase;

final class ScenarioFlowTest extends TestCase
{
    public function testEqualValuesAreActual(): void
    {
        $provider = new class implements ValueProviderInterface {
            public function provide(string $measureId, array $documentConfig, array $cardDocument): array
            {
                return [
                    'value' => '2024-01-01',
                    'error' => null,
                    'file_path' => null,
                    'text' => null,
                    'source_url' => null,
                    'status' => null,
                    'comment' => null,
                ];
            }
        };

        $reader = new class implements FileTextReaderInterface {
            public function extract(string $filepath): string
            {
                return '';
            }

            public function hasTextLayer(string $filepath): bool
            {
                return true;
            }
        };

        $flow = new ScenarioFlow(
            $provider,
            $provider,
            new RelevanceResultBuilder(),
            $reader
        );

        $result = $flow->run(
            '1',
            ['scenario' => 'test', 'GISP_url' => 'https://example.test/doc'],
            ['document_name' => 'doc']
        );

        $this->assertSame(DocumentRelevanceResult::STATUS_ACTUAL, $result->status);
    }
}
