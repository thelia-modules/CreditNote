<?php
/*************************************************************************************/
/*      This file is part of the module CreditNote                                   */
/*                                                                                   */
/*      For the full copyright and license information, please view the LICENSE.txt  */
/*      file that was distributed with this source code.                             */
/*************************************************************************************/

namespace CreditNote\Controller;

use CreditNote\Form\CreditNoteCreateForm;
use CreditNote\Form\CreditNoteSearchForm;
use CreditNote\Helper\CreditNoteHelper;
use CreditNote\Helper\CriteriaSearchHelper;
use CreditNote\Service\CreditNoteListFilterPresenter;
use CreditNote\Service\CreditNoteListFilters;
use CreditNote\Service\CreditNoteListReader;
use CreditNote\Service\CreditNoteListRowPresenter;
use CreditNote\Service\CreditNoteLanguage;
use CreditNote\Service\CreditNoteModalPresenter;
use CreditNote\Service\CreditNoteCounter;
use CreditNote\Service\CreditNoteOrderLine;
use CreditNote\Service\CreditNoteOrderRules;
use CreditNote\Service\CreditNotePdfRenderer;
use CreditNote\Service\CustomerPortfolio;
use CreditNote\Exception\CreditNoteCreationException;
use CreditNote\Exception\CreditNoteExceedsOrderException;
use CreditNote\Exception\CreditNoteLineExceedsOrderException;
use CreditNote\Exception\CreditNoteLineTooPreciseException;
use CreditNote\Exception\CreditNoteInvoiceAddressMissingException;
use Thelia\Model\ConfigQuery;
use CreditNote\Model\Base\CreditNoteStatusQuery;
use CreditNote\Model\CreditNote;
use CreditNote\Model\CreditNoteAddress;
use CreditNote\Model\CreditNoteComment;
use CreditNote\Model\CreditNoteDetail;
use CreditNote\Model\CreditNoteDetailQuery;
use CreditNote\Model\CreditNoteQuery;
use CreditNote\Model\OrderCreditNoteQuery;
use CreditNote\Model\CreditNoteTypeQuery;
use CreditNote\Model\Map\CreditNoteTableMap;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Propel;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Form;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Thelia\Controller\Admin\BaseAdminController;
use Thelia\Core\HttpFoundation\JsonResponse;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Template\ParserContext;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Catalog\Quantity\QuantityFormatter;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\UnitCode;
use Thelia\Exception\TheliaProcessException;
use Thelia\Form\Exception\FormValidationException;
use Thelia\Log\Tlog;
use Thelia\Model\AddressQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\AddressTableMap;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\Map\OrderAddressTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use CreditNote\CreditNote as CreditNoteModule;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Tools\NumberFormat;
use Thelia\Tools\URL;

/**
 * @author Gilles Bourgeat <gilles.bourgeat@gmail.com>
 */
#[Route('/admin', name: 'credit_note')]
class CreditNoteController extends BaseAdminController
{
    private const CSRF_TOKEN_ID = 'credit_note';

    use CriteriaSearchHelper;

    public function __construct(private readonly CustomerPortfolio $portfolio)
    {
    }

