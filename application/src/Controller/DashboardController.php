<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Invoice;
use App\Entity\Task;
use App\Repository\CustomerRepository;
use App\Repository\InvoiceRepository;
use App\Repository\TaskRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class DashboardController extends AbstractController
{
    #[Route('/dashboard', name: 'app_dashboard')]
    #[IsGranted('ROLE_USER')]
    public function index(
        Request $request,
        CustomerRepository $customers,
        InvoiceRepository $invoices,
        TaskRepository $tasks,
    ): Response {
        // Non-admin users only get the plain welcome screen.
        if (!$this->isGranted('ROLE_ADMIN')) {
            return $this->render('dashboard/index.html.twig');
        }

        $openInvoices = $invoices->findOpen();
        $openTasks    = $tasks->findOpen();

        $openInvoiceTotal = array_sum(array_map(
            static fn (Invoice $invoice): float => (float) $invoice->getTotalAmount(),
            $openInvoices,
        ));
        $openTaskTotal = array_sum(array_map(
            static fn (Task $task): float => $task->getCost(),
            $openTasks,
        ));

        $overdueInvoices = $invoices->findOverdue();
        $overdueTotal    = array_sum(array_map(
            static fn (Invoice $invoice): float => (float) $invoice->getTotalAmount(),
            $overdueInvoices,
        ));

        // Jahresauswahl: vom ersten Jahr mit Zahlungseingang bis heute. Alles
        // andere in ?jahr= faellt auf das laufende Jahr zurueck.
        $currentYear  = (int) date('Y');
        $firstYear    = min($invoices->firstRevenueYear() ?? $currentYear, $currentYear);
        $revenueYears = range($currentYear, $firstYear);
        $year         = (int) $request->query->get('jahr', (string) $currentYear);
        if (!\in_array($year, $revenueYears, true)) {
            $year = $currentYear;
        }

        $month          = (int) date('n');
        $monthlyRevenue = $invoices->getMonthlyRevenue($year);
        $revenueYear    = array_sum($monthlyRevenue);
        $revenueMonth   = $monthlyRevenue[$month] ?? 0.0;

        $recentCustomers = $customers->findRecentActive(5);
        $projectCounts   = $customers->projectCountsByCustomer(
            array_map(static fn ($customer): int => $customer->getId(), $recentCustomers),
        );

        return $this->render('dashboard/index.html.twig', [
            'year'             => $year,
            'revenueYears'     => $revenueYears,
            // Nur im laufenden Jahr gibt es einen "aktuellen" Monat.
            'currentMonth'     => $year === $currentYear ? $month : null,
            'monthlyRevenue'   => $monthlyRevenue,
            'revenueYear'      => $revenueYear,
            'revenueMonth'     => $revenueMonth,
            'recentCustomers'  => $recentCustomers,
            'projectCounts'    => $projectCounts,
            'activeCustomers'  => $customers->countActive(),
            'openInvoices'     => $openInvoices,
            'openInvoiceTotal' => $openInvoiceTotal,
            'overdueInvoices'  => $overdueInvoices,
            'overdueTotal'     => $overdueTotal,
            'openTasks'        => $openTasks,
            'openTaskTotal'    => $openTaskTotal,
        ]);
    }
}
