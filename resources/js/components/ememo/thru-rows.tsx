import { ChevronDown, ChevronUp, Plus, X } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { Office, ThruStop } from '@/types/ememo';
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
    lockedBefore: ThruStop[];
    lockedAfter: ThruStop[];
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
 * The Thru chain as numbered rows, one office per row, in the order the
 * memo travels: Thru 1 first, then Thru 2, and so on. "Add another Thru"
 * adds a row below; each row can be moved up or down or removed.
 */
export default function ThruRows({ rows, onChange, lockedBefore, lockedAfter, exclude, searchUrl, disabled, error }: Props) {
    const chosen = rows.map((row) => row.office?.id).filter((id): id is number => id !== undefined);
    const offset = lockedBefore.length;
    const total = lockedBefore.length + rows.length + lockedAfter.length;

    const update = (key: number, office: Office | null) => onChange(rows.map((row) => (row.key === key ? { ...row, office } : row)));
    const remove = (key: number) => onChange(rows.filter((row) => row.key !== key));
    const move = (index: number, delta: -1 | 1) => {
        const target = index + delta;
        if (target < 0 || target >= rows.length) return;
        const next = [...rows];
        [next[index], next[target]] = [next[target], next[index]];
        onChange(next);
    };
    // Focus goes to a row the person just added, never on first load.
    const [added, setAdded] = useState<number | null>(null);
    const add = () => {
        const row = thruRow();
        setAdded(row.key);
        onChange([...rows, row]);
    };

    const locked = (stop: ThruStop, number: number) => (
        <li key={`locked-${stop.id}`} className="em-thru-row em-thru-row-locked">
            <span className="em-thru-num">Thru {number}</span>
            <span className="em-thru-office">
                {stop.label}
                <small>{stop.source === 'submission' ? 'Required for a submission' : 'Required for this category'}</small>
            </span>
        </li>
    );

    return (
        <div className="em-field em-thru-rows">
            <span className="em-label" id="em-thru-label">
                Thru
            </span>
            {total === 0 && <p className="em-hint em-thru-empty">No Thru officer: the memo goes straight to the addressee.</p>}
            <ol className="em-thru-list" aria-labelledby="em-thru-label">
                {lockedBefore.map((stop, index) => locked(stop, index + 1))}
                {rows.map((row, index) => {
                    const number = offset + index + 1;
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
                                    <button
                                        type="button"
                                        className="em-icon-btn"
                                        aria-label={`Move Thru ${number} up`}
                                        disabled={index === 0}
                                        onClick={() => move(index, -1)}
                                    >
                                        <ChevronUp aria-hidden="true" />
                                    </button>
                                    <button
                                        type="button"
                                        className="em-icon-btn"
                                        aria-label={`Move Thru ${number} down`}
                                        disabled={index === rows.length - 1}
                                        onClick={() => move(index, 1)}
                                    >
                                        <ChevronDown aria-hidden="true" />
                                    </button>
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
                })}
                {lockedAfter.map((stop, index) => locked(stop, offset + rows.length + index + 1))}
            </ol>
            {!disabled && (
                <button type="button" className="em-btn em-btn-sm em-thru-add" onClick={add}>
                    <Plus aria-hidden="true" /> {rows.length === 0 ? 'Add a Thru' : 'Add another Thru'}
                </button>
            )}
            <span className="em-hint">
                The memo travels in this order, one officer at a time: Thru 1 first, then Thru 2, and so on, then the addressee. Each officer sees it
                only when it reaches them.
            </span>
            {error && (
                <span className="em-error" role="alert">
                    {error}
                </span>
            )}
        </div>
    );
}
