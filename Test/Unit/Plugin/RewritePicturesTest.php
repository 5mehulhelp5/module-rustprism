<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Plugin;

use Magento\Framework\App\ResponseInterface;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use Magento\Framework\View\Result\Layout;
use Magento\Framework\View\Result\Page;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Html\ImgRewriter;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Plugin\RewritePictures;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * When a rendered page is rewritten, and that a failure never reaches the visitor.
 */
class RewritePicturesTest extends TestCase
{
    private const PAGE = '<!DOCTYPE html><html><body><img src="/media/wysiwyg/a.jpg"></body></html>';

    /**
     * @var list<array{string, bool}> what the rewriter was asked: the body and whether to queue
     */
    private array $asked = [];

    /**
     * @var list<string>
     */
    private array $logged = [];

    /**
     * @var \Throwable|null thrown by the rewriter while set
     */
    private ?\Throwable $failure = null;

    /**
     * @var string|null
     */
    private ?string $storageProblem = null;

    /**
     * @param array<string, mixed> $settings
     * @return RewritePictures
     */
    private function plugin(array $settings = []): RewritePictures
    {
        $rewriter = $this->createStub(ImgRewriter::class);
        $rewriter->method('rewrite')->willReturnCallback(function (string $html, bool $queue): string {
            $this->asked[] = [$html, $queue];
            if ($this->failure !== null) {
                throw $this->failure;
            }
            return str_replace('<img', '<picture data-rustprism><img', $html);
        });
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('storageProblem')->willReturnCallback(fn (): ?string => $this->storageProblem);
        $logged = &$this->logged;
        $logger = new class ($logged) extends AbstractLogger {
            /**
             * @param list<string> $lines
             */
            public function __construct(private array &$lines)
            {
            }

            /**
             * @inheritdoc
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
        return new RewritePictures(Shop::settings($settings), $readiness, $rewriter, $logger);
    }

    /**
     * @param string $body
     * @param array<string, string> $headers
     * @return Response
     */
    private function response(string $body = self::PAGE, array $headers = []): Response
    {
        $response = new Response();
        foreach ($headers as $name => $value) {
            $response->setHeader($name, $value, true);
        }
        $response->setContent($body);
        return $response;
    }

    public function testAStorefrontPageIsRewrittenAndTheResultIsHandedOn(): void
    {
        $response = $this->response(self::PAGE, ['Content-Type' => 'text/html; charset=UTF-8']);
        $result = $this->createStub(Layout::class);

        $returned = $this->plugin()->afterRenderResult($result, $result, $response);

        $this->assertSame($result, $returned);
        $this->assertSame(
            '<!DOCTYPE html><html><body><picture data-rustprism><img src="/media/wysiwyg/a.jpg"></body></html>',
            $response->getContent()
        );
        $this->assertSame([], $this->logged);
    }

    public function testAPageResultIsALayoutResultToo(): void
    {
        $response = $this->response();

        $this->plugin()->afterRenderResult($this->createStub(Page::class), 'whatever another plugin returned', $response);

        $this->assertCount(1, $this->asked);
        $this->assertTrue(is_subclass_of(Page::class, Layout::class));
    }

    public function testWhileSwitchedOffForTheStoreThePageIsNotEvenRead(): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->never())->method('getContent');
        $response->expects($this->never())->method('setContent');

        $this->plugin([Settings::XML_PATH_OUTPUT_ENABLED => '0'])
            ->afterRenderResult($this->createStub(Layout::class), null, $response);

        $this->assertSame([], $this->asked);
    }

    public function testWhatIsNoWholeHtmlDocumentIsLeftAlone(): void
    {
        $layout = $this->createStub(Layout::class);
        foreach ([
            'a fragment' => $this->response('<div><img src="/media/wysiwyg/a.jpg"></div>'),
            'JSON' => $this->response('{"html":"<html><img src=\"/media/wysiwyg/a.jpg\">"}', ['Content-Type' => 'application/json']),
            'XML' => $this->response('<html><img/></html>', ['Content-Type' => 'text/xml']),
            'a page without pictures' => $this->response('<html><body><p>text</p></body></html>'),
            'an empty body' => $this->response(''),
        ] as $case => $response) {
            $before = $response->getContent();

            $this->plugin()->afterRenderResult($layout, $layout, $response);

            $this->assertSame($before, $response->getContent(), $case);
            $this->assertSame([], $this->asked, $case);
        }
    }

