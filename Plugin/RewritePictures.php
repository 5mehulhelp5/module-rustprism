<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Plugin;

use Magento\Framework\App\ResponseInterface;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Framework\View\Result\Layout;
use Psr\Log\LoggerInterface;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Html\ImgRewriter;
use Storeframe\Rustprism\Model\Readiness;

/**
 * Offers copies in storefront pages and tells their pictures how to load, after a page is rendered and
 * before the page cache keeps it.
 *
 * It acts only on a whole HTML document of the storefront and only while one of the page settings is
 * on for the store; copies are offered only while media files are plain local files. Whatever goes
 * wrong, the page goes out as it was rendered, and the reason is logged once per request.
 */
class RewritePictures implements ResetAfterRequestInterface
{
    /**
     * @var bool whether this request has logged a failure
     */
    private bool $logged = false;

    /**
     * @param Settings $settings
     * @param Readiness $readiness
     * @param ImgRewriter $rewriter
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Readiness $readiness,
        private readonly ImgRewriter $rewriter,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function _resetState(): void
    {
        $this->logged = false;
    }

    /**
     * Rewrites the body of a rendered page.
     *
     * @param Layout $subject
     * @param mixed $result
     * @param ResponseInterface $httpResponse
     * @return mixed what the page result returned
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterRenderResult(Layout $subject, $result, ResponseInterface $httpResponse)
    {
        try {
            $offer = $this->settings->outputEnabled();
            $hint = $this->settings->lazyEnabled() || $this->settings->priorityEnabled();
            $body = $offer || $hint ? $this->page($httpResponse) : null;
            $offer = $offer && $this->readiness->storageProblem() === null;
            if ($body !== null && ($offer || $hint)) {
                $rewritten = $this->rewriter->rewrite($body, $offer);
                if ($rewritten !== $body) {
                    $httpResponse->setContent($rewritten);
                }
            }
        } catch (\Throwable $e) {
            $this->failed($e);
        }
        return $result;
    }

    /**
     * Logs the first failure of a request.
     *
     * @param \Throwable $failure
     * @return void
     */
    private function failed(\Throwable $failure): void
    {
        if (!$this->logged) {
            $this->logged = true;
            $this->logger->warning('Rustprism: a page went out as it was rendered: ' . $failure->getMessage());
        }
    }

    /**
     * The body of a response that is a whole HTML document with images; null for anything else.
     *
     * @param ResponseInterface $response
     * @return string|null
     */
    private function page(ResponseInterface $response): ?string
    {
        if (!$response instanceof Response) {
            return null;
        }
        $type = $response->getHeader('Content-Type');
        if ($type && stripos((string) $type->getFieldValue(), 'html') === false) {
            return null;
        }
        $body = (string) $response->getContent();
        return stripos($body, '<html') !== false && stripos($body, '<img') !== false ? $body : null;
    }
}
