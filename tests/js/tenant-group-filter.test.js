// KI-generiert
// Ausführen: npm test (Node-eigener Testrunner, keine zusätzliche Abhängigkeit).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    applyFilter, enableTenantGroupFilter, enableTenantGroupFilters, fits, groupForRentalUnit, parseMap, SELECTOR,
} from '../../resources/js/tenant-group-filter.js';

/** <option>-Attrappe; userGroupId '' steht für einen Mieter ohne Gruppe. */
function option(value, userGroupId, selected = false) {
    return { value, selected, dataset: { userGroupId } };
}

/** <select>-Attrappe mit replaceChildren() wie im DOM. */
function select(options, dataset = {}) {
    const element = {
        options: [...options],
        dataset,
        replaceChildren: (...children) => {
            element.options = children;
        },
    };

    return element;
}

/** Mieteinheit-Auswahl mit change-Listenern. */
function rentalUnitSelect(value = '') {
    const listeners = [];

    return {
        value,
        listeners,
        addEventListener: (type, listener) => listeners.push([type, listener]),
        choose(next) {
            this.value = next;
            listeners.filter(([type]) => type === 'change').forEach(([, listener]) => listener());
        },
    };
}

function root(elements, selects = []) {
    return {
        getElementById: (id) => elements[id] ?? null,
        querySelectorAll: (selector) => (selector === SELECTOR ? selects : []),
    };
}

const values = (element) => element.options.map((o) => o.value);

test('ohne gewählte oder unbekannte Mieteinheit wird nicht gefiltert', () => {
    assert.equal(groupForRentalUnit({ 1: 3 }, ''), null);
    assert.equal(groupForRentalUnit({ 1: 3 }, undefined), null);
    assert.equal(groupForRentalUnit({ 1: 3 }, null), null);
    assert.equal(groupForRentalUnit({ 1: 3 }, '99'), null);
    assert.equal(groupForRentalUnit(null, '1'), null);
});

test('die Gruppe der Mieteinheit kommt als Text, eine fehlende als leere Gruppe', () => {
    assert.equal(groupForRentalUnit({ 1: 3 }, '1'), '3');
    assert.equal(groupForRentalUnit({ 1: null }, '1'), '');
});

test('ein Mieter passt zur eigenen Gruppe, ohne Gruppe überall und ohne Filter immer', () => {
    assert.equal(fits(option('1', '3'), '3'), true);
    assert.equal(fits(option('1', '4'), '3'), false);
    assert.equal(fits(option('1', ''), '3'), true);
    assert.equal(fits({ dataset: {} }, '3'), true);
    assert.equal(fits(option('1', '4'), null), true);
});

test('applyFilter zeigt nur passende Mieter und wählt die anderen ab', () => {
    const own = option('1', '3', true);
    const foreign = option('2', '4', true);
    const element = select([own, foreign]);

    assert.equal(applyFilter(element, [own, foreign], '3'), 1);
    assert.deepEqual(values(element), ['1']);
    assert.equal(own.selected, true);
    assert.equal(foreign.selected, false);
});

test('parseMap nimmt nur ein Objekt an', () => {
    assert.deepEqual(parseMap('{"1":3}'), { 1: 3 });
    assert.equal(parseMap('[1]'), null);
    assert.equal(parseMap('null'), null);
    assert.equal(parseMap('kaputt'), null);
    assert.equal(parseMap(undefined), null);
});

test('der Filter folgt der gewählten Mieteinheit und bringt Mieter zurück', () => {
    const units = rentalUnitSelect('');
    const options = [option('1', '3'), option('2', '4'), option('3', '')];
    const tenants = select(options, { tenantFilterFor: 'rental_unit_id', tenantGroupMap: '{"10":3,"20":4}' });

    assert.equal(enableTenantGroupFilter(tenants, root({ rental_unit_id: units })), true);
    assert.deepEqual(values(tenants), ['1', '2', '3']);

    units.choose('10');
    assert.deepEqual(values(tenants), ['1', '3']);

    units.choose('20');
    assert.deepEqual(values(tenants), ['2', '3']);
});

test('eine schon gewählte Mieteinheit (Formular nach Fehler) filtert sofort', () => {
    const tenants = select([option('1', '3'), option('2', '4')], { tenantFilterFor: 'rental_unit_id', tenantGroupMap: '{"10":4}' });

    enableTenantGroupFilter(tenants, root({ rental_unit_id: rentalUnitSelect('10') }));

    assert.deepEqual(values(tenants), ['2']);
});

test('ohne Mieteinheit-Auswahl oder mit kaputter Zuordnung bleibt alles, wie es ist', () => {
    const tenants = select([option('1', '3')], { tenantFilterFor: 'rental_unit_id', tenantGroupMap: 'kaputt' });

    assert.equal(enableTenantGroupFilter(tenants, root({})), false);
    assert.equal(enableTenantGroupFilter(tenants, root({ rental_unit_id: rentalUnitSelect('1') })), false);
    assert.equal(enableTenantGroupFilter(undefined, root({})), false);
    assert.deepEqual(values(tenants), ['1']);
});

test('enableTenantGroupFilters richtet jede markierte Auswahl der Seite ein', () => {
    const units = rentalUnitSelect('10');
    const tenants = select([option('1', '3'), option('2', '4')], { tenantFilterFor: 'rental_unit_id', tenantGroupMap: '{"10":3}' });

    enableTenantGroupFilters(root({ rental_unit_id: units }, [tenants]));

    assert.deepEqual(values(tenants), ['1']);
    assert.equal(units.listeners.length, 1);
});
