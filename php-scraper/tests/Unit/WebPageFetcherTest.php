<?php

namespace GispScraper\Tests\Unit;

use GispScraper\helpers\selenium\PageLoader;
use GispScraper\relevance\services\WebPageFetcher;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class WebPageFetcherTest extends TestCase
{
    public function testFallsBackToSeleniumOnServicepipeChallenge(): void
    {
        $challenge = '<html><head>'
            . '<script src="https://servicepipe.tech/loaders/test.js"></script>'
            . '</head><body><js-challenge-loader></js-challenge-loader></body></html>';
        $actual = '<html><body><a href="https://example.test/file.pdf">Скачать</a></body></html>';

        $client = new Client([
            'handler' => HandlerStack::create(new MockHandler([new Response(200, [], $challenge)])),
        ]);
        $pageLoader = $this->createMock(PageLoader::class);
        $pageLoader->expects($this->once())
            ->method('loadPage')
            ->with('https://gisp.gov.ru/nmp/measure/9172745')
            ->willReturn($actual);

        $fetcher = new WebPageFetcher($client, $pageLoader, 30, 1);

        $this->assertSame(
            $actual,
            $fetcher->fetch('https://gisp.gov.ru/nmp/measure/9172745')
        );
    }
}
