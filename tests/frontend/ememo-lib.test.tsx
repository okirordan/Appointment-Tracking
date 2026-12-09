import { mergeThru, missingSkipReasons, pruneSkips, routePreview, subjectCounter, tagTone, typeNote } from '@/lib/ememo';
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

    it('keeps the submission PS stop last and drops removed suggestions', () => {
        const merged = mergeThru(line, [{ id: 9, label: 'C/HRM' }], [{ position_id: 3, label: 'AC/ICT', reason: 'On leave' }]);
        expect(merged.map((stop) => stop.label)).toEqual(['C/LEIT', 'C/HRM', 'PS/ES']);
        expect(merged[1].source).toBe('manual');
    });

    it('does not duplicate a suggested office added by hand', () => {
        expect(mergeThru(line, [{ id: 2, label: 'C/LEIT' }], []).map((stop) => stop.id)).toEqual([3, 2, 1]);
    });

    it('requires a reason for every removed suggestion (BR-02)', () => {
        const skips = [
            { position_id: 3, label: 'AC/ICT', reason: '  ' },
            { position_id: 2, label: 'C/LEIT', reason: 'Agreed by phone' },
        ];
        expect(missingSkipReasons(skips).map((skip) => skip.label)).toEqual(['AC/ICT']);
    });

    it('forgets removals that no longer match the suggestion', () => {
        const skips = [
            { position_id: 3, label: 'AC/ICT', reason: 'x' },
            { position_id: 1, label: 'PS/ES', reason: 'y' },
            { position_id: 7, label: 'Old', reason: 'z' },
        ];
        expect(pruneSkips(skips, line).map((skip) => skip.position_id)).toEqual([3]);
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
