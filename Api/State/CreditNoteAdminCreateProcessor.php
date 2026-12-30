<?php

declare(strict_types=1);

namespace CreditNote\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use CreditNote\Api\Dto\CreditNoteCreation;
use CreditNote\Api\Resource\CreditNote as CreditNoteResource;
use CreditNote\Exception\CreditNoteCreationException;
use CreditNote\Exception\CreditNoteExceedsOrderException;
use CreditNote\Exception\CreditNoteLineExceedsOrderException;
use CreditNote\Exception\CreditNoteLineTooPreciseException;
use CreditNote\Service\CreditNoteCreator;
use CreditNote\Service\CustomerPortfolio;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\AdminLog;
use Thelia\Model\OrderQuery;

/**
 * Creates a credit note from an order for an administrator, and records it in the
 * administration log like the back-office does. A credit note that cannot be made from what
 * was sent, or that would refund more than its order was worth, is answered 422 and nothing is
 * written.
 *
 * @implements ProcessorInterface<CreditNoteCreation, CreditNoteResource>
 */
final readonly class CreditNoteAdminCreateProcessor implements ProcessorInterface
{
    public function __construct(
        private CreditNoteApiAccess $access,
        private CreditNoteCreator $creator,
        private CreditNoteResourceMapper $mapper,
        private RequestStack $requestStack,
        private CustomerPortfolio $portfolio,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CreditNoteResource
    {
        $administrator = $this->access->administrator(AccessManager::UPDATE);

        if (!$data instanceof CreditNoteCreation) {
            throw new BadRequestHttpException('A credit note creation was expected.');
        }

        $order = OrderQuery::create()->findPk((int) $data->orderId);

        // Same answer as for an order that does not exist.
        if (null !== $order && !$this->portfolio->reaches((int) $order->getCustomerId())) {
            throw new UnprocessableEntityHttpException(\sprintf('Order %d does not exist.', (int) $data->orderId));
        }

        $quantities = [];

        foreach ($data->lines as $line) {
            if (isset($quantities[(int) $line['orderProductId']])) {
                throw new UnprocessableEntityHttpException(\sprintf('Line %d is given twice.', (int) $line['orderProductId']));
            }

            $quantities[(int) $line['orderProductId']] = (float) $line['quantity'];
        }

        try {
            $creditNote = $this->creator->fromOrder(
                (int) $data->orderId,
                $data->type,
                $quantities,
                $data->status,
                $data->allowPartialUse,
                $data->comment,
                (int) $administrator->getId(),
            );
        } catch (CreditNoteCreationException|CreditNoteLineExceedsOrderException|CreditNoteLineTooPreciseException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
        } catch (CreditNoteExceedsOrderException $exception) {
            throw new UnprocessableEntityHttpException(
                \sprintf(
                    'The credit notes of order %s cannot refund more than it was worth: %.2f, %.2f already granted, %.2f asked.',
                    $exception->orderRef,
                    $exception->ceiling,
                    $exception->granted,
                    $exception->asked,
                ),
                $exception,
            );
        }

        $request = $this->requestStack->getMainRequest();

        if (null !== $request) {
            AdminLog::append(
                AdminResources::ORDER,
                AccessManager::CREATE,
                \sprintf(
                    'Credit note %s (ID %d) created through the API: status %s, %s %s with tax, order %s',
                    $creditNote->getRef(),
                    $creditNote->getId(),
                    (string) $creditNote->getCreditNoteStatus()?->getCode(),
                    number_format((float) $creditNote->getTotalPriceWithTax(), 2, '.', ''),
                    (string) $creditNote->getCurrency()?->getCode(),
                    (string) $creditNote->getOrder()?->getRef(),
                ),
                $request,
                $administrator,
                false,
                $creditNote->getOrderId(),
            );
        }

        return $this->mapper->mapOne($creditNote);
    }
}
