<?php

namespace App\Services\Navigation;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\BillingTemplate;
use App\Models\FixedAsset;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoiceSeries;
use App\Models\Lease;
use App\Models\LeaseInterval;
use App\Models\MaintenanceContract;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Hierarchisches Zurück: der Brotkrumen-Pfad der aktuellen Seite, z. B.
 * Verwaltungsgruppen › Musterstraße 1 › Haus › Wohnung › Mietvertrag. Er folgt der
 * Verwaltungsstruktur; was an einem Objekt hängt (Rechnung, Forderung, Konto …), steht
 * unter diesem Objekt. Seiten ohne Elternseite (Übersichten) bekommen keinen Pfad.
 * Objekte aus der Adresse (z. B. ?lease_id= beim Anlegen) erscheinen nur, wenn der
 * Benutzer sie sehen darf.
 */
final class BreadcrumbTrail
{
    /** Ein Pfad erscheint erst ab dieser Länge – eine Übersicht allein ist keiner. */
    private const MIN_LENGTH = 2;

    /** Datumsformat in Bezeichnungen wie „Rechnung 05.01.2026“ (wie in den Listen). */
    private const DATE_FORMAT = 'd.m.Y';

    /** Ressource => Routenparameter des Objekts (Anzeigen/Bearbeiten). */
    private const RESOURCES = [
        'management-groups' => 'managementGroup', 'management-units' => 'managementUnit', 'rental-units' => 'rentalUnit',
        'leases' => 'lease', 'invoices' => 'invoice', 'invoice-series' => 'invoiceSeries', 'settlement-claims' => 'settlementClaim',
        'special-advance-payments' => 'specialAdvancePayment', 'fixed-assets' => 'fixedAsset',
        'lease-intervals' => 'leaseInterval', 'maintenance-contracts' => 'maintenanceContract', 'accounts' => 'account',
        'account-transfers' => 'accountTransfer', 'balance-bookings' => 'balanceBooking', 'external-repayments' => 'externalRepayment',
        'groups' => 'group', 'invoice-issuers' => 'invoiceIssuer', 'invoice-issuer-accounts' => 'invoiceIssuerAccount',
        'tenants' => 'tenant', 'billing-templates' => 'billingTemplate', 'themes' => 'theme', 'users' => 'user',
    ];

    /** Ressourcen mit Übersicht (Route "<ressource>.index"); die in RESTRICTED_INDEXES nur mit Berechtigung. */
    private const INDEXES = [
        'management-groups', 'invoices', 'invoice-series', 'groups', 'invoice-issuers', 'tenants',
        'billing-templates', 'themes', 'users', 'cost-categories', 'leases',
    ];

    /** Übersichten, die nicht jeder sehen darf: Ressource => Modell für die Policy (viewAny). */
    private const RESTRICTED_INDEXES = ['users' => User::class];

    /** Ressource => [Parameter in der Adresse, Modell] des Elternobjekts beim Anlegen (erster Treffer gilt). */
    private const CREATE_PARENTS = [
        'accounts' => [['management_group_id', ManagementGroup::class]],
        'billing-intervals' => [['management_group_id', ManagementGroup::class]],
        'maintenance-contracts' => [['management_group_id', ManagementGroup::class]],
        'fixed-assets' => [['management_group_id', ManagementGroup::class]],
        'management-units' => [['management_group_id', ManagementGroup::class]],
        'rental-units' => [['management_unit_id', ManagementUnit::class]],
        'leases' => [['rental_unit_id', RentalUnit::class]],
        'lease-intervals' => [['lease_id', Lease::class]],
        'invoices' => [['lease_id', Lease::class]],
        'settlement-claims' => [['lease_id', Lease::class], ['rental_unit_id', RentalUnit::class]],
        'special-advance-payments' => [['lease_id', Lease::class]],
        'invoice-issuer-accounts' => [['invoice_issuer_id', InvoiceIssuer::class]],
    ];

    /** Unterseiten eines Objekts: Route => Routenparameter des Objekts (null: unter der Template-Übersicht). */
    private const SUBPAGES = [
        'groups.administration' => 'group', 'groups.annual-statement' => 'group',
        'management-groups.annual-statement' => 'managementGroup', 'management-groups.tax-overview' => 'managementGroup',
        'account-overview.show' => 'managementGroup', 'balance-bookings.index' => 'managementGroup',
        'management-groups.landlord.edit' => 'managementGroup', 'billing-templates.help' => null,
        'fixed-assets.index' => 'managementGroup',
    ];

    public function __construct(private readonly Gate $gate) {}

    /**
     * @return list<Breadcrumb>
     */
    public function forRequest(Request $request): array
    {
        $route = $request->route();

        if (! $route instanceof Route || $route->getName() === null) {
            return [];
        }

        $trail = $this->build($route->getName(), $route, $request);

        if (count($trail) < self::MIN_LENGTH) {
            return [];
        }

        $trail[] = array_pop($trail)->asCurrent();

        return $trail;
    }

