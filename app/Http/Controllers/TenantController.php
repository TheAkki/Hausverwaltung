<?php

namespace App\Http\Controllers;

use App\Http\Requests\CopyTenantRequest;
use App\Http\Requests\MoveTenantRequest;
use App\Models\Group;
use App\Models\Tenant;
use App\Rules\TenantGroupChangeAllowed;
use App\Rules\ValidIban;
use App\Services\GroupOwnership\TenantGroupTransfer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Manages CRUD operations for tenants, including their leases, and copying or moving a
 * tenant into another Benutzergruppe.
 */
class TenantController extends Controller
{
    private const PER_PAGE = 20;

    /** Session-Schlüssel der Erfolgsmeldung nach Kopieren oder Verschieben. */
    public const TRANSFER_STATUS = 'tenant-transfer-status';

    public function __construct()
    {
        $this->authorizeResource(Tenant::class, 'tenant');
    }

    /**
     * Mieter nach der Gruppe, in der sie angelegt sind (alphabetisch), darin nach Name.
     * $countsByGroup: Anzahl je Gruppe über alle Seiten, für die Kopfzeile der Gruppe.
     */
    public function index(Request $request): View
    {
        $visible = fn () => Tenant::visibleTo($request->user());

        $tenants = $visible()
            ->with('userGroup')
            ->orderBy(Group::select('name')->whereColumn('groups.id', 'tenants.user_group_id'))
            ->orderBy('user_group_id')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(self::PER_PAGE);

        $countsByGroup = $visible()
            ->selectRaw('user_group_id, count(*) as tenant_count')
            ->groupBy('user_group_id')
            ->pluck('tenant_count', 'user_group_id');

        return view('tenants.index', compact('tenants', 'countsByGroup'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request): View
    {
        $userGroups = $request->user()->writableGroups();

        return view('tenants.create', compact('userGroups'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'user_group_id' => ['required', 'exists:groups,id'],
            'salutation' => ['nullable', 'in:Herr,Frau'],
            'last_name' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'street' => ['required', 'string', 'max:255'],
            'postal_code' => ['required', 'string', 'max:20'],
            'city' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'mobile_phone' => ['nullable', 'string', 'max:30'],
            'iban' => ['nullable', 'string', new ValidIban],
            'bic' => ['nullable', 'string', 'max:11'],
            'notes' => ['nullable', 'string'],
        ]);

        abort_unless($request->user()->canWriteGroup($validated['user_group_id']), 403);

        $tenant = Tenant::create($validated);

        return redirect()->route('tenants.show', $tenant);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Tenant $tenant): View
    {
        // Nur Mietverträge, die der Betrachter sehen darf – ein Mieter kann (Altdaten)
        // auch in Verwaltungsgruppen anderer Gruppen vorkommen.
        $tenant->load([
            'leases' => fn ($query) => $query->visibleTo($request->user()),
            'leases.rentalUnit.managementUnit',
            'documents',
        ]);

        $targetGroups = $request->user()->writableGroups()->where('id', '!=', $tenant->user_group_id)->values();
        $canMove = $request->user()->can('update', $tenant) && ! TenantGroupChangeAllowed::hasLeases($tenant);

        return view('tenants.show', compact('tenant', 'targetGroups', 'canMove'));
    }

    /**
     * „In andere Gruppe kopieren“: legt den Mieter (auf Wunsch mit Dokumenten) in der
     * gewählten Gruppe an – oder nimmt einen gleichen, der dort schon existiert.
     */
    public function copy(CopyTenantRequest $request, Tenant $tenant, TenantGroupTransfer $transfer): RedirectResponse
    {
        $result = $transfer->copy($tenant, $request->targetGroupId(), $request->withDocuments());

        return redirect()->route('tenants.show', $result['tenant'])
            ->with(self::TRANSFER_STATUS, $this->copyStatus($result['created'], $request->withDocuments()));
    }

    /**
     * „In andere Gruppe verschieben“: nur, solange der Mieter keinem Mietvertrag
     * zugeordnet ist (MoveTenantRequest).
     */
    public function move(MoveTenantRequest $request, Tenant $tenant, TenantGroupTransfer $transfer): RedirectResponse
    {
        $transfer->move($tenant, $request->targetGroupId());

        return redirect()->route('tenants.show', $tenant)->with(self::TRANSFER_STATUS, __(
            'Der Mieter wurde in die Gruppe „:group“ verschoben.',
            ['group' => (string) Group::whereKey($tenant->user_group_id)->value('name')]
        ));
    }

    private function copyStatus(bool $created, bool $withDocuments): string
    {
        return match (true) {
            $created && $withDocuments => __('Der Mieter wurde mit seinen Dokumenten in diese Gruppe kopiert.'),
            $created => __('Der Mieter wurde in diese Gruppe kopiert.'),
            $withDocuments => __('Den Mieter gab es in dieser Gruppe schon; fehlende Dokumente wurden ergänzt.'),
            default => __('Den Mieter gab es in dieser Gruppe schon.'),
        };
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Tenant $tenant): View
    {
        $userGroups = $request->user()->writableGroups();
        $groupLocked = TenantGroupChangeAllowed::hasLeases($tenant);

        return view('tenants.edit', compact('tenant', 'userGroups', 'groupLocked'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Tenant $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'user_group_id' => ['required', 'exists:groups,id', new TenantGroupChangeAllowed($tenant)],
            'salutation' => ['nullable', 'in:Herr,Frau'],
            'last_name' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'street' => ['required', 'string', 'max:255'],
            'postal_code' => ['required', 'string', 'max:20'],
            'city' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'mobile_phone' => ['nullable', 'string', 'max:30'],
            'iban' => ['nullable', 'string', new ValidIban],
            'bic' => ['nullable', 'string', 'max:11'],
            'notes' => ['nullable', 'string'],
        ]);

        abort_unless($request->user()->canWriteGroup($validated['user_group_id']), 403);

        $tenant->update($validated);

        return redirect()->route('tenants.show', $tenant);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Tenant $tenant): RedirectResponse
    {
        $tenant->delete();

        return redirect()->route('tenants.index');
    }
}
