<?php

namespace App\Models;

use App\Observers\CostObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Kostenzeile: die Zuordnung eines Betrags eines Termins (period_date) einer Rechnung zu
 * Kategorie, Abrechnungsintervall und Zuordnungsebene (costable). Reine Zuordnung – ob
 * und wann bezahlt wurde, steht in den Zahlungen des Termins (Konzept.md "#### Zahlungen",
 * App\Services\Payments\InvoiceTerms).
 */
#[Fillable(['invoice_id', 'costable_type', 'costable_id', 'billing_interval_id', 'cost_category_id', 'amount', 'period_date', 'note', 'invoice_series_id'])]
#[ObservedBy(CostObserver::class)]
class Cost extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'period_date' => 'date',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function costable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Die Serie, deren Prognose diese Zeile ist (Konzept.md "#### Serie") – eine solche
     * Zeile hat keine Rechnung und wird nie gebucht.
     *
     * @return BelongsTo<InvoiceSeries, $this>
     */
    public function invoiceSeries(): BelongsTo
    {
        return $this->belongsTo(InvoiceSeries::class);
    }

    /**
     * Prognosezeile einer Serie (statt Kostenzeile einer Rechnung)?
     */
    public function isSeriesForecast(): bool
    {
        return $this->invoice_series_id !== null;
    }

    /**
     * @return BelongsTo<BillingInterval, $this>
     */
    public function billingInterval(): BelongsTo
    {
        return $this->belongsTo(BillingInterval::class);
    }

    /**
     * @return BelongsTo<CostCategory, $this>
     */
    public function costCategory(): BelongsTo
    {
        return $this->belongsTo(CostCategory::class);
    }

    /**
     * The ManagementGroup this cost's costable belongs to, used to resolve which
     * Konten (accounts) are selectable for it when the Kontensystem is enabled.
     */
    public function managementGroup(): ?ManagementGroup
    {
        return match (true) {
            $this->costable instanceof ManagementGroup => $this->costable,
            $this->costable instanceof ManagementUnit => $this->costable->managementGroup,
            $this->costable instanceof RentalUnit => $this->costable->managementUnit->managementGroup,
            $this->costable instanceof Lease => $this->costable->rentalUnit->managementUnit->managementGroup,
            default => null,
        };
    }

    /**
     * Display label for this cost's own costable (Zuordnung), e.g. "Mieteinheit:
     * Garage" – mirrors Invoice::costableLabel(), but for the Cost's own costable_type/
     * costable_id rather than its parent Invoice's: a "Kostenzeile hinzufügen" can
     * assign a cost to a different costable than the Rechnung's own (e.g. splitting a
     * Sammelrechnung across several Mieteinheiten), so the two can genuinely differ.
     */
    public function costableLabel(): string
    {
        return match (true) {
            $this->costable instanceof ManagementGroup => 'Verwaltungsgruppe: '.($this->costable->description ?? "#{$this->costable->id}"),
            $this->costable instanceof ManagementUnit => 'Verwaltungseinheit: '.$this->costable->street,
            $this->costable instanceof RentalUnit => 'Mieteinheit: '.$this->costable->label(),
            $this->costable instanceof Lease => 'Mietvertrag: '.$this->costable->tenantNames(),
            default => '–',
        };
    }

    /**
     * Just the "Zuordnungsebene" name (Konzept.md "#### Template": Buchungen-Übersicht
     * "gruppiert nach Zuordnungsebene und danach nach Kategorie") – the same four levels
     * as costableLabel(), but without the instance-specific detail after the colon, so
     * bookings from different Verwaltungseinheiten/Mieteinheiten still group under one
     * shared "Verwaltungseinheit"/"Mieteinheit" heading.
     */
    public function assignmentLevelLabel(): string
    {
        return match (true) {
            $this->costable instanceof ManagementGroup => 'Verwaltungsgruppe',
            $this->costable instanceof ManagementUnit => 'Verwaltungseinheit',
            $this->costable instanceof RentalUnit => 'Mieteinheit',
            $this->costable instanceof Lease => 'Mietvertrag',
            default => '–',
        };
    }
}
