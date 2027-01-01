import { test, expect } from 'bun:test';
import { changedNames, showSaving, signature } from './changed-only';

test('a text or select field is its value; a checkbox group is the ticked values', () => {
    expect(signature([{ type: 'text', value: 'Ops' }])).toBe('Ops');
    expect(signature([{ type: 'hidden', value: '0' }, { type: 'checkbox', value: '1', checked: true }])).toBe('["1"]');
    expect(signature([{ type: 'hidden', value: '0' }, { type: 'checkbox', value: '1', checked: false }])).toBe('[]');
});

test('only fields that differ from the opening snapshot are reported as changed', () => {
    const snap = { department_id: '3', reports_to_id: '', salary: '1200' };
    expect(changedNames(snap, { department_id: '3', reports_to_id: '', salary: '1200' })).toEqual([]);
    expect(changedNames(snap, { department_id: '4', reports_to_id: '', salary: '1200' })).toEqual(['department_id']);
    expect(changedNames(snap, { department_id: '3', reports_to_id: '9', salary: '1300' })).toEqual(['reports_to_id', 'salary']);
});

function fakeButton() {
    const attrs = {};

    return {
        dataset: {},
        disabled: false,
        innerHTML: 'Save 2 changes',
        textContent: '',
        setAttribute: (k, v) => { attrs[k] = v; },
        removeAttribute: (k) => { delete attrs[k]; },
        attrs,
    };
}

test('while a save runs the button is disabled and says Saving… (Menyimpan… in Malay)', () => {
    const en = fakeButton();
    showSaving(en, true, true);
    expect(en.disabled).toBe(true);
    expect(en.textContent).toBe('Saving…');
    expect(en.attrs['aria-busy']).toBe('true');
    expect(en.dataset.defaultLabel).toBe('Save 2 changes');

    const ms = fakeButton();
    showSaving(ms, true, false);
    expect(ms.textContent).toBe('Menyimpan…');
});

test('after a failed or abandoned save the button can be pressed again and the saving mark is gone', () => {
    const button = fakeButton();
    showSaving(button, true, true);
    showSaving(button, false, true);
    expect(button.disabled).toBe(false);
    expect(button.attrs['aria-busy']).toBeUndefined();
    expect(button.dataset.defaultLabel).toBe('Save 2 changes');
    showSaving(null, true, true); // a form with no submit button is left alone
});
