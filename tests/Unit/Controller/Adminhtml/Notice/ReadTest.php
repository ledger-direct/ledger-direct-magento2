<?php
declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Controller\Adminhtml\Notice;

use Hardcastle\LedgerDirect\Controller\Adminhtml\Notice\Read;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeBanner;
use Hardcastle\LedgerDirect\Model\Notice\RefundNoticeStore;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * "Mark as read" marks the notices of one kind the banner showed read for the user who sends it,
 * and only with the right for that kind
 */
class ReadTest extends TestCase
{
    /** @var array<int, array{0: string, 1: int, 2: string, 3: int[]}> */
    private array $marked = [];

    /** @var string[] */
    private array $rights = ['Magento_Sales::actions_edit'];

    private bool $storeFails = false;

    /** @var string[] */
    private array $errors = [];

    public function testItIsAPostAction(): void
    {
        $this->assertInstanceOf(HttpPostActionInterface::class, $this->controller([]));
    }

    public function testItMarksTheNoticesTheBannerShowedForTheUserWhoSendsIt(): void
    {
        $result = $this->controller(['kind' => 'destination', 'ids' => ['XRPL' => '7,5,2', 'XAHAU' => '6']])->execute();

        $this->assertInstanceOf(Redirect::class, $result);
        $this->assertSame([['XRPL', 3, 'destination', [7, 5, 2]], ['XAHAU', 3, 'destination', [6]]], $this->marked);
    }

    public function testWithoutTheRightForTheKindNothingIsMarked(): void
    {
        $this->rights = ['Magento_Sales::actions_view'];

        $this->controller(['kind' => 'destination', 'ids' => ['XRPL' => '7']])->execute();

        $this->assertSame([], $this->marked);
    }

    public function testWhatIsNotAKindOrAListOfIdsIsIgnored(): void
    {
        $this->controller(['kind' => 'other', 'ids' => ['XRPL' => '7']])->execute();
        $this->controller(['kind' => ['destination'], 'ids' => ['XRPL' => '7']])->execute();
        $this->controller(['kind' => 'destination', 'ids' => '7'])->execute();
        $this->controller(['kind' => 'destination', 'through' => ['XRPL' => '7']])->execute();
        $this->controller([
            'kind' => 'destination',
            'ids' => ['XRPL' => "7\n", 'XAHAU' => '0', 'STELLAR' => '5'],
        ])->execute();
        $this->controller(['kind' => 'destination', 'ids' => ['XRPL' => ['7'], 'XAHAU' => '-1']])->execute();
        $this->controller(['kind' => 'destination', 'ids' => ['XRPL' => '7,,5', 'XAHAU' => '6,']])->execute();
        $this->controller(['kind' => 'destination', 'ids' => ['XRPL' => '7, 5', 'XAHAU' => '6;5']])->execute();

        $this->assertSame([], $this->marked);
    }

    /**
     * More ids than the banner shows is no list it wrote; the other chain still counts
     */
    public function testALongerListThanTheBannerShowsIsIgnored(): void
    {
        $shown = RefundNoticeBanner::SHOWN;
        $this->controller(['kind' => 'destination', 'ids' => [
            'XRPL' => implode(',', range(1, $shown + 1)),
            'XAHAU' => implode(',', range(1, $shown)),
        ]])->execute();

        $this->assertSame([['XAHAU', 3, 'destination', range(1, $shown)]], $this->marked);
    }

    public function testAFailureIsShownNotThrown(): void
    {
        $this->storeFails = true;

        $result = $this->controller(['kind' => 'destination', 'ids' => ['XRPL' => '7']])->execute();

        $this->assertInstanceOf(Redirect::class, $result);
        $this->assertCount(1, $this->errors);
    }

    public function testEitherRightOpensIt(): void
    {
        $allowed = new \ReflectionMethod(Read::class, '_isAllowed');

        foreach ([['Magento_Sales::actions_view'], ['Magento_Sales::actions_edit']] as $rights) {
            $this->rights = $rights;
            $this->assertTrue($allowed->invoke($this->controller([])));
        }
        $this->rights = ['Magento_Sales::sales_order'];
        $this->assertFalse($allowed->invoke($this->controller([])));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function controller(array $params): Read
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn (string $name) => $params[$name] ?? null);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            fn (string $resource): bool => in_array($resource, $this->rights, true)
        );
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(3);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($user);
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($this->createStub(Redirect::class));
        $messages = $this->createStub(ManagerInterface::class);
        $messages->method('addErrorMessage')->willReturnCallback(function ($message) use ($messages) {
            $this->errors[] = (string) $message;

            return $messages;
        });

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getAuthorization')->willReturn($authorization);
        $context->method('getAuth')->willReturn($auth);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messages);

        $store = $this->createStub(RefundNoticeStore::class);
        $store->method('markRead')->willReturnCallback(
            function (string $chain, int $userId, string $kind, array $ids): int {
                if ($this->storeFails) {
                    throw new RuntimeException('Base table or view not found');
                }
                $this->marked[] = [$chain, $userId, $kind, $ids];

                return 1;
            }
        );

        return new Read($context, $store, new NullLogger());
    }
}
