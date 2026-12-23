/**
 * Mieterauswahl im Dialog „Neuer Mietvertrag“ (Konzept.md "### Detailbild Mieteinheit"):
 * Wird die Mieteinheit erst im Formular gewählt, stehen danach nur Mieter zur Wahl, die
 * ihr zugewiesen werden können – die der Benutzergruppe ihrer Verwaltungsgruppe. Mieter
 * ohne Gruppe (Altdaten) passen überall, wie bei GroupOwnership::tenantFits(). Solange
 * keine Mieteinheit gewählt ist, bleiben alle sichtbar; der Server prüft beim Speichern
 * ohnehin selbst.
 *
 *   <select id="rental_unit_id">…</select>
 *   <select id="tenant_ids" multiple data-tenant-filter-for="rental_unit_id"
 *           data-tenant-group-map='{"12": 3}'>
 *       <option value="7" data-user-group-id="3">Erika Muster</option>
 *   </select>
 *
 * Ein ausgeblendeter Mieter wird abgewählt, damit er nicht unsichtbar mitgeschickt wird.
 */

export const SELECTOR = 'select[data-tenant-group-map]';

const NO_GROUP = '';

/**
 * Die Benutzergruppe (als Text), deren Mieter die Mieteinheit bekommen darf; null, wenn
 * keine (bekannte) Mieteinheit gewählt ist – dann wird nicht gefiltert.
 */
export function groupForRentalUnit(map, rentalUnitId) {
    if (!map || rentalUnitId === undefined || rentalUnitId === null || rentalUnitId === '') {
        return null;
    }

    if (!Object.prototype.hasOwnProperty.call(map, rentalUnitId)) {
        return null;
    }

    const group = map[rentalUnitId];

    return group === null || group === undefined ? NO_GROUP : String(group);
}

/**
 * Ob der Mieter einer Option zur Gruppe passt.
 */
export function fits(option, group) {
    const tenantGroup = option?.dataset?.userGroupId ?? NO_GROUP;

    return group === null || tenantGroup === NO_GROUP || tenantGroup === group;
}

/**
 * Zeigt in $select nur die passenden Optionen aus $options (alle ursprünglichen) und wählt
 * die übrigen ab. Gibt die Anzahl der angezeigten Optionen zurück.
 */
export function applyFilter(select, options, group) {
    const visible = [];

    options.forEach((option) => {
        if (fits(option, group)) {
            visible.push(option);
        } else {
            option.selected = false;
        }
    });

    select.replaceChildren(...visible);

    return visible.length;
}

/**
 * Liest die Zuordnung Mieteinheit → Gruppe; eine kaputte Angabe filtert nicht.
 */
export function parseMap(text) {
    try {
        const map = JSON.parse(text ?? '');

        return map !== null && typeof map === 'object' && !Array.isArray(map) ? map : null;
    } catch {
        return null;
    }
}

/**
 * Richtet einen Filter ein. Gibt zurück, ob es geklappt hat (Mieteinheit-Auswahl und
 * gültige Zuordnung vorhanden).
 */
export function enableTenantGroupFilter(select, root = document) {
    const rentalUnitSelect = root.getElementById(select?.dataset?.tenantFilterFor ?? '');
    const map = parseMap(select?.dataset?.tenantGroupMap);

    if (!rentalUnitSelect || map === null) {
        return false;
    }

    const options = Array.from(select.options);
    const update = () => applyFilter(select, options, groupForRentalUnit(map, rentalUnitSelect.value));

    rentalUnitSelect.addEventListener('change', update);
    update();

    return true;
}

export function enableTenantGroupFilters(root = document) {
    root.querySelectorAll(SELECTOR).forEach((select) => enableTenantGroupFilter(select, root));
}
