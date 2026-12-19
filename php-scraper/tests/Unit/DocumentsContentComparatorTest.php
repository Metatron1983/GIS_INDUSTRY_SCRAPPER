<?php

namespace GispScraper\Tests\Unit;

use GispScraper\core\interfaces\FileTextReaderInterface;
use GispScraper\relevance\services\DocumentsContentComparator;
use PHPUnit\Framework\TestCase;

final class DocumentsContentComparatorTest extends TestCase
{
    public function testExactTextMatch(): void
    {
        $fileA = sys_get_temp_dir() . '/gisp_a_' . uniqid() . '.txt';
        $fileB = sys_get_temp_dir() . '/gisp_b_' . uniqid() . '.txt';
        file_put_contents($fileA, 'Текст');
        file_put_contents($fileB, 'Текст');

        $reader = new class implements FileTextReaderInterface {
            public function extract(string $filepath): string
            {
                return (string) file_get_contents($filepath);
            }

            public function hasTextLayer(string $filepath): bool
            {
                return true;
            }
        };

        try {
            $result = (new DocumentsContentComparator($reader))->compare($fileA, $fileB);
            $this->assertTrue($result->matched);
            $this->assertSame(100.0, $result->similarity);
        } finally {
            @unlink($fileA);
            @unlink($fileB);
        }
    }
}
