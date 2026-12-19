<?php

namespace GispScraper\Tests\Unit;

use GispScraper\helpers\selenium\SeleniumConfigValidator;
use PHPUnit\Framework\TestCase;

final class SeleniumConfigValidatorTest extends TestCase
{
    public function testNormalizesRequiredAndOptionalValues(): void
    {
        $config = (new SeleniumConfigValidator([
            'host' => 'http://selenium:4444',
            'headless' => 'false',
            'accept_insecure_certs' => 'true',
        ]))->validate();

        $this->assertSame('http://selenium:4444', $config['host']);
        $this->assertFalse($config['headless']);
        $this->assertTrue($config['accept_insecure_certs']);
        $this->assertSame([], $config['options']);
    }
}