    /**
     * @return list<Breadcrumb>
     */
    private function build(string $name, Route $route, Request $request): array
    {
        if (array_key_exists($name, self::SUBPAGES)) {
            return $this->subpage($name, $route);
        }

        [$resource, $action] = array_pad(explode('.', $name, 2), 2, null);

        return match ($action) {
            'show' => $this->chainOfParameter($resource, $route),
            'edit' => [...$this->chainOfParameter($resource, $route), new Breadcrumb(__('Bearbeiten'))],
            'create' => [...$this->createParent($resource, $request), new Breadcrumb(__('Neu'))],
            default => [],
        };
    }

    /**
     * @return list<Breadcrumb>
     */
    private function subpage(string $name, Route $route): array
    {
        $parameter = self::SUBPAGES[$name];
        $model = $parameter === null ? null : $route->parameter($parameter);
        $parent = $model instanceof Model ? $this->chainOf($model) : $this->index('billing-templates');

        return [...$parent, new Breadcrumb($this->subpageLabel($name))];
    }

    private function subpageLabel(string $name): string
    {
        return match ($name) {
            'groups.administration' => __('Administration'),
            'groups.annual-statement', 'management-groups.annual-statement' => __('Jahresabschluss'),
            'management-groups.tax-overview' => __('Steuerübersicht'),
            'account-overview.show' => __('Kontoübersicht'),
            'balance-bookings.index' => __('Saldenbuchungen'),
            'management-groups.landlord.edit' => __('Vermieter'),
            'fixed-assets.index' => __('Anlageverzeichnis'),
            default => __('Hilfe: Templates schreiben'),
        };
    }

    /**
     * @return list<Breadcrumb>
     */
    private function chainOfParameter(string $resource, Route $route): array
    {
        $model = isset(self::RESOURCES[$resource]) ? $route->parameter(self::RESOURCES[$resource]) : null;

        return $model instanceof Model ? $this->chainOf($model) : [];
    }

    /**
     * Beim Anlegen: das Elternobjekt aus der Adresse – nur, wenn der Benutzer es sehen
     * darf –, sonst die Übersicht der Ressource.
     *
     * @return list<Breadcrumb>
     */
    private function createParent(string $resource, Request $request): array
    {
        foreach (self::CREATE_PARENTS[$resource] ?? [] as [$parameter, $class]) {
            $id = filter_var($request->query($parameter), FILTER_VALIDATE_INT);
            $parent = $id === false ? null : $class::find($id);

            if ($parent !== null && $this->gate->allows('view', $parent)) {
                return $this->chainOf($parent);
            }
        }

        return $this->index($resource);
    }

    /**
     * @return list<Breadcrumb>
     */
    private function index(string $resource): array
    {
        $restrictedTo = self::RESTRICTED_INDEXES[$resource] ?? null;

        if (! in_array($resource, self::INDEXES, true) || ($restrictedTo !== null && $this->gate->denies('viewAny', $restrictedTo))) {
            return [];
        }

        return [new Breadcrumb($this->indexLabel($resource), route("{$resource}.index"))];
    }

    private function indexLabel(string $resource): string
    {
        return match ($resource) {
            'management-groups' => __('Verwaltungsgruppen'),
            'invoices' => __('Rechnungen'),
            'invoice-series' => __('Rechnungsserien'),
            'groups' => __('Gruppen'),
            'invoice-issuers' => __('Rechnungssteller'),
            'tenants' => __('Mieter'),
            'billing-templates' => __('Abrechnungs-Templates'),
            'themes' => __('Themes'),
            'users' => __('Benutzer'),
            'cost-categories' => __('Kostenkategorien'),
            default => __('Mietverträge'),
        };
    }

    /**
     * Der Pfad bis einschließlich des Objekts.
     *
     * @return list<Breadcrumb>
     */
    private function chainOf(Model $model): array
    {
        return match (true) {
            $model instanceof ManagementGroup => [...$this->index('management-groups'), new Breadcrumb($this->managementGroupLabel($model), route('management-groups.show', $model))],
            $model instanceof ManagementUnit => [...$this->chainOf($model->managementGroup), new Breadcrumb($model->street, route('management-units.show', $model))],
            $model instanceof RentalUnit => [...$this->chainOf($model->managementUnit), new Breadcrumb($model->label(), route('rental-units.show', $model))],
            $model instanceof Lease => [...$this->chainOf($model->rentalUnit), new Breadcrumb($this->leaseLabel($model), route('leases.show', $model))],
            default => $this->chainOfAttached($model),
        };
    }