    /**
     * @param Request $request
     * @return \Thelia\Core\HttpFoundation\Response
     */
    #[Route('/credit-note', name: '_list', methods: 'GET')]
    public function listAction(Request $request, CreditNoteListReader $reader, CreditNoteListRowPresenter $rowPresenter, CreditNoteListFilterPresenter $filterPresenter)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::VIEW)) {
            return $response;
        }

        $locale = $request->getLocale();
        $filters = CreditNoteListFilters::fromRequest($request);
        $list = $reader->page(
            $filters,
            CreditNoteListFilters::pageFromRequest($request),
            (int) ConfigQuery::read('number_default_results_per_page.credit_note_list', 20),
        );

        return $this->render('credit-note-list', [
            'rows' => $rowPresenter->presentAll($list['rows'], $locale),
            'current_page' => $list['current_page'],
            'pages' => $list['last_page'],
            'filters' => $filterPresenter->present($filters, $locale),
            'query_params' => $filters->toQueryParams(),
        ]);
    }

    #[Route('/module/credit-note/config', name: '_config_save', methods: 'POST')]
    public function saveConfigAction(Request $request, CreditNoteCounter $counter)
    {
        if (null !== $response = $this->checkAuth([AdminResources::MODULE], [CreditNoteModule::DOMAIN_MESSAGE], AccessManager::UPDATE)) {
            return $response;
        }

        $form = $this->createForm(\CreditNote\Form\CreditNoteConfigForm::getName());

        try {
            $data = $this->validateForm($form)->getData();

            CreditNoteModule::setConfigValue(CreditNoteModule::CONFIG_KEY_REF_PREFIX, (string) ($data[CreditNoteModule::CONFIG_KEY_REF_PREFIX] ?? ''));
            CreditNoteModule::setConfigValue(CreditNoteModule::CONFIG_KEY_REF_MIN_LENGTH, (int) $data[CreditNoteModule::CONFIG_KEY_REF_MIN_LENGTH]);
            $heldBack = $this->moveForward($counter, CreditNoteModule::CONFIG_KEY_REF_INCREMENT, (int) $data[CreditNoteModule::CONFIG_KEY_REF_INCREMENT]);
            CreditNoteModule::setConfigValue(CreditNoteModule::CONFIG_KEY_INVOICE_REF_PREFIX, (string) ($data[CreditNoteModule::CONFIG_KEY_INVOICE_REF_PREFIX] ?? ''));
            CreditNoteModule::setConfigValue(CreditNoteModule::CONFIG_KEY_INVOICE_REF_MIN_LENGTH, (int) $data[CreditNoteModule::CONFIG_KEY_INVOICE_REF_MIN_LENGTH]);
            $heldBack = $this->moveForward($counter, CreditNoteModule::CONFIG_KEY_INVOICE_REF_INCREMENT, (int) $data[CreditNoteModule::CONFIG_KEY_INVOICE_REF_INCREMENT]) || $heldBack;
            CreditNoteModule::setConfigValue(CreditNoteModule::CONFIG_KEY_INVOICE_REF_WITH_THELIA_ORDER, !empty($data[CreditNoteModule::CONFIG_KEY_INVOICE_REF_WITH_THELIA_ORDER]) ? 1 : 0);
            CreditNoteModule::setConfigValue(CreditNoteModule::CONFIG_KEY_ORDER_CEILING, !empty($data[CreditNoteModule::CONFIG_KEY_ORDER_CEILING]) ? 1 : 0);
            CreditNoteModule::setConfigValue(CreditNoteModule::CONFIG_KEY_DOCUMENT_LOCALES, implode(',', array_filter(array_map('trim', explode(',', (string) ($data[CreditNoteModule::CONFIG_KEY_DOCUMENT_LOCALES] ?? ''))))));

            if ($heldBack && $request->hasSession()) {
                $request->getSession()->getFlashBag()->add('warning', $this->getTranslator()->trans(
                    'A counter was left as it is: credit notes were numbered since this page was opened, and a number is never given twice.',
                    [],
                    CreditNoteModule::DOMAIN_MESSAGE
                ));
            }
        } catch (FormValidationException $e) {
            if ($request->hasSession()) {
                $request->getSession()->getFlashBag()->add('danger', $e->getMessage());
            }
        }

        return $this->generateRedirectFromRoute('admin.module.configure', [], ['module_code' => 'CreditNote']);
    }

    /**
     * A counter only moves forward from this screen. The page shows the value it had when it
     * was opened: saving another setting a moment later must not bring the counter back under
     * the numbers drawn meanwhile, which the database would then refuse as duplicates. Read
     * under the lock of the numbering, in a transaction of its own.
     *
     * @return bool whether a lower value was asked and left out
     */
    private function moveForward(CreditNoteCounter $counter, string $name, int $asked): bool
    {
        $connection = Propel::getServiceContainer()->getWriteConnection(CreditNoteTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $current = $counter->current($name);

            if ($asked > $current) {
                $counter->moveTo($name, $asked);
            }

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        return $asked < $current;
    }

    #[Route('/credit-note/create', name: '_create', methods: 'POST')]
    public function createAction(Request $request, EventDispatcherInterface $eventDispatcher, ParserContext $parserContext, SecurityContext $securityContext, CreditNoteLanguage $language, CsrfTokenManagerInterface $csrfTokenManager)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::UPDATE)) {
            return $response;
        }

        $this->refuseWithoutToken($request, $csrfTokenManager);

        try {
            $creditNote = $this->performCreditNote($eventDispatcher, $parserContext, $securityContext, $language);
        } catch (CreditNoteInvoiceAddressMissingException) {
            return $this->refuseWithoutInvoiceAddress($request, null);
        }

        // Asked when a credit note is created only: one proposed on an order cancelled since
        // can still be opened, changed and refused.
        if (null !== $refusal = $this->notInvoicedMessage($creditNote)) {
            $request->getSession()->getFlashBag()->add('danger', $refusal);

            return $this->redirectAfterSave($request, $creditNote);
        }

        $con = Propel::getServiceContainer()->getWriteConnection(CreditNoteTableMap::DATABASE_NAME);

        // use transaction because $criteria could contain info
        // for more than one table (I guess, conceivably)
        $con->beginTransaction();

        try {
            $creditNote->save();
            $con->commit();
            $this->logCreditNote(AccessManager::CREATE, 'created', $creditNote);
        } catch (CreditNoteExceedsOrderException $e) {
            $con->rollBack();
            $request->getSession()->getFlashBag()->add('danger', $this->exceedsOrderMessage($request, $e));
        } catch (CreditNoteLineExceedsOrderException $e) {
            $con->rollBack();
            $request->getSession()->getFlashBag()->add('danger', $this->lineExceedsOrderMessage($request, $e));
        } catch (CreditNoteLineTooPreciseException $e) {
            $con->rollBack();
            $request->getSession()->getFlashBag()->add('danger', $this->lineTooPreciseMessage($request, $e));
        } catch (\Exception $e) {
            $con->rollBack();
            throw $e;
        }

        return $this->redirectAfterSave($request, $creditNote);
    }

    /**
     * @param Request $request
     * @param int $id
     * @return \Thelia\Core\HttpFoundation\Response
     */
    #[Route('/credit-note/{id}', name: '_view', methods: 'POST', requirements: ['id' => '\d+'])]
    public function viewAction(Request $request, $id, EventDispatcherInterface $eventDispatcher, ParserContext $parserContext, SecurityContext $securityContext, CreditNoteModalPresenter $modalPresenter, CreditNoteLanguage $language)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::VIEW)) {
            return $response;
        }

        $creditNote = $this->findCreditNote((int) $id);

        $creditNote = $this->performCreditNote($eventDispatcher, $parserContext, $securityContext, $language, $creditNote);

        return $this->renderModal($request, $creditNote, $modalPresenter);
    }

    /**
     * Renders the credit-note edit/create modal fragment (loaded over AJAX into the modal body).
     */
    private function renderModal(Request $request, CreditNote $creditNote, CreditNoteModalPresenter $modalPresenter): Response
    {
        return $this->render('ajax/credit-note-modal', [
            'creditNote' => $creditNote,
            'modal' => $modalPresenter->build($creditNote, $request->getLocale()),
        ]);
    }

    #[Route('/credit-note/{id}/_update', name: '_update', methods: 'POST', requirements: ['id' => '\d+'])]
    public function updateAction(Request $request, $id, EventDispatcherInterface $eventDispatcher, ParserContext $parserContext, SecurityContext $securityContext, CreditNoteLanguage $language, CsrfTokenManagerInterface $csrfTokenManager)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::UPDATE)) {
            return $response;
        }

        $this->refuseWithoutToken($request, $csrfTokenManager);

        $creditNote = $this->findCreditNote((int) $id);

        try {
            $creditNote = $this->performCreditNote($eventDispatcher, $parserContext, $securityContext, $language, $creditNote);
        } catch (CreditNoteInvoiceAddressMissingException) {
            return $this->refuseWithoutInvoiceAddress($request, $creditNote);
        }

        $con = Propel::getServiceContainer()->getWriteConnection(CreditNoteTableMap::DATABASE_NAME);

        // use transaction because $criteria could contain info
        // for more than one table (I guess, conceivably)
        $con->beginTransaction();

        try {
            $creditNote->save();
            $con->commit();
            $this->logCreditNote(AccessManager::UPDATE, 'updated', $creditNote);
        } catch (CreditNoteExceedsOrderException $e) {
            $con->rollBack();
            $request->getSession()->getFlashBag()->add('danger', $this->exceedsOrderMessage($request, $e));
        } catch (CreditNoteLineExceedsOrderException $e) {
            $con->rollBack();
            $request->getSession()->getFlashBag()->add('danger', $this->lineExceedsOrderMessage($request, $e));
        } catch (CreditNoteLineTooPreciseException $e) {
            $con->rollBack();
            $request->getSession()->getFlashBag()->add('danger', $this->lineTooPreciseMessage($request, $e));
        } catch (\Exception $e) {
            $con->rollBack();
            throw $e;
        }

        return $this->redirectAfterSave($request, $creditNote);
    }

    /**
     * Back to the page the modal was opened from (`success-url`, sent by the modal script with
     * the tab to reopen as fragment), otherwise to the credit notes of the order, or of the
     * customer. Only a path of this shop is followed, in printable ASCII and without backslash:
     * the browser drops tabs and line breaks from an address, so "/\t/host" would become the
     * protocol-relative "//host" of another site.
     */
    private function redirectAfterSave(Request $request, ?CreditNote $creditNote): RedirectResponse
    {
        $successUrl = (string) ($request->request->get('success-url') ?? $request->query->get('success-url') ?? '');

        if (1 === preg_match('#^/(?!/)[\x21-\x5B\x5D-\x7E]*$#D', $successUrl)) {
            return new RedirectResponse($successUrl);
        }

        if (null !== $creditNote?->getOrderId()) {
            return new RedirectResponse($this->getRoute('admin.order.update.view', ['order_id' => $creditNote->getOrderId()], UrlGeneratorInterface::ABSOLUTE_PATH) . '#credit-note');
        }

        if (null !== $creditNote?->getCustomerId()) {
            return new RedirectResponse($this->getRoute('admin.customer.update.view', ['customer_id' => $creditNote->getCustomerId()], UrlGeneratorInterface::ABSOLUTE_PATH));
        }

        return new RedirectResponse($this->getRoute('credit_note_list', [], UrlGeneratorInterface::ABSOLUTE_PATH));
    }

    /**
     * Nothing is written, not even the empty address: the administrator goes back to the page
     * the modal was opened from with the reason.
     */
    private function refuseWithoutInvoiceAddress(Request $request, ?CreditNote $creditNote): RedirectResponse
    {
        $request->getSession()->getFlashBag()->add(
            'danger',
            $this->getTranslator()->trans('Please select an invoice address', [], CreditNoteModule::DOMAIN_MESSAGE)
        );

        return $this->redirectAfterSave($request, $creditNote);
    }

    #[Route('/credit-note/{id}/_delete', name: '_delete', methods: 'POST', requirements: ['id' => '\d+'])]
    public function deleteAction(Request $request, $id, Translator $translator, CsrfTokenManagerInterface $csrfTokenManager)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::DELETE)) {
            return $response;
        }

        $this->refuseWithoutToken($request, $csrfTokenManager);

        $creditNote = $this->findCreditNote((int) $id);

        if (!empty($creditNote->getInvoiceRef())) {
            if ($request->hasSession()) {
                $request->getSession()->getFlashBag()->set(
                    'danger',
                    $translator->trans("You can not delete this credit note", [], CreditNoteModule::DOMAIN_MESSAGE)
                );
            }
        } else {
            CreditNoteQuery::create()->filterById($id)->delete();
            $this->logCreditNote(AccessManager::DELETE, 'deleted', $creditNote);
        }

        return $this->redirectAfterSave($request, $creditNote);
    }

    /**
     * @param Request $request
     * @return \Thelia\Core\HttpFoundation\Response
     */
    #[Route('/credit-note/ajax/modal/create', name: '_ajax_create', methods: 'POST')]
    public function ajaxModalCreateAction(Request $request, EventDispatcherInterface $eventDispatcher, ParserContext $parserContext, SecurityContext $securityContext, CreditNoteModalPresenter $modalPresenter, CreditNoteLanguage $language)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::VIEW)) {
            return $response;
        }

        $creditNote = $this->performCreditNote($eventDispatcher, $parserContext, $securityContext, $language);

        // Said when the modal opens, not once the form is filled: the order field of the modal
        // only offers invoiced orders, so the form of such an order would be posted without it.
        if (null !== $refusal = $this->notInvoicedMessage($creditNote)) {
            return new Response('<div class="alert alert-danger" role="alert" data-testid="credit-note-order-not-invoiced">'.htmlspecialchars($refusal, \ENT_QUOTES).'</div>');
        }

        return $this->renderModal($request, $creditNote, $modalPresenter);
    }

    /**
     * Why no credit note can be created on the order of this one, when it was never invoiced.
     */
    private function notInvoicedMessage(CreditNote $creditNote): ?string
    {
        if (null === $creditNote->getOrder()) {
            return null;
        }

        try {
            (new CreditNoteOrderRules())->assertInvoiced($creditNote->getOrder());
        } catch (CreditNoteCreationException) {
            return $this->getTranslator()->trans(
                'Order %order% is not invoiced: no credit note can be created on it.',
                ['%order%' => $creditNote->getOrder()->getRef()],
                CreditNoteModule::DOMAIN_MESSAGE
            );
        }

        return null;
    }

    #[Route('/credit-note/pdf/invoice/{creditNoteId}/{browser}', name: '_invoice_pdf', methods: 'GET', requirements: ['creditNoteId' => '\d+', 'browser' => '[0|1|2]'])]
    public function generateInvoicePdfAction(
        int $creditNoteId,
        int $browser,
        SecurityContext $securityContext,
        CreditNotePdfRenderer $pdfRenderer,
        Translator $translator
    ): Response
    {
        if (!$securityContext->hasAdminUser()) {
            throw new NotFoundHttpException();
        }

        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::VIEW)) {
            return $response;
        }

        $creditNote = CreditNoteQuery::create()->findPk($creditNoteId);

        if (null === $creditNote || !$this->portfolio->reaches((int) $creditNote->getCustomerId()) || !$creditNote->getCreditNoteStatus()->getInvoiced()) {
            throw new NotFoundHttpException();
        }

        // browser = 2 serves the HTML the PDF is made of, to work on the document.
        if (2 === $browser) {
            return new Response($pdfRenderer->renderHtml($creditNote));
        }

        try {
            $pdf = $pdfRenderer->renderPdf($creditNote);

            if (null !== $pdf) {
                return $this->pdfResponse($pdf, (string) $creditNote->getInvoiceRef(), 200, 1 === $browser);
            }
        } catch (\Exception $e) {
            Tlog::getInstance()->error(
                sprintf(
                    'error during generating invoice pdf for credit note id : %d with message "%s"',
                    $creditNote->getId(),
                    $e->getMessage()
                )
            );
        }

        throw new TheliaProcessException(
           $translator->trans("We're sorry, this PDF invoice is not available at the moment.", [], CreditNoteModule::DOMAIN_MESSAGE)
        );
    }

    /**
     * A route that names a credit note never falls back on a new one: updating an unknown id
     * would otherwise write a credit note nobody asked for.
     */
    private function findCreditNote(int $id): CreditNote
    {
        $creditNote = CreditNoteQuery::create()->findPk($id) ?? throw new NotFoundHttpException();

        // The credit note of a customer out of the portfolio answers as a missing one.
        if (!$this->portfolio->reaches((int) $creditNote->getCustomerId())) {
            throw new NotFoundHttpException();
        }

        return $creditNote;
    }

    /**
     * The order, the customer and the address the form names: each must belong to a customer of the portfolio.
     */
    private function assertWithinPortfolio(Form $form): void
    {
        $customerIds = [(int) $form->get('customer_id')->getData() ?: null];

        if ($orderId = (int) $form->get('order_id')->getData()) {
            $customerIds[] = OrderQuery::create()->findPk($orderId)?->getCustomerId();
        }

        if ($addressId = (int) $form->get('invoice_address_id')->getData()) {
            $customerIds[] = AddressQuery::create()->findPk($addressId)?->getCustomerId();
        }

        foreach ($customerIds as $customerId) {
            if (null !== $customerId && !$this->portfolio->reaches((int) $customerId)) {
                throw new NotFoundHttpException();
            }
        }
    }

    /**
     * A credit note carries an amount the customer can use: reading or writing one takes the
     * right on the orders and on the module, both (checkAuth grants on every resource and
     * every module it is given). The configuration of the module keeps the module resource.
     */
    private function checkCreditNoteAuth(string $access): ?Response
    {
        return $this->checkAuth([AdminResources::ORDER], [CreditNoteModule::DOMAIN_MESSAGE], $access);
    }

    /**
     * A credit note is an amount granted to a customer: who wrote it, and when, is kept in the
     * administration log, on the order it refunds when it has one. The message is the record,
     * so it is not translated and its amounts keep the same format in every language.
     */
    private function logCreditNote(string $access, string $verb, CreditNote $creditNote): void
    {
        $order = $creditNote->getOrder();
        $customer = $creditNote->getCustomer();

        $this->adminLogAppend(
            AdminResources::ORDER,
            $access,
            \sprintf(
                'Credit note %s (ID %d) %s: status %s, %s %s with tax, %s, %s',
                $creditNote->getRef(),
                $creditNote->getId(),
                $verb,
                (string) $creditNote->getCreditNoteStatus()?->getCode(),
                number_format((float) $creditNote->getTotalPriceWithTax(), 2, '.', ''),
                (string) $creditNote->getCurrency()?->getCode(),
                null !== $order ? 'order '.$order->getRef() : 'no order',
                null !== $customer ? 'customer '.$customer->getRef() : 'no customer',
            ),
            $creditNote->getOrderId(),
        );
    }

    /**
     * The routes that write a credit note take the token the pages of the module carry
     * (`csrf_token('credit_note')`): a page of another site cannot make the browser of a
     * signed-in administrator create, change or delete one. The form itself is validated without
     * token, because the modal is also drawn from it before anything is written.
     */
    private function refuseWithoutToken(Request $request, CsrfTokenManagerInterface $csrfTokenManager): void
    {
        $token = $request->request->get('_token');

        if (!\is_string($token) || !$csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    /**
     * The quantities are written as the order sold them, in the language of the back-office:
     * "1,25 kg" for a line sold by measure, "2" for a line sold by the piece.
     */
    private function lineExceedsOrderMessage(Request $request, CreditNoteLineExceedsOrderException $exception): string
    {
        $formatter = new QuantityFormatter();
        $unitCode = UnitCode::tryFrom((string) $exception->unitCode);
        $locale = $request->getLocale();
        $quantity = static fn (float $quantity): string => $formatter->format($quantity, $exception->quantityDecimals, $unitCode, $locale);

        return $this->getTranslator()->trans(
            'The line "%line%" of order %order% holds %held%: %refunded% already refunded by its credit notes, %asked% asked.',
            [
                '%line%' => $exception->lineTitle,
                '%order%' => $exception->orderRef,
                '%held%' => $quantity($exception->held),
                '%refunded%' => $quantity($exception->refunded),
                '%asked%' => $quantity($exception->asked),
            ],
            CreditNoteModule::DOMAIN_MESSAGE
        );
    }

    /**
     * The step is written as the order sold the line, "0,01 kg"; the quantity asked keeps the
     * decimals it was typed with, "0,333 kg", up to the three a quantity is written with.
     */
    private function lineTooPreciseMessage(Request $request, CreditNoteLineTooPreciseException $exception): string
    {
        $formatter = new QuantityFormatter();
        $decimals = $exception->quantityDecimals;
        $unitCode = QuantityScale::isSoldByMeasure($decimals) ? UnitCode::tryFrom((string) $exception->unitCode) : null;
        $askedDecimals = $decimals + 1;

        while ($askedDecimals < QuantityScale::MAXIMUM_DECIMALS && !QuantityScale::fits($exception->asked, $askedDecimals)) {
            ++$askedDecimals;
        }

        return $this->getTranslator()->trans(
            'The line "%line%" of order %order% is refunded by steps of %step%: %asked% asked.',
            [
                '%line%' => $exception->lineTitle,
                '%order%' => $exception->orderRef,
                '%step%' => $formatter->format(QuantityScale::unscaled(1, $decimals), $decimals, $unitCode, $request->getLocale()),
                '%asked%' => $formatter->format($exception->asked, $askedDecimals, $unitCode, $request->getLocale()),
            ],
            CreditNoteModule::DOMAIN_MESSAGE
        );
    }

    /**
     * The amounts are written with the separators of the language of the back-office.
     */
    private function exceedsOrderMessage(Request $request, CreditNoteExceedsOrderException $exception): string
    {
        $numberFormat = NumberFormat::getInstance($request);

        return $this->getTranslator()->trans(
            'The credit notes on order %order% cannot exceed its total (%ceiling%): %granted% already granted, %amount% asked.',
            [
                '%order%' => $exception->orderRef,
                '%ceiling%' => $numberFormat->format($exception->ceiling, 2),
                '%granted%' => $numberFormat->format($exception->granted, 2),
                '%amount%' => $numberFormat->format($exception->asked, 2),
            ],
            CreditNoteModule::DOMAIN_MESSAGE
        );
    }

    /**
     * @return CreditNote
     */
    protected function performCreditNote(EventDispatcherInterface $eventDispatcher, ParserContext $parserContext, SecurityContext $securityContext, CreditNoteLanguage $language, ?CreditNote $creditNote = null)
    {
        if (null === $creditNote) {
            $creditNote = new CreditNote();
        }

        // No token in the form: the modal is drawn from it too. The routes that write check one
        // (refuseWithoutToken).
        $form = $this->createForm(CreditNoteCreateForm::getName(), FormType::class, [], ['csrf_protection' => false]);

        $formValidate = $this->validateForm($form, 'post');

        $this->assertWithinPortfolio($formValidate);

        if (null === $creditNote->getInvoiceRef()) {
            $this
                ->performType($formValidate, $creditNote)
                ->performOrder($formValidate, $creditNote)
                ->performCurrency($formValidate, $creditNote)
                ->performCustomer($formValidate, $creditNote)
                ->performInvoiceAddress($formValidate, $creditNote)
                ->performStatus($formValidate, $creditNote)
                ->performFreeAmounts($formValidate, $creditNote)
                ->performOrderProducts($formValidate, $creditNote)
                ->performDiscount($formValidate, $creditNote)
                ->performAmount($formValidate, $creditNote)
            ;
        }

        // The language only changes the printed document: it stays editable once the credit
        // note is numbered, like the comment.
        $this
            ->performLang($formValidate, $creditNote, $language)
            ->performAllowPartialUse($formValidate, $creditNote)
            ->performComment($formValidate, $creditNote, $securityContext);

        $parserContext->addForm($form);

        return $creditNote;
    }

    protected function performDiscount(Form $formValidate, CreditNote $creditNote)
    {
        $discountWithoutTax = $formValidate->get('discount_without_tax')->getData();
        $discountWithTax = $formValidate->get('discount_with_tax')->getData();

        if (null !== $creditNote->getOrder() && $creditNote->getCreditNoteType()->getCode() === CreditNoteHelper::TYPE_ORDER_FULL_REFUND) {
            (new CreditNoteOrderRules())->setFullRefundDiscount($creditNote, $creditNote->getOrder());
        } elseif (null !== $discountWithoutTax && null !== $discountWithTax) {
            $creditNote->setDiscountWithoutTax($discountWithoutTax);
            $creditNote->setDiscountWithTax($discountWithTax);
        } elseif (null === $creditNote->getOrder()) {
            $creditNote->setDiscountWithoutTax(0);
            $creditNote->setDiscountWithTax(0);
        }

        return $this;
    }

    protected function performInvoiceAddress(Form $formValidate, CreditNote $creditNote)
    {
        if (!empty($creditNote->getInvoiceRef())) {
            return $this;
        }

        $action = $formValidate->get('action')->getData();

        $invoiceAddressId = $formValidate->get('invoice_address_id')->getData();

        if ($action !== 'view') {
            $creditNoteAddress = $creditNote->getCreditNoteAddress();

            if (null === $creditNoteAddress) {
                $creditNoteAddress = new CreditNoteAddress();
            }

            if (null === $creditNote->getCustomer()) {
                $creditNoteAddress = new CreditNoteAddress();
            } elseif ($invoiceAddressId) {
                $address = AddressQuery::create()->findOneById((int)$invoiceAddressId);

                $customerTitle = $address->getCustomerTitle();

                $creditNoteAddress
                    ->setCustomerTitleId($customerTitle ? $customerTitle->getId() : null)
                    ->setAddress1($address->getAddress1())
                    ->setAddress2($address->getAddress2())
                    ->setAddress3($address->getAddress3())
                    ->setFirstname($address->getFirstname())
                    ->setLastname($address->getLastname())
                    ->setCity($address->getCity())
                    ->setZipcode($address->getZipcode())
                    ->setCompany($address->getCompany())
                    ->setCountryId($address->getCountry()->getId());
            } else {
                $invoiceAddressTitle = $formValidate->get('invoice_address_title')->getData();
                $invoiceAddressFirstname = $formValidate->get('invoice_address_firstname')->getData();
                $invoiceAddressLastname = $formValidate->get('invoice_address_lastname')->getData();
                $invoiceAddressCompany = $formValidate->get('invoice_address_company')->getData();
                $invoiceAddressAddress1 = $formValidate->get('invoice_address_address1')->getData();
                $invoiceAddressAddress2 = $formValidate->get('invoice_address_address2')->getData();
                $invoiceAddressZipcode = $formValidate->get('invoice_address_zipcode')->getData();
                $invoiceAddressCity = $formValidate->get('invoice_address_city')->getData();
                $invoiceAddressCountryId = $formValidate->get('invoice_address_country_id')->getData();

                $country = CountryQuery::create()->findOneById($invoiceAddressCountryId);

                $creditNoteAddress
                    ->setCustomerTitleId($invoiceAddressTitle)
                    ->setAddress1($invoiceAddressAddress1)
                    ->setAddress2($invoiceAddressAddress2)
                    ->setFirstname($invoiceAddressFirstname)
                    ->setLastname($invoiceAddressLastname)
                    ->setCity($invoiceAddressCity)
                    ->setZipcode($invoiceAddressZipcode)
                    ->setCompany($invoiceAddressCompany)
                    ->setCountryId(
                        $country ? $country->getId() : null
                    );
            }

            if (empty($creditNoteAddress->getLastname()) && ('create' === $action || 'update' === $action)) {
                throw new CreditNoteInvoiceAddressMissingException();
            }

            $creditNote->setCreditNoteAddress($creditNoteAddress);
        } elseif (null === $creditNote->getId()) {
            if (null !== $creditNote->getOrder() && null === $creditNote->getCreditNoteAddress()) {
                $address = $creditNote->getOrder()->getOrderAddressRelatedByInvoiceOrderAddressId();

                $customerTitle = $address->getCustomerTitle();

                $creditNoteAddress = new CreditNoteAddress();

                $creditNoteAddress
                    ->setCustomerTitleId($customerTitle ? $customerTitle->getId() : null)
                    ->setAddress1($address->getAddress1())
                    ->setAddress2($address->getAddress2())
                    ->setAddress3($address->getAddress3())
                    ->setFirstname($address->getFirstname())
                    ->setLastname($address->getLastname())
                    ->setCity($address->getCity())
                    ->setZipcode($address->getZipcode())
                    ->setCompany($address->getCompany())
                    ->setCountryId($address->getCountry()->getId());

                $creditNote->setCreditNoteAddress($creditNoteAddress);
            } else {
                $creditNote->setCreditNoteAddress(new CreditNoteAddress());
            }
        }

        return $this;
    }

    protected function performAmount(Form $formValidate, CreditNote $creditNote)
    {
        (new CreditNoteOrderRules())->setTotals($creditNote);

        return $this;
    }

    /**
     * A language the credit note cannot have (unknown, or inactive and not already its own) is
     * ignored: the credit note keeps its language. None chosen yet on a new credit note: the
     * default one is set on insert (CreditNoteListener).
     */
    protected function performLang(Form $formValidate, CreditNote $creditNote, CreditNoteLanguage $language)
    {
        $langId = (int) $formValidate->get('lang_id')->getData();

        if ($langId > 0 && $language->isSelectable($creditNote, $langId)) {
            $creditNote->setLangId($langId);
        }

        return $this;
    }

    /**
     * Whether the credit note may be spent over several purchases or only at once, for its
     * whole balance. Settled before it pays anything: once an order has consumed part of it,
     * the choice is no longer read. A form without the field leaves it as it is.
     */
    protected function performAllowPartialUse(Form $formValidate, CreditNote $creditNote)
    {
        $allowPartialUse = $formValidate->get('allow_partial_use')->getData();

        if (null === $allowPartialUse) {
            return $this;
        }

        $alreadyUsed = null !== $creditNote->getId()
            && OrderCreditNoteQuery::create()->filterByCreditNoteId($creditNote->getId())->exists();

        if (!$alreadyUsed) {
            $creditNote->setAllowPartialUse(1 === (int) $allowPartialUse);
        }

        return $this;
    }

    protected function performComment(Form $formValidate, CreditNote $creditNote, SecurityContext $securityContext)
    {
        $comment = trim((string) $formValidate->get('comment')->getData());

        if ('' !== $comment) {
            $creditNote->addCreditNoteComment(
                (new CreditNoteComment())
                    ->setComment($comment)
                    ->setAdminId($securityContext->getAdminUser()->getId())
            );
        }

        return $this;
    }

    protected function performOrder(Form $formValidate, CreditNote $creditNote)
    {
        /** @var int $orderId */
        $orderId = $formValidate->get('order_id')->getData();

        if (null !== $orderId && !empty($orderId)) {
            $order = OrderQuery::create()->findPk($orderId);

            $creditNote
                ->setOrder($order)
                ->setCustomer($order->getCustomer())
                ->setCurrency($order->getCurrency());
        }

        return $this;
    }

    protected function performCurrency(Form $formValidate, CreditNote $creditNote)
    {
        /** @var int $currencyId */
        $currencyId = $formValidate->get('currency_id')->getData();

        if (null !== $creditNote->getOrder()) {
            $creditNote->setCurrency($creditNote->getOrder()->getCurrency());
        } elseif ($creditNote->getCurrency() === null) {
            if (!empty($currencyId) && $currency = CurrencyQuery::create()->findPk($currencyId)) {
                $creditNote->setCurrency($currency);
            } else {
                $creditNote->setCurrency(CurrencyQuery::create()->findOneByByDefault(true));
            }
        }

        return $this;
    }

    protected function performCustomer(Form $formValidate, CreditNote $creditNote)
    {
        /** @var int $customerId */
        $customerId = $formValidate->get('customer_id')->getData();

        if (!empty($customerId) && null !== $customer = CustomerQuery::create()->findPk($customerId)) {
            $creditNote->setCustomer($customer);
        }

        return $this;
    }

    protected function performType(Form $formValidate, CreditNote $creditNote)
    {
        /** @var int $typeId */
        $typeId = $formValidate->get('type_id')->getData();

        if (!empty($typeId) && null !== $type = CreditNoteTypeQuery::create()->findPk($typeId)) {
            $creditNote->setCreditNoteType($type);
        } elseif (null === $creditNote->getTypeId()) {
            $creditNote->setCreditNoteType(CreditNoteTypeQuery::create()->findOne());
        }

        return $this;
    }

    protected function performStatus(Form $formValidate, CreditNote $creditNote)
    {
        /** @var int $statusId */
        $statusId = $formValidate->get('status_id')->getData();

        if (!empty($statusId) && null !== $status = CreditNoteStatusQuery::create()->findPk($statusId)) {
            $creditNote->setCreditNoteStatus($status);
        } elseif (null === $creditNote->getStatusId()) {
            $creditNote->setCreditNoteStatus(CreditNoteStatusQuery::create()->findOne());
        }

        return $this;
    }

    protected function performFreeAmounts(Form $formValidate, CreditNote $creditNote)
    {
        /** @var string[] $freeAmountTitles */
        $freeAmountTitles = $formValidate->get('free_amount_title')->getData();

        /** @var float[] $freeAmountPrices */
        $freeAmountPrices = $formValidate->get('free_amount_price')->getData();

        /** @var float[] $freeAmountPricesWithTax */
        $freeAmountPricesWithTax = $formValidate->get('free_amount_price_with_tax')->getData();

        /** @var int[] $freeAmountTaxRuleIds */
        $freeAmountTaxRuleIds = $formValidate->get('free_amount_tax_rule_id')->getData();

        /** @var string[] $freeAmountTaxRuleIds */
        $freeAmountIds = $formValidate->get('free_amount_id')->getData();

        /** @var string[] $freeAmountTypes */
        $freeAmountTypes = $formValidate->get('free_amount_type')->getData();

        /** @var string $freeAmountTypes */
        $action = $formValidate->get('action')->getData();

        foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
            if (empty($creditNoteDetail->getOrderProductId())) {
                foreach ($freeAmountTitles as $key => $freeAmountTitle) {
                    if ($freeAmountIds[$key] == $creditNoteDetail->getId()) {
                        $creditNoteDetail
                            ->setTitle($freeAmountTitle)
                            ->setPrice($freeAmountPrices[$key])
                            ->setTaxRuleId($freeAmountTaxRuleIds[$key])
                            ->setType($freeAmountTypes[$key])
                            ->setPriceWithTax($freeAmountPricesWithTax[$key]);
                    }
                }
            }
        }

        /**
         * @var int $key
         * @var int $freeAmountTitle
         */
        foreach ($freeAmountTitles as $key => $freeAmountTitle) {
            if (empty($freeAmountIds[$key])) {
                $creditNote->addCreditNoteDetail(
                    (new CreditNoteDetail())
                        ->setTitle($freeAmountTitle)
                        ->setPrice($freeAmountPrices[$key])
                        ->setTaxRuleId($freeAmountTaxRuleIds[$key])
                        ->setType($freeAmountTypes[$key])
                        ->setQuantity(1)
                        ->setPriceWithTax($freeAmountPricesWithTax[$key])
                );
            }
        }

        if ('refresh' === $action || $action === 'update') {
            foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
                $find = false;
                if (empty($creditNoteDetail->getOrderProductId())) {
                    foreach ($freeAmountTitles as $key => $freeAmountTitle) {
                        if ($freeAmountIds[$key] == $creditNoteDetail->getId()) {
                            $find = true;
                        }
                    }

                    if (!$find) {
                        $creditNote->removeCreditNoteDetail($creditNoteDetail);
                    }
                }
            }
        }

        // Once the lines the form no longer holds are gone: the postage just added is not in the form.
        if (null !== $creditNote->getOrder() && $creditNote->getCreditNoteType()->getCode() === CreditNoteHelper::TYPE_ORDER_FULL_REFUND) {
            (new CreditNoteOrderRules())->putShippingLine($creditNote, $creditNote->getOrder());
        }

        return $this;
    }

    /**
     * @param Form $formValidate
     * @param CreditNote $creditNote
     * @return $this
     */
    protected function performOrderProducts(Form $formValidate, CreditNote $creditNote)
    {
        if (null === $creditNote->getOrder()) {
            return $this;
        }

        /** @var string $freeAmountTypes */
        $action = $formValidate->get('action')->getData();

        /** @var array<int, string> $orderProductQuantities "1.25" for 1.25 kg of a line sold by measure */
        $orderProductQuantities = $formValidate->get('order_product_quantity')->getData();

        foreach ($creditNote->getOrder()->getOrderProducts() as $orderProduct) {
            $creditNoteDetail = null;
            if (null !== $creditNote->getId()) {
                $creditNoteDetail = CreditNoteDetailQuery::create()
                    ->filterByCreditNoteId($creditNote->getId())
                    ->filterByOrderProductId($orderProduct->getId())
                    ->findOne();
            }

            if (null === $creditNoteDetail) {
                $creditNoteDetail = new CreditNoteDetail;
            }

            if ($creditNote->getCreditNoteType()->getCode() === CreditNoteHelper::TYPE_ORDER_FULL_REFUND) {
                $creditNoteDetail->setQuantity((float) $orderProduct->getQuantity());
            } else {
                if (isset($orderProductQuantities[$orderProduct->getId()])) {
                    $creditNoteDetail->setQuantity((float) str_replace(',', '.', (string) $orderProductQuantities[$orderProduct->getId()]));
                }
            }

            if ((float) $creditNoteDetail->getQuantity() <= 0) {
                $creditNote->removeCreditNoteDetail($creditNoteDetail);
                continue;
            }

            (new CreditNoteOrderLine())->fill($creditNoteDetail, $orderProduct);

            $creditNote->addCreditNoteDetail(
                $creditNoteDetail
            );
        }

        if ($action === 'update') {
            foreach ($creditNote->getCreditNoteDetails() as $creditNoteDetail) {
                if ((float) $creditNoteDetail->getQuantity() === 0.0 && $creditNoteDetail->getType() === 'product') {
                    $creditNote->removeCreditNoteDetail($creditNoteDetail);
                }
            }
        }

        return $this;
    }

    /**
     * @param Request $request
     * @return JsonResponse
     * @throws \Propel\Runtime\Exception\PropelException
     */
    #[Route('/credit-note/ajax/search/customer', name: '_search_customer', methods: 'GET')]
    public function searchCustomerAction(Request $request)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::VIEW)) {
            return $response;
        }

        $customerQuery = CustomerQuery::create()
            ->innerJoinAddress()
            ->groupById()
            ->limit(20);

        $this->whereConcatRegex($customerQuery, [
            'customer.FIRSTNAME',
            'customer.LASTNAME',
            'customer.EMAIL',
            'address.COMPANY',
            'address.PHONE'
        ], $request->query->get('q'));

        $customerQuery
            ->withColumn(AddressTableMap::COL_COMPANY, 'COMPANY')
            ->withColumn(AddressTableMap::COL_ADDRESS1, 'ADDRESS')
            ->withColumn(AddressTableMap::COL_CITY, 'CITY')
            ->withColumn(AddressTableMap::COL_ZIPCODE, 'ZIPCODE')
            ->withColumn(AddressTableMap::COL_PHONE, 'PHONE');

        $this->portfolio->restrict($customerQuery, CustomerTableMap::COL_ID);

        $customers = $customerQuery->find();

        $json = [
            'incomplete_results' => count($customers) ? false : true,
            'items' => []
        ];

        /** @var Customer $customer */
        foreach ($customers as $customer) {
            $json['items'][] = [
                'id' => $customer->getId(),
                'company' => $customer->getVirtualColumn('COMPANY'),
                'firstname' => $customer->getFirstname(),
                'lastname' => $customer->getLastname(),
                'ref' => $customer->getRef(),
                'address' => $this->formatAddress($customer)
            ];
        }

        return new JsonResponse($json);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     * @throws \Propel\Runtime\Exception\PropelException
     */
    #[Route('/credit-note/ajax/search/order', name: '_search_order', methods: 'GET')]
    public function searchOrderAction(Request $request)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::VIEW)) {
            return $response;
        }

        $orderQuery = OrderQuery::create();

        $orderQuery->useOrderStatusQuery()
                ->filterById([1,5], Criteria::NOT_IN)
            ->endUse();

        if (null !== $customerId = $request->query->get('customerId')) {
            if ((int) $customerId > 0) {
                $orderQuery->filterByCustomerId((int) $customerId);
            }
        }

        $orderQuery->innerJoinOrderAddressRelatedByInvoiceOrderAddressId()
        ->groupById()
        ->limit(20);

        $this->whereConcatRegex($orderQuery, [
            'order.REF',
            'order_address.LASTNAME',
            'order_address.FIRSTNAME',
            'order_address.COMPANY',
            'order_address.PHONE'
        ], $request->query->get('q'));

        $orderQuery
            ->withColumn(OrderAddressTableMap::COL_FIRSTNAME, 'FIRSTNAME')
            ->withColumn(OrderAddressTableMap::COL_LASTNAME, 'LASTNAME')
            ->withColumn(OrderAddressTableMap::COL_COMPANY, 'COMPANY')
            ->withColumn(OrderAddressTableMap::COL_ADDRESS1, 'ADDRESS')
            ->withColumn(OrderAddressTableMap::COL_CITY, 'CITY')
            ->withColumn(OrderAddressTableMap::COL_ZIPCODE, 'ZIPCODE')
            ->withColumn(OrderAddressTableMap::COL_PHONE, 'PHONE');

        $this->portfolio->restrict($orderQuery, OrderTableMap::COL_CUSTOMER_ID);

        $orders = $orderQuery->find();

        $json = [
            'incomplete_results' => count($orders) ? false : true,
            'items' => []
        ];

        /** @var Order $order */
        foreach ($orders as $order) {
            $json['items'][] = [
                'id' => $order->getId(),
                'ref' => $order->getRef(),
                'company' => $order->getVirtualColumn('COMPANY'),
                'firstname' => $order->getVirtualColumn('FIRSTNAME'),
                'lastname' => $order->getVirtualColumn('LASTNAME'),
                'address' => $this->formatAddress($order),
            ];
        }

        return new JsonResponse($json);
    }

    #[Route('/module/credit-note/search', name: '_search_credit_note', methods: 'POST')]
    public function searchCreditNoteAction(Request $request, ParserContext $parserContext, Translator $translator)
    {
        if (null !== $response = $this->checkCreditNoteAuth(AccessManager::VIEW)) {
            return $response;
        }
        $baseForm = $this->createForm(CreditNoteSearchForm::getName());
        $error_message = false;

        try {
            $form = $this->validateForm($baseForm);

            $parameters = [];
            if (null !== $ref = $form->getData()['ref']) {
                $parameters['ref'] = $ref;
            }
            if (null !== $dateMax = $form->getData()['creditNoteDateMax']) {
                $parameters['creditNoteDateMax'] = $dateMax->format('Y-m-d');
            }
            if (null !== $dateMin = $form->getData()['creditNoteDateMin']) {
                $parameters['creditNoteDateMin'] = $dateMin->format('Y-m-d');
            }

            return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/credit-note', $parameters));

        } catch (FormValidationException $ex) {
            $error_message = $this->createStandardFormValidationErrorMessage($ex);
        } catch (\Exception $ex) {
            $error_message = $ex->getMessage();
        }

        if (false !== $error_message) {
            $this->setupFormErrorContext(
                $translator->trans("Searching credit notes", [], CreditNoteModule::DOMAIN_MESSAGE),
                $error_message,
                $baseForm,
                null
            );
        }
        $parserContext->addForm($baseForm);

        return $this->render(
            'credit-note-list',
            [
            ]
        );
    }

    /**
     * @param ActiveRecordInterface $model
     * @return mixed
     */
    protected function formatAddress(ActiveRecordInterface $model)
    {
        /** @var Order|Customer $model */
        return implode(' ', [$model->getVirtualColumn('ADDRESS'), $model->getVirtualColumn('ZIPCODE'), $model->getVirtualColumn('CITY')]);
    }
}