    public function testAResponseThatIsNoHttpResponseIsLeftAlone(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->expects($this->never())->method('sendResponse');

        $this->plugin()->afterRenderResult($this->createStub(Layout::class), null, $response);

        $this->assertSame([], $this->asked);
    }

    public function testUppercaseMarkupAndAMissingContentTypeAreStillAPage(): void
    {
        $response = $this->response('<HTML><BODY><IMG SRC="/media/wysiwyg/a.jpg"></BODY></HTML>');

        $this->plugin()->afterRenderResult($this->createStub(Layout::class), null, $response);

        $this->assertCount(1, $this->asked);
    }

    public function testMediaThatIsNotOnTheLocalDiskSwitchesTheRewritingOff(): void
    {
        $this->storageProblem = 'media files are kept in the database';
        $response = $this->response();

        $this->plugin()->afterRenderResult($this->createStub(Layout::class), null, $response);

        $this->assertSame(self::PAGE, $response->getContent());
        $this->assertSame([], $this->asked);
    }

    public function testAnyFailureLeavesThePageAsItWasAndIsLoggedOncePerRequest(): void
    {
        $plugin = $this->plugin();
        $layout = $this->createStub(Layout::class);
        foreach ([new \RuntimeException('no table'), new \TypeError('wrong type'), new \Error('fatal')] as $failure) {
            $this->failure = $failure;
            $response = $this->response();

            $returned = $plugin->afterRenderResult($layout, $layout, $response);

            $this->assertSame($layout, $returned);
            $this->assertSame(self::PAGE, $response->getContent());
        }
        $this->assertSame(['warning: Rustprism: a page went out without its copies: no table'], $this->logged);
    }

    public function testPicturesAreQueuedOnlyFromPagesThePageCacheMayKeepForEverybody(): void
    {
        $layout = $this->createStub(Layout::class);
        foreach ([
            'public, max-age=86400, s-maxage=86400' => true,
            'max-age=0, PUBLIC' => true,
            'no-store, no-cache, must-revalidate, max-age=0' => false,
            'private, max-age=60' => false,
            'max-age=60, x-public-ish' => false,
        ] as $cacheControl => $queue) {
            $this->asked = [];
            $this->plugin()->afterRenderResult($layout, $layout, $this->response(self::PAGE, ['Cache-Control' => $cacheControl]));

            $this->assertSame([[self::PAGE, $queue]], $this->asked, $cacheControl);
        }
        $this->asked = [];
        $this->plugin()->afterRenderResult($layout, $layout, $this->response());
        $this->assertSame([[self::PAGE, false]], $this->asked, 'no Cache-Control at all');
    }

    public function testQueueingNeedsItsSettingAndTheMakingOfCopies(): void
    {
        $layout = $this->createStub(Layout::class);
        foreach ([[Settings::XML_PATH_OUTPUT_QUEUE => '0'], [Settings::XML_PATH_ENABLED => '0']] as $settings) {
            $this->asked = [];
            $this->plugin($settings)->afterRenderResult($layout, $layout, $this->response(self::PAGE, ['Cache-Control' => 'public']));

            $this->assertSame([[self::PAGE, false]], $this->asked);
        }
    }

    public function testThePluginSitsOnThePageResultOfTheStorefrontJustBeforeThePageCache(): void
    {
        $module = dirname(__DIR__, 3);
        $frontend = simplexml_load_file($module . '/etc/frontend/di.xml');
        $plugins = $frontend->xpath('//plugin');

        $this->assertCount(1, $plugins);
        $this->assertSame(RewritePictures::class, (string) $plugins[0]['type']);
        $this->assertSame('-1', (string) $plugins[0]['sortOrder']);
        $this->assertSame(Layout::class, (string) $plugins[0]->xpath('..')[0]['name']);
        $this->assertSame([], $frontend->xpath('//preference'));
        $this->assertFileDoesNotExist($module . '/etc/adminhtml/di.xml');
        $this->assertSame([], simplexml_load_file($module . '/etc/di.xml')->xpath('//plugin[contains(@type, "RewritePictures")]'));

        $method = new \ReflectionMethod(Layout::class, 'renderResult');
        $this->assertTrue($method->isPublic());
        $this->assertFalse($method->isFinal());
        $this->assertTrue(method_exists(RewritePictures::class, 'afterRenderResult'));
    }
}
