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

    public function testUsesLatestRevisionDateInVRedList(): void
    {
        $text = 'ПОСТАНОВЛЕНИЕ от 28 апреля 2021 г. N 146 '
            . '(в ред. Постановления Правительства Алтайского края от 15.09.2021 N 339, '
            . 'от 01.06.2022 N 197, от 20.11.2023 N 428, от 23.07.2025 N 298, '
            . 'от 28.04.2026 N 128)';

        $this->assertSame('2026-04-28', (new DateExtractor())->extractEditionDate($text));
    }

    public function testUsesDateOfCurrentRevisionNotReplacedEdition(): void
    {
        $text = 'УТВЕРЖДЕН Наблюдательным советом Фонда 22.09.2026 г. '
            . 'СТАНДАРТ ФОНДА Редакция 5.3 № СФ-И-87. '
            . '3. Утвержден Наблюдательным советом Фонда развития промышленности '
            . '(в редакции 5.3) 22.09.2026 (Протокол № 61, вопрос 3). '
            . '4. Введен в действие с 29.10.2026 пунктом 1.2 приказа № ОД-124. '
            . '5. Взамен редакции 5.2.1, введенной в действие с 29.09.2026 '
            . 'пунктом 1.2 приказа от 29.09.2026 № ОД-114.';

        $this->assertSame('2026-09-22', (new DateExtractor())->extractEditionDate($text));
    }
}
