<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Plugin\Webapi;

use Hardcastle\LedgerDirect\Api\RefundManagementInterface;
use Magento\Framework\Webapi\ServiceOutputProcessor;

/**
 * Passes the answers of the refund routes on as they are
 *
 * Magento turns a `mixed` answer into a list, `{"refund": …, "paymentUri": …}` into `[…, …]`, and
 * the words of the answers are what a client reads (LD-0092). The answers hold only text, numbers,
 * booleans, null and arrays of them, which the JSON renderer writes without help. Every other
 * service is left to Magento.
 */
class KeepRefundAnswers
{
    /**
     * The refund routes' answer as it is; every other one as Magento makes it
     *
     * @param ServiceOutputProcessor $subject
     * @param callable $proceed
     * @param mixed $data
     * @param string $serviceClassName
     * @param string $serviceMethodName
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundProcess(
        ServiceOutputProcessor $subject,
        callable $proceed,
        $data,
        $serviceClassName,
        $serviceMethodName
    ) {
        if ($serviceClassName === RefundManagementInterface::class && is_array($data)) {
            return $data;
        }

        return $proceed($data, $serviceClassName, $serviceMethodName);
    }
}
