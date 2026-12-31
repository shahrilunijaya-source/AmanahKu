import { test, expect } from 'bun:test';
import { changedNames, signature } from './changed-only';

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
