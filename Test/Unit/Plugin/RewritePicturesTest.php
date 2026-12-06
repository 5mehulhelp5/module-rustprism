<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Plugin;

use Magento\Framework\App\ResponseInterface;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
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
 *
 * The plugin is built from stand-ins of everything around it, which is the coupling this test has.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class RewritePicturesTest extends TestCase
{
    private const PAGE = '<!DOCTYPE html><html><body><img src="/media/wysiwyg/a.jpg"></body></html>';

    /**
     * @var list<string> the bodies the rewriter was asked to rewrite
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
     * @var bool|null whether the rewriter was last told that copies may be offered
     */
    private ?bool $copies = null;

    /**
     * @param array<string, mixed> $settings
     * @return RewritePictures
     */
    private function plugin(array $settings = []): RewritePictures
    {
        $rewriter = $this->createStub(ImgRewriter::class);
        $rewriter->method('rewrite')->willReturnCallback(function (string $html, bool $copies = true): string {
            $this->asked[] = $html;
            $this->copies = $copies;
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

        $page = $this->createStub(Page::class);
        $this->plugin()->afterRenderResult($page, 'whatever another plugin returned', $response);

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

    public function testALoadingSettingAloneRewritesThePageWithoutCopies(): void
    {
        foreach ([Settings::XML_PATH_LAZY, Settings::XML_PATH_PRIORITY] as $path) {
            $this->asked = [];
            $this->plugin([Settings::XML_PATH_OUTPUT_ENABLED => '0', $path => '1'])
                ->afterRenderResult($this->createStub(Layout::class), null, $this->response());

            $this->assertCount(1, $this->asked);
            $this->assertFalse($this->copies);
        }
    }

    public function testALoadingSettingStillWorksWhileMediaIsNotOnTheLocalDisk(): void
    {
        $this->storageProblem = 'media files are kept in the database';

        $this->plugin([Settings::XML_PATH_LAZY => '1'])
            ->afterRenderResult($this->createStub(Layout::class), null, $this->response());

        $this->assertCount(1, $this->asked);
        $this->assertFalse($this->copies);
    }

    public function testAnyFailureLeavesThePageAsItWasAndIsLoggedOncePerRequest(): void
    {
        $plugin = $this->plugin();
        $layout = $this->createStub(Layout::class);
        foreach ([new \RuntimeException('no disk'), new \TypeError('wrong type'), new \Error('fatal')] as $failure) {
            $this->failure = $failure;
            $response = $this->response();

            $returned = $plugin->afterRenderResult($layout, $layout, $response);

            $this->assertSame($layout, $returned);
            $this->assertSame(self::PAGE, $response->getContent());
        }
        $this->assertSame(['warning: Rustprism: a page went out as it was rendered: no disk'], $this->logged);
    }

    public function testTheNextRequestOfALongRunningProcessLogsItsOwnFailure(): void
    {
        $plugin = $this->plugin();
        $layout = $this->createStub(Layout::class);
        $this->failure = new \RuntimeException('no disk');
        $plugin->afterRenderResult($layout, $layout, $this->response());
        $plugin->afterRenderResult($layout, $layout, $this->response());

        $this->assertInstanceOf(ResetAfterRequestInterface::class, $plugin);
        $plugin->_resetState();
        $plugin->afterRenderResult($layout, $layout, $this->response());

        $this->assertCount(2, $this->logged, 'once for the first request, once for the one after the reset');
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
        $this->assertSame(
            [],
            simplexml_load_file($module . '/etc/di.xml')->xpath('//plugin[contains(@type, "RewritePictures")]')
        );

        $method = new \ReflectionMethod(Layout::class, 'renderResult');
        $this->assertTrue($method->isPublic());
        $this->assertFalse($method->isFinal());
        $this->assertTrue(method_exists(RewritePictures::class, 'afterRenderResult'));
    }
}
