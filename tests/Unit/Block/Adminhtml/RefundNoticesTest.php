<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Block\Adminhtml;

use Hardcastle\LedgerDirect\Block\Adminhtml\RefundNotices;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeBanner;
use Magento\Framework\View\Element\Context;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The module puts the refund notices on every admin page itself, and only there: Magento's
 * system messages show to roles that may see the notifications list only
 */
class RefundNoticesTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../..';

    public function testTheBlockShowsTheBanner(): void
    {
        $banner = $this->createStub(RefundNoticeBanner::class);
        $banner->method('html')->willReturn('<div class="messages">banner</div>');
        $block = new RefundNotices($this->createStub(Context::class), $banner);

        $toHtml = new \ReflectionMethod(RefundNotices::class, '_toHtml');
        $toHtml->setAccessible(true);

        $this->assertSame('<div class="messages">banner</div>', $toHtml->invoke($block));
    }

    /**
     * global.notices is in every admin page layout with a header (admin-1column,
     * admin-2columns-left), not in the login page's
     */
    public function testEveryAdminPageHasTheBlockInTheGlobalNotices(): void
    {
        $layout = simplexml_load_file(self::MODULE . '/view/adminhtml/layout/default.xml');
        $this->assertNotFalse($layout);

        $blocks = $layout->xpath('//referenceContainer[@name="global.notices"]/block');

        $this->assertCount(1, $blocks);
        $this->assertSame(RefundNotices::class, (string) $blocks[0]['class']);
    }

    public function testNoSystemMessageShowsTheNoticesTwice(): void
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            self::MODULE,
            RecursiveDirectoryIterator::SKIP_DOTS
        ));
        foreach ($files as $file) {
            $path = substr((string) $file, strlen(self::MODULE) + 1);
            if (preg_match('#^(tests|vendor|dev|node_modules)/#', $path)
                || !preg_match('/\.(php|xml)$/', $path)) {
                continue;
            }
            $content = (string) file_get_contents((string) $file);
            if (str_contains($content, 'Notification\\MessageInterface')
                || str_contains($content, 'Notification\\MessageList')) {
                $found[] = $path;
            }
        }

        $this->assertSame([], $found);
    }
}
