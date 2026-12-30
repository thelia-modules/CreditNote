<?php

declare(strict_types=1);

namespace CreditNote\Tests\Integration;

use CreditNote\Model\CreditNote as CreditNoteModel;
use CreditNote\Model\CreditNoteQuery;
use CreditNote\Tests\Support\BackOfficeRouteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\SalesRepPortfolio;

/**
 * A sales representative (Thelia 3.5) sees and writes the credit notes of the customers of their portfolio only:
 * a customer, an order or a credit note out of it answers as one that does not exist.
 */
final class CreditNotePortfolioTest extends BackOfficeRouteTestCase
{
    private CreditNoteModel $mine;

    private CreditNoteModel $other;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(PortfolioResolver::class)) {
            self::markTestSkipped('Sales representative portfolios need Thelia 3.5.');
        }

        $this->mine = $this->creditNoteOfANewCustomer();
        $this->other = $this->creditNoteOfANewCustomer();

        $representative = $this->loginSuperAdmin();
        $representative->setIsSalesRep(1)->save();
        (new SalesRepPortfolio())->setAdminId($representative->getId())->setCustomerId($this->mine->getCustomerId())->save();
    }

    #[Test]
    public function theListShowsTheCreditNotesOfThePortfolioOnly(): void
    {
        $this->client->request('GET', '/admin/credit-note');
        $page = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString((string) $this->mine->getRef(), $page);
        self::assertStringNotContainsString((string) $this->other->getRef(), $page);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routesOfACreditNote(): iterable
    {
        yield 'modal' => ['POST', '/admin/credit-note/%d'];
        yield 'update' => ['POST', '/admin/credit-note/%d/_update'];
        yield 'delete' => ['POST', '/admin/credit-note/%d/_delete'];
        yield 'document' => ['GET', '/admin/credit-note/pdf/invoice/%d/2'];
    }

    #[Test]
    #[DataProvider('routesOfACreditNote')]
    public function aCreditNoteOutOfThePortfolioIsNotFound(string $method, string $uri): void
    {
        $token = $this->csrfToken();

        $this->client->request($method, \sprintf($uri, $this->other->getId()), ['_token' => $token]);

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertNotNull(CreditNoteQuery::create()->findPk($this->other->getId()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function postedIds(): iterable
    {
        yield 'an order' => ['order_id'];
        yield 'a customer' => ['customer_id'];
        yield 'an address' => ['invoice_address_id'];
    }

    #[Test]
    #[DataProvider('postedIds')]
    public function aNewCreditNoteCannotNameWhatIsOutOfThePortfolio(string $field): void
    {
        $value = match ($field) {
            'order_id' => $this->other->getOrderId(),
            'customer_id' => $this->other->getCustomerId(),
            default => $this->fixture->factory()->address($this->other->getCustomer())->getId(),
        };
        $count = CreditNoteQuery::create()->count();
        $payload = $this->creationOf($this->mine->getOrder(), [$field => $value]);

        foreach (['/admin/credit-note/create', '/admin/credit-note/ajax/modal/create'] as $uri) {
            $this->client->request('POST', $uri, $payload);

            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $uri);
        }

        self::assertSame($count, CreditNoteQuery::create()->count());
    }

    #[Test]
    public function theSearchesProposeThePortfolioOnly(): void
    {
        $this->client->request('GET', '/admin/credit-note/ajax/search/customer?q=diallo');
        self::assertSame([$this->mine->getCustomerId()], $this->foundIds());

        $this->client->request('GET', '/admin/credit-note/ajax/search/order?q=diallo');
        self::assertNotContains($this->other->getOrderId(), $this->foundIds());

        $this->client->request('GET', '/admin/credit-note/ajax/search/order?q=diallo&customerId='.$this->other->getCustomerId());
        self::assertSame([], $this->foundIds());
    }

    #[Test]
    public function theAdminApiStaysInsideThePortfolio(): void
    {
        $representative = $this->fixture->factory()->admin(['password' => 'password']);
        $representative->setIsSalesRep(1)->save();
        (new SalesRepPortfolio())->setAdminId($representative->getId())->setCustomerId($this->mine->getCustomerId())->save();
        $this->injector->clear();

        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        $this->client->request('POST', '/api/admin/login', server: $headers, content: json_encode(['username' => $representative->getLogin(), 'password' => 'password']));
        $headers['HTTP_AUTHORIZATION'] = 'Bearer '.json_decode((string) $this->client->getResponse()->getContent(), true)['token'];

        $this->client->request('GET', '/api/admin/credit_notes', server: $headers);
        self::assertSame([$this->mine->getId()], array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'id'));

        $this->client->request('GET', '/api/admin/credit_notes/'.$this->other->getId(), server: $headers);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $count = CreditNoteQuery::create()->count();
        $this->client->request('POST', '/api/admin/credit_notes', server: $headers, content: json_encode(['orderId' => $this->other->getOrderId(), 'type' => 'order_full_refund']));
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame($count, CreditNoteQuery::create()->count());
    }

    /**
     * @return list<int>
     */
    private function foundIds(): array
    {
        return array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['items'], 'id');
    }

    private function creditNoteOfANewCustomer(): CreditNoteModel
    {
        $customer = $this->fixture->customer();
        // The customer search reads the address book.
        $this->fixture->factory()->address($customer);
        $order = $this->fixture->paidOrder($customer);
        $creditNote = $this->fixture->creditNote($customer, $order, 'accepted');
        $creditNote->save();

        return $creditNote;
    }
}
