<?php

namespace GispScraper\Tests\Unit;

use GispScraper\infrastructure\Config;
use GispScraper\relevance\ScenarioMatcher;
use PHPUnit\Framework\TestCase;

final class RegionTest extends TestCase
{
    public function testConfigRegionIdIsTrimmedAndOptional(): void
    {
        $config = new Config(['region_id' => ' 56 ']);
        $this->assertSame('56', $config->regionId());

        $empty = new Config([]);
        $this->assertSame('', $empty->regionId());
    }

    public function testConfigOnlyErrorsFlag(): void
    {
        $this->assertTrue((new Config(['only_errors' => 'true']))->onlyErrors());
        $this->assertTrue((new Config(['only_errors' => true]))->onlyErrors());
        $this->assertFalse((new Config(['only_errors' => 'false']))->onlyErrors());
        $this->assertFalse((new Config([]))->onlyErrors());
    }

    public function testScenarioMatcherMapsMeasureRegionIds(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'scenarios_');
        $this->assertNotFalse($path);

        file_put_contents($path, json_encode([
            'regions' => [
                [
                    'region_id' => '56',
                    'region_name' => 'Челябинская область',
                    'measures' => [
                        ['measure_id' => '1', 'documents' => []],
                        ['measure_id' => '2', 'documents' => []],
                    ],
                ],
                [
                    'region_id' => '24',
                    'region_name' => 'Воронежская область',
                    'measures' => [
                        ['measure_id' => '3', 'documents' => []],
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE));

        $matcher = new ScenarioMatcher($path);

        $this->assertSame('56', $matcher->getRegionId('1'));
        $this->assertSame('24', $matcher->getRegionId('3'));
        $this->assertSame(['1', '2'], $matcher->getMeasureIdsForRegion('56'));
        $this->assertSame(['3'], $matcher->getMeasureIdsForRegion('24'));
        $this->assertSame([], $matcher->getMeasureIdsForRegion('99'));

        unlink($path);
    }
}
