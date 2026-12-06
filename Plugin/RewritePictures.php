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
 * Offers copies in storefront pages, after a page is rendered and before the page cache keeps it.
 *
 * It acts only on a whole HTML document of the storefront, only while the setting is on for the store,
 * and only while media files are plain local files. Whatever goes wrong, the page goes out as it was
 * rendered, and the reason is logged once per request.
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
            if (!$httpResponse instanceof Response || !$this->settings->outputEnabled()) {
                return $result;
            }
            $type = $httpResponse->getHeader('Content-Type');
            if ($type && stripos((string) $type->getFieldValue(), 'html') === false) {
                return $result;
            }
            $body = (string) $httpResponse->getContent();
            if (!$this->rewritable($body)) {
                return $result;
            }
            $rewritten = $this->rewriter->rewrite($body);
            if ($rewritten !== $body) {
                $httpResponse->setContent($rewritten);
            }
        } catch (\Throwable $e) {
            if (!$this->logged) {
                $this->logged = true;
                $this->logger->warning('Rustprism: a page went out without its copies: ' . $e->getMessage());
            }
        }
        return $result;
    }

    /**
     * Whether a body is a whole HTML document with images, in a shop whose media files are local.
     *
     * @param string $body
     * @return bool
     */
    private function rewritable(string $body): bool
    {
        return stripos($body, '<html') !== false && stripos($body, '<img') !== false
            && $this->readiness->storageProblem() === null;
    }
}
