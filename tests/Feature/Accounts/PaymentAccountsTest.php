<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Exceptions\AccountBookingException;
use App\Exceptions\GroupMismatchException;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Accounts\PaymentAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PaymentAccounts: Konto der Zahlungen einer Rechnung (Defaultkonto, angegebenes Konto,
 * vorhandene Zuordnungen) – gemeinsame Logik von Seeder, Web und REST-API.
 */
class PaymentAccountsTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    /**
     * Rechnung mit einer Zahlung vom Konto "Kasse" (bzw. ohne Zahlung).
     */
    private function invoiceWithPayment(?string $paymentDate, string $paidFrom = 'Kasse'): Invoice
    {
        $payment = $this->bookedCost($this->makeAccount($paidFrom), 25, $paymentDate ?? self::START);

        if ($paymentDate === null) {
            $payment->delete();
        }

        return $payment->invoice;
    }

    private function accountsOf(Invoice $invoice): array
    {
        return $invoice->payments()->with('account')->get()->map(fn (InvoicePayment $payment) => $payment->account?->name)->all();
    }

    // KI-generiert
    public function test_without_a_requested_account_an_existing_assignment_is_kept(): void
    {
        $this->makeKontosystem();
        $this->makeAccount('Giro')->update(['is_default' => true]);
        $invoice = $this->invoiceWithPayment('2026-02-01');

        app(PaymentAccounts::class)->assignToInvoice($invoice, null);

        $this->assertSame(['Kasse'], $this->accountsOf($invoice));
    }

    // KI-generiert
    public function test_a_payment_without_account_gets_the_default_account(): void
    {
        $this->makeKontosystem();
        $this->makeAccount('Giro')->update(['is_default' => true]);
        $invoice = $this->invoiceWithPayment('2026-02-01');
        $invoice->payments()->update(['account_id' => null]);

        app(PaymentAccounts::class)->assignToInvoice($invoice, null);

        $this->assertSame(['Giro'], $this->accountsOf($invoice));
    }

    // KI-generiert
    public function test_a_requested_account_replaces_another_one(): void
    {
        $this->makeKontosystem();
        $giro = $this->makeAccount('Giro');
        $invoice = $this->invoiceWithPayment('2026-02-01');

        app(PaymentAccounts::class)->assignToInvoice($invoice, $giro);

        $this->assertSame(['Giro'], $this->accountsOf($invoice));
    }

    // KI-generiert
    public function test_a_requested_account_is_checked_even_without_payments(): void
    {
        $this->makeKontosystem();
        $invoice = $this->invoiceWithPayment(null);
        $foreign = $this->makeAccount('Fremd', managementGroup: $this->foreignManagementGroup());

        $this->expectException(GroupMismatchException::class);

        app(PaymentAccounts::class)->assignToInvoice($invoice, $foreign);
    }

    // KI-generiert
    public function test_an_account_without_kontosystem_is_rejected_and_none_is_assigned_otherwise(): void
    {
        $this->makeKontosystem(enabled: false);
        $invoice = $this->invoiceWithPayment('2026-02-01');
        $invoice->payments()->update(['account_id' => null]);

        app(PaymentAccounts::class)->assignToInvoice($invoice, null);
        $this->assertSame([null], $this->accountsOf($invoice));
        $this->assertNull(app(PaymentAccounts::class)->defaultFor($invoice->costable));

        $this->expectException(AccountBookingException::class);
        app(PaymentAccounts::class)->assignToInvoice($invoice, $this->makeAccount('Giro'));
    }

    // KI-generiert
    public function test_the_first_account_serves_as_default_when_none_is_marked(): void
    {
        $this->makeKontosystem();
        $this->makeAccount('Erstes');
        $invoice = $this->invoiceWithPayment('2026-02-01');
        $invoice->payments()->update(['account_id' => null]);
        $invoice->costable->accounts()->where('name', 'Kasse')->delete();

        app(PaymentAccounts::class)->assignToInvoice($invoice->fresh(), null);

        $this->assertSame(['Erstes'], $this->accountsOf($invoice));
    }

    // KI-generiert
    public function test_without_any_account_the_default_is_none_but_assigning_fails(): void
    {
        $this->makeKontosystem();
        $invoice = $this->invoiceWithPayment('2026-02-01');
        $invoice->payments()->update(['account_id' => null]);
        $invoice->costable->accounts()->delete();

        $this->assertNull(app(PaymentAccounts::class)->defaultFor($invoice->costable));
        $this->assertNull(app(PaymentAccounts::class)->defaultFor(null));

        $this->expectException(AccountBookingException::class);
        app(PaymentAccounts::class)->assignToInvoice($invoice->fresh(), null);
    }

    // KI-generiert
    public function test_deleting_an_account_keeps_its_payments(): void
    {
        $this->makeKontosystem();
        $invoice = $this->invoiceWithPayment('2026-02-01');

        $invoice->costable->accounts()->where('name', 'Kasse')->delete();

        $this->assertSame([null], $this->accountsOf($invoice));
    }
}
