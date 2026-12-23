<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CopyTenantRequest;
use App\Http\Requests\MoveTenantRequest;
use App\Models\Tenant;
use App\Rules\TenantGroupChangeAllowed;
use App\Rules\ValidIban;
use App\Services\GroupOwnership\TenantGroupTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * REST-API-CRUD für Mieter (Konzept.md "## API"), gespiegelt von TenantController.
 */
class TenantController extends Controller
{
    public function __construct()
    {
        $this->authorizeResource(Tenant::class, 'tenant');
    }

    public function index(Request $request): JsonResponse
    {
        $tenants = Tenant::visibleTo($request->user())->orderBy('last_name')->paginate(20);

        return response()->json($tenants);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validated($request);

        abort_unless($request->user()->canWriteGroup($validated['user_group_id']), 403);

        $tenant = Tenant::create($validated);

        return response()->json($tenant, 201);
    }

    public function show(Request $request, Tenant $tenant): JsonResponse
    {
        // Nur Mietverträge, die der Betrachter sehen darf – ein Mieter kann (Altdaten)
        // auch in Verwaltungsgruppen anderer Gruppen vorkommen.
        $tenant->load([
            'leases' => fn ($query) => $query->visibleTo($request->user()),
            'leases.rentalUnit.managementUnit',
            'documents',
        ]);

        return response()->json($tenant);
    }

    /**
     * Mieter in eine andere eigene Gruppe kopieren, optional mit Dokumenten
     * („with_documents“): 201 mit der Kopie, 200 mit dem schon vorhandenen gleichen
     * Mieter (fehlende Dokumente ergänzt).
     */
    public function copy(CopyTenantRequest $request, Tenant $tenant, TenantGroupTransfer $transfer): JsonResponse
    {
        $result = $transfer->copy($tenant, $request->targetGroupId(), $request->withDocuments());

        return response()->json($result['tenant']->load('documents'), $result['created'] ? 201 : 200);
    }

    /**
     * Mieter samt Dokumenten in eine andere eigene Gruppe verschieben; 422, solange er
     * einem Mietvertrag zugeordnet ist.
     */
    public function move(MoveTenantRequest $request, Tenant $tenant, TenantGroupTransfer $transfer): JsonResponse
    {
        return response()->json($transfer->move($tenant, $request->targetGroupId())->load('documents'));
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $this->validated($request, $tenant);

        abort_unless($request->user()->canWriteGroup($validated['user_group_id']), 403);

        $tenant->update($validated);

        return response()->json($tenant);
    }

    public function destroy(Tenant $tenant): JsonResponse
    {
        $tenant->delete();

        return response()->json(status: 204);
    }

    /**
     * Ohne $tenant (Anlegen) entfällt die Prüfung des Gruppenwechsels.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Tenant $tenant = null): array
    {
        return $request->validate([
            'user_group_id' => ['required', 'exists:groups,id', ...($tenant !== null ? [new TenantGroupChangeAllowed($tenant)] : [])],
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
    }
}
