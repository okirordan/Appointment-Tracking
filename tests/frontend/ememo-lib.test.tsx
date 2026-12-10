import { chainThru, lineToAdd, orderThru, routeLine, routePreview, subjectCounter, tagTone, typeNote } from '@/lib/ememo';
import type { ThruStop } from '@/types/ememo';
import { describe, expect, it } from 'vitest';

const line: ThruStop[] = [
    { id: 3, label: 'AC/ICT', required: false, source: 'line' },
    { id: 2, label: 'C/LEIT', required: false, source: 'line' },
    { id: 1, label: 'PS/ES', required: true, source: 'submission' },
];

describe('e-Memo compose helpers', () => {
    it('counts subject characters against the 250 limit', () => {
        expect(subjectCounter('Requisition').label).toBe('239 of 250 characters left');
        expect(subjectCounter('a'.repeat(252))).toEqual({ remaining: -2, over: true, label: '2 over the limit' });
        // Characters, not UTF-16 code units.
        expect(subjectCounter('📎').remaining).toBe(249);
    });

    it('explains memo types with special handling only', () => {
        expect(typeNote('submission')).toContain('cannot be removed');
        expect(typeNote('circular')).toContain('acknowledges');
        expect(typeNote('internal_memo')).toBeNull();
    });

    it('routes only through the officers chosen, with the PS last', () => {
        const chain = chainThru(line, [
            { id: 9, label: 'SITO' },
            { id: 2, label: 'C/LEIT' },
        ]);
        // The reporting line is not imposed: AC/ICT was not chosen, so it is not visited.
        expect(chain.map((stop) => stop.label)).toEqual(['SITO', 'C/LEIT', 'PS/ES']);
        expect(chain[0].source).toBe('manual');
        expect(chainThru(line, [{ id: 1, label: 'PS/ES' }]).map((stop) => stop.id)).toEqual([1]);
    });

    it('climbs by rank from the immediate senior, whatever order the officers were added in', () => {
        const [sito, pito, other, head] = [
            { id: 3, level: 50, unit_id: 1 },
            { id: 4, level: 40, unit_id: 1 },
            { id: 5, level: 40, unit_id: 2 },
            { id: 6, level: 20, unit_id: 1 },
        ];
        const ids = (stops: { id: number }[]) => stops.map((stop) => stop.id);
        expect(ids(orderThru([head, pito, sito], null))).toEqual([3, 4, 6]);
        // The same rank keeps the order chosen, unless one of them is the immediate senior.
        expect(ids(orderThru([other, pito], null))).toEqual([5, 4]);
        const first = { office: { id: 4, label: 'PITO' }, level: 40, below: 50, units: [1] };
        expect(ids(orderThru([other, pito], first))).toEqual([4, 5]);
    });

    it('offers the reporting line officers not yet in the chain', () => {
        expect(lineToAdd(line, [{ id: 2 }]).map((stop) => stop.label)).toEqual(['AC/ICT']);
    });

    it('spells out the route from the form', () => {
        expect(routeLine([{ label: 'SITO' }, { label: 'PITO' }], [{ label: 'C/LEIT' }])).toBe('you → SITO → PITO → C/LEIT');
        expect(routeLine([], [{ label: 'C/LEIT' }])).toBe('you → C/LEIT');
        expect(routeLine([{ label: 'SITO' }], [])).toBeNull();
    });

    it('describes the route in plain steps', () => {
        expect(
            routePreview({
                from: 'PITO',
                thru: [{ label: 'AC/ICT' }],
                gateway: 'Office of the PS',
                to: [{ label: 'PS/ES' }],
                action: 'for_approval',
            }),
        ).toEqual([
            { label: 'PITO', role: 'Signs' },
            { label: 'AC/ICT', role: 'Thru' },
            { label: 'Office of the PS', role: 'Gateway' },
            { label: 'PS/ES', role: 'Decides' },
        ]);
        expect(routePreview({ from: null, thru: [], gateway: null, to: [], action: 'for_information' }).map((step) => step.label)).toEqual([
            'Choose the office this memo is from',
            'Add at least one To office',
        ]);
    });

    it('maps clock tags to tones', () => {
        expect(['grey', 'green', 'orange', 'red'].map((tag) => tagTone(tag as 'grey'))).toEqual(['neutral', 'good', 'warn', 'bad']);
    });
});