    /**
     * Objekte, die an einem Objekt der Verwaltungsstruktur oder einer Übersicht hängen.
     *
     * @return list<Breadcrumb>
     */
    private function chainOfAttached(Model $model): array
    {
        return match (true) {
            $model instanceof Invoice => [...$this->costableChain($model->costable, 'invoices'), new Breadcrumb($this->dated(__('Rechnung'), $model->invoice_date), route('invoices.show', $model))],
            $model instanceof InvoiceSeries => [...$this->costableChain($model->costable, 'invoice-series'), new Breadcrumb($model->label(), route('invoice-series.show', $model))],
            $model instanceof SettlementClaim => [...$this->chainOf($model->lease ?? $model->rentalUnit), new Breadcrumb($this->dated(__('Forderung'), $model->date))],
            $model instanceof SpecialAdvancePayment => [...$this->chainOf($model->lease), new Breadcrumb($this->dated(__('Sondervorauszahlung'), $model->date))],
            $model instanceof LeaseInterval => [...$this->chainOf($model->lease), new Breadcrumb($this->dated(__('Mietintervall'), $model->start_date))],
            $model instanceof MaintenanceContract => [...$this->chainOf($model->managementGroup), new Breadcrumb($model->name)],
            $model instanceof FixedAsset => [...$this->fixedAssets($model->managementGroup), new Breadcrumb($model->description, route('fixed-assets.show', $model))],
            $model instanceof Account => [...$this->chainOf($model->managementGroup), new Breadcrumb($model->name, route('accounts.show', $model))],
            $model instanceof AccountTransfer => [...$this->chainOf($model->fromAccount->managementGroup), new Breadcrumb($this->dated(__('Umbuchung'), $model->transfer_date))],
            $model instanceof AccountBalanceBooking => [...$this->balanceBookings($model->account->managementGroup), new Breadcrumb($this->dated(__('Saldenbuchung'), $model->booking_date))],
            $model instanceof AccountExternalRepayment => [...$this->chainOf($model->account), new Breadcrumb(__('Rückzahlung'))],
            default => $this->chainOfMasterData($model),
        };
    }

    /**
     * Stammdaten und Verwaltung: unter ihrer Übersicht.
     *
     * @return list<Breadcrumb>
     */
    private function chainOfMasterData(Model $model): array
    {
        return match (true) {
            $model instanceof InvoiceIssuerAccount => [...$this->chainOf($model->invoiceIssuer), new Breadcrumb($model->label())],
            $model instanceof InvoiceIssuer => [...$this->index('invoice-issuers'), new Breadcrumb($model->fullName(), route('invoice-issuers.show', $model))],
            $model instanceof Tenant => [...$this->index('tenants'), new Breadcrumb($model->fullName(), route('tenants.show', $model))],
            $model instanceof Group => [...$this->index('groups'), new Breadcrumb($model->name, route('groups.show', $model))],
            $model instanceof BillingTemplate => [...$this->index('billing-templates'), new Breadcrumb($model->name, route('billing-templates.show', $model))],
            $model instanceof Theme => [...$this->index('themes'), new Breadcrumb($model->name)],
            $model instanceof User => [...$this->index('users'), new Breadcrumb($model->name, route('users.show', $model))],
            default => [],
        };
    }

    /**
     * Rechnungen und Serien stehen unter ihrer Zuordnung; ohne sichtbare Zuordnung unter
     * ihrer Übersicht.
     *
     * @return list<Breadcrumb>
     */
    private function costableChain(?Model $costable, string $resource): array
    {
        return $costable !== null && $this->gate->allows('view', $costable) ? $this->chainOf($costable) : $this->index($resource);
    }

    /**
     * @return list<Breadcrumb>
     */
    private function balanceBookings(ManagementGroup $managementGroup): array
    {
        return [...$this->chainOf($managementGroup), new Breadcrumb(__('Saldenbuchungen'), route('balance-bookings.index', $managementGroup))];
    }

    /**
     * @return list<Breadcrumb>
     */
    private function fixedAssets(ManagementGroup $managementGroup): array
    {
        return [...$this->chainOf($managementGroup), new Breadcrumb(__('Anlageverzeichnis'), route('fixed-assets.index', $managementGroup))];
    }

    private function managementGroupLabel(ManagementGroup $managementGroup): string
    {
        return $managementGroup->description ?: __('Verwaltungsgruppe').' #'.$managementGroup->id;
    }

    private function leaseLabel(Lease $lease): string
    {
        $tenants = $lease->tenantNames();

        return $tenants === '' ? __('Mietvertrag') : __('Mietvertrag').': '.$tenants;
    }

    private function dated(string $label, mixed $date): string
    {
        return $date instanceof \DateTimeInterface ? $label.' '.$date->format(self::DATE_FORMAT) : $label;
    }
}
