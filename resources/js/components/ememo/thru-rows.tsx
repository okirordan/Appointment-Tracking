import { ChevronDown, ChevronUp, Plus, X } from '@/components/icons';
import { orderThru } from '@/lib/ememo';
import { cn } from '@/lib/utils';
import type { FirstThru, Office, ThruStop } from '@/types/ememo';
import { useState } from 'react';
import OfficePicker from './office-picker';

export interface ThruRow {
    key: number;
    office: Office | null;
}

interface Props {
    rows: ThruRow[];
    onChange: (rows: ThruRow[]) => void;
    /** Stops a rule adds (a category, or PS/ES on a submission): shown in place, never removable. */
    locked: ThruStop[];
    /** The writer's immediate senior, who is always Thru 1. */
    first: FirstThru | null;
    exclude: number[];
    searchUrl: string;
    disabled?: boolean;
    error?: string;
}

let nextKey = 1;

/** A new, empty Thru row with a stable key. */
export function thruRow(office: Office | null = null): ThruRow {
    return { key: nextKey++, office };
}

/**
 * The Thru chain as numbered rows, one office per row, laid out as on the memo:
 * it climbs from Thru 1 at the bottom, the writer's immediate senior, to the
 * most senior officer at the top, next to the addressee. Rank decides the
 * order; only officers of the same rank can be swapped.
 */
export default function ThruRows({ rows, onChange, locked, first, exclude, searchUrl, disabled, error }: Props) {
    const chosen = rows.map((row) => row.office?.id).filter((id): id is number => id !== undefined);

    const update = (key: number, office: Office | null) => onChange(rows.map((row) => (row.key === key ? { ...row, office } : row)));
    const remove = (key: number) => onChange(rows.filter((row) => row.key !== key));
    const swap = (one: ThruRow, other: ThruRow) => onChange(rows.map((row) => (row === one ? other : row === other ? one : row)));
    // Focus goes to a row the person just added, never on first load.
    const [added, setAdded] = useState<number | null>(null);
    const add = () => {
        const row = thruRow();
        setAdded(row.key);
        onChange([...rows, row]);
    };

    const filled = orderThru(
        [
            ...locked.map((stop) => ({
                id: stop.id,
                level: stop.level,
                unit_id: stop.unit_id,
                source: stop.source as string,
                stop,
                row: null as ThruRow | null,
            })),
            ...rows.flatMap((row) =>
                row.office
                    ? [
                          {
                              id: row.office.id,
                              level: row.office.level,
                              unit_id: row.office.unit_id,
                              source: 'manual',
                              stop: null as ThruStop | null,
                              row,
                          },
                      ]
                    : [],
            ),
        ],
        first,
    );
    // An empty row waits at the top until an officer is chosen, then takes its place by rank.
    const entries = [...filled, ...rows.filter((row) => row.office === null).map((row) => ({ level: undefined, stop: null, row }))];
    /** The officer next to this one, when both were chosen and hold the same rank. */
    const equal = (index: number, step: 1 | -1) => {
        const [here, next] = [filled[index], filled[index + step]];
        return here?.row && next?.row && here.level === next.level ? next.row : null;
    };

    return (
        <div className="em-field em-thru-rows">
            <span className="em-label" id="em-thru-label">
                Thru
            </span>
            {!disabled && (
                <button type="button" className="em-btn em-btn-sm em-thru-add" onClick={add}>
                    <Plus aria-hidden="true" /> {rows.length === 0 ? 'Add a Thru' : 'Add another Thru'}
                </button>
            )}
            {entries.length === 0 && <p className="em-hint em-thru-empty">No Thru officer: the memo goes straight to the addressee.</p>}
            <ol className="em-thru-list" reversed aria-labelledby="em-thru-label">
                {entries
                    .map(({ stop, row }, index) => {
                        const number = index + 1;
                        if (stop) {
                            return (
                                <li key={`locked-${stop.id}`} className="em-thru-row em-thru-row-locked">
                                    <span className="em-thru-num">Thru {number}</span>
                                    <span className="em-thru-office">
                                        {stop.officer ?? stop.label}
                                        <small>{stop.source === 'submission' ? 'Required for a submission' : 'Required for this category'}</small>
                                    </span>
                                </li>
                            );
                        }
                        if (!row) return null;
                        const above = equal(index, 1);
                        const below = equal(index, -1);
                        return (
                            <li key={row.key} className={cn('em-thru-row', row.office === null && 'em-thru-row-empty')}>
                                <OfficePicker
                                    id={`em-thru-${row.key}`}
                                    label={<span className="em-thru-num">Thru {number}</span>}
                                    offices={row.office ? [{ ...row.office, tone: 'thru' as const }] : []}
                                    single
                                    autoFocus={row.office === null && row.key === added}
                                    placeholder="Type an office title, e.g. SITO"
                                    disabled={disabled}
                                    searchUrl={searchUrl}
                                    exclude={[...exclude, ...chosen.filter((id) => id !== row.office?.id)]}
                                    onAdd={(office) => update(row.key, office)}
                                    onRemove={() => update(row.key, null)}
                                />
                                {!disabled && (
                                    <div className="em-thru-tools">
                                        {above && (
                                            <button
                                                type="button"
                                                className="em-icon-btn"
                                                aria-label={`Move Thru ${number} up`}
                                                onClick={() => swap(row, above)}
                                            >
                                                <ChevronUp aria-hidden="true" />
                                            </button>
                                        )}
                                        {below && (
                                            <button
                                                type="button"
                                                className="em-icon-btn"
                                                aria-label={`Move Thru ${number} down`}
                                                onClick={() => swap(row, below)}
                                            >
                                                <ChevronDown aria-hidden="true" />
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            className="em-icon-btn em-icon-btn-danger"
                                            aria-label={`Remove Thru ${number}${row.office ? ` (${row.office.label})` : ''}`}
                                            onClick={() => remove(row.key)}
                                        >
                                            <X aria-hidden="true" />
                                        </button>
                                    </div>
                                )}
                            </li>
                        );
                    })
                    .reverse()}
            </ol>
            <span className="em-hint">
                The memo climbs from the bottom, one officer at a time: Thru 1 is your immediate senior and receives it first, then the next rank up,
                then the addressee. Each officer sees it only when it reaches them.
            </span>
            {error && (
                <span className="em-error" role="alert">
                    {error}
                </span>
            )}
        </div>
    );
}
