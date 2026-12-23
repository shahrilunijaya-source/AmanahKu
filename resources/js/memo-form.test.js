import { test, expect } from 'bun:test';
import { markFiles, sizeLabel } from './memo-form';

const file = (name, size = 1000) => ({ name, size, bad: null });

test('only accepted, small enough files that still fit are sent', () => {
    const files = [file('a.pdf'), file('b.zip'), file('c.docx', 9 * 1024 * 1024), file('d.PNG'), file('e.jpg')];
    markFiles(files, 2);
    expect(files.map((f) => f.bad)).toEqual([null, 'type', 'size', null, 'max']);
});

test('a file left out for lack of room comes back once there is room', () => {
    const files = [file('a.pdf')];
    markFiles(files, 0);
    expect(files[0].bad).toBe('max');
    markFiles(files, 1);
    expect(files[0].bad).toBe(null);
});

test('sizes read as KB or MB', () => {
    expect([sizeLabel(10), sizeLabel(86016), sizeLabel(2411724)]).toEqual(['1 KB', '84 KB', '2.3 MB']);
});
