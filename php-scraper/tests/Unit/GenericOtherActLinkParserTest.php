<?php

namespace GispScraper\Tests\Unit;

use GispScraper\core\DateExtractor;
use GispScraper\core\FileTextReader;
use GispScraper\helpers\DocumentValidator;
use GispScraper\helpers\FileDownloader;
use GispScraper\helpers\selenium\PageLoader;
use GispScraper\relevance\dto\DocumentRelevanceResult;
use GispScraper\relevance\scenarios\other_act_offline_update_link\GenericOtherActOfflineUpdateLinkParser;
use GispScraper\relevance\services\DocumentValueResolver;
use GispScraper\relevance\services\FileDateResolver;
use GispScraper\relevance\services\FileLinkCollector;
use GispScraper\relevance\services\PageTextExtractor;
use GispScraper\relevance\services\RelevanceResultBuilder;
use GispScraper\relevance\services\WebPageFetcher;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class GenericOtherActLinkParserTest extends TestCase
{
    public function testJsonOnlyContentPage(): void
    {
        $html = '<html><body><main>' . str_repeat('Текст страницы. ', 200) . '</main></body></html>';
        $client = new Client([
            'handler' => HandlerStack::create(new MockHandler([new Response(200, [], $html)])),
        ]);
        $pageLoader = $this->createMock(PageLoader::class);

        $parser = new GenericOtherActOfflineUpdateLinkParser(
            new WebPageFetcher($client, $pageLoader, 30, 1),
            new PageTextExtractor(),
            new RelevanceResultBuilder(),
            new FileLinkCollector(new DateExtractor()),
            new FileDownloader($client),
            new DocumentValidator(),
            new FileDateResolver(new FileTextReader(), new DateExtractor(), new DocumentValueResolver(new DateExtractor())),
            new FileTextReader(),
            sys_get_temp_dir()
        );

        $result = $parser->parse(
            '8802202',
            [
                'json_only' => true,
                'scenario' => 'other_act_offline_update_Link',
                'params' => [
                    'target_url' => 'https://example.com/page',
                    'is_doc' => false,
                    'target_words' => false,
                ],
            ],
            ['document_name' => 'JSON-only']
        );

        $this->assertSame(DocumentRelevanceResult::STATUS_ACTUAL, $result->status);
        $this->assertSame('', $result->gispUrl);
        $this->assertSame('https://example.com/page', $result->sourceUrl);
        $this->assertStringContainsString('сравнение с ГИСП не выполняется', (string) $result->comment);
        $this->assertNotSame('', (string) $result->textContent);
    }

    public function testJsonOnlyFileModeWithoutDateIsActual(): void
    {
        $html = '<html><body><main>'
            . '<a href="https://example.test/conditions.docx">Скачать условия</a>'
            . '</main></body></html>';

        $docxPath = tempnam(sys_get_temp_dir(), 'gisp_');
        $this->assertIsString($docxPath);
        unlink($docxPath);
        $docxPath .= '.docx';

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($docxPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString(
            'word/document.xml',
            '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                . '<w:body><w:p><w:r><w:t>Условия программы без даты</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();

        $docxBytes = (string) file_get_contents($docxPath);
        unlink($docxPath);

        $handler = static function (RequestInterface $request, array $options) use ($html, $docxBytes) {
            if (str_contains((string) $request->getUri(), 'conditions.docx')) {
                if (isset($options['sink']) && is_string($options['sink'])) {
                    file_put_contents($options['sink'], $docxBytes);
                }
                return new FulfilledPromise(new Response(
                    200,
                    ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
                    $docxBytes
                ));
            }

            return new FulfilledPromise(new Response(200, [], $html));
        };
        $client = new Client(['handler' => HandlerStack::create($handler)]);
        $pageLoader = $this->createMock(PageLoader::class);

        $parser = new GenericOtherActOfflineUpdateLinkParser(
            new WebPageFetcher($client, $pageLoader, 30, 1),
            new PageTextExtractor(),
            new RelevanceResultBuilder(),
            new FileLinkCollector(new DateExtractor()),
            new FileDownloader($client),
            new DocumentValidator(),
            new FileDateResolver(new FileTextReader(), new DateExtractor(), new DocumentValueResolver(new DateExtractor())),
            new FileTextReader(),
            sys_get_temp_dir()
        );

        $result = $parser->parse(
            '10902776',
            [
                'json_only' => true,
                'scenario' => 'other_act_offline_update_Link',
                'params' => [
                    'target_url' => 'https://gisp.gov.ru/nmp/measure/9172745',
                    'is_doc' => true,
                    'target_words' => 'Скачать условия',
                ],
            ],
            ['document_name' => 'JSON-only: https://gisp.gov.ru/nmp/measure/9172745']
        );

        $this->assertSame(DocumentRelevanceResult::STATUS_ACTUAL, $result->status);
        $this->assertNull($result->dateFromGisp);
        $this->assertNull($result->dateFromTarget);
        $this->assertSame('https://example.test/conditions.docx', $result->sourceUrl);
        $this->assertStringContainsString('Условия программы без даты', (string) $result->textContent);
    }
}
