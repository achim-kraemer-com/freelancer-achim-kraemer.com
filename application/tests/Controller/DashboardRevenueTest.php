<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Umsatz auf dem Dashboard: Auswahl vergangener Jahre. */
final class DashboardRevenueTest extends WebTestCase
{
    public function testPastYearsCanBeSelected(): void
    {
        $client = $this->clientWithPayments();
        $now    = (int) date('Y');

        $crawler = $client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#umsatz h2', 'Umsatz '.$now);
        self::assertSelectorTextContains('.revenue-totals', '100,00');
        // Auch das Jahr ohne Zahlung dazwischen steht zur Wahl.
        self::assertSame(
            [(string) $now, (string) ($now - 1), (string) ($now - 2)],
            $crawler->filter('.revenue-years a')->each(static fn ($a): string => $a->text()),
        );

        $client->clickLink((string) ($now - 2));
        self::assertSelectorTextContains('#umsatz h2', 'Umsatz '.($now - 2));
        self::assertSelectorTextContains('.revenue-totals', '250,00');
        self::assertSelectorTextSame('.revenue-years [aria-current]', (string) ($now - 2));
        // In einem vergangenen Jahr ist kein Monat der aktuelle.
        self::assertSelectorNotExists('.revenue-row.is-current');
    }

    public function testUnknownYearFallsBackToTheCurrentOne(): void
    {
        $client = $this->clientWithPayments();

        foreach (['1900', '9999', 'quatsch'] as $jahr) {
            $client->request('GET', '/dashboard?jahr='.$jahr);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('#umsatz h2', 'Umsatz '.date('Y'));
        }
    }

    private function clientWithPayments(): KernelBrowser
    {
        $client = static::createClient();
        $em     = static::getContainer()->get(EntityManagerInterface::class);

        $user     = (new User())->setEmail('umsatz@example.com')->setRoles(['ROLE_ADMIN'])->setPassword('x');
        $customer = (new Customer())->setFirstname('Test')->setLastname('Kunde')->setEmail('kunde@example.com');
        $em->persist($user);
        $em->persist($customer);

        $now = (int) date('Y');
        foreach ([[$now.'-01-01', '100.00'], [($now - 2).'-12-31', '250.00']] as [$paid, $amount]) {
            $em->persist((new Invoice())
                ->setNumber('UMSATZ-'.$paid)
                ->setCustomer($customer)
                ->setInvoiceDate(new \DateTime($paid))
                ->setPaidAt(new \DateTime($paid))
                ->setTotalAmount($amount)
                ->setStatus(Invoice::STATUS_PAID));
        }
        $em->flush();

        $client->loginUser($user);

        return $client;
    }
}
