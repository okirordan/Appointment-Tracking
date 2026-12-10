import { X } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { Office } from '@/types/ememo';
import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';

interface Props {
    id: string;
    label: ReactNode;
    offices: { id: number; label: string; officer?: string; locked?: boolean; tone?: 'thru' }[];
    onAdd: (office: Office) => void;
    onRemove: (id: number) => void;
    placeholder: string;
    numbered?: boolean;
    hint?: ReactNode;
    error?: string;
    disabled?: boolean;
    exclude?: number[];
    searchUrl: string;
    /** One office only (a numbered Thru row): once chosen, the search box gives way to the office. */
    single?: boolean;
    autoFocus?: boolean;
}

/**
 * Chips for offices (To, Thru, Cc), addressed by title or abbreviation
 * (FR-3.1). Typing searches offices; Enter or a click adds the highlighted one.
 */
export default function OfficePicker({
    id,
    label,
    offices,
    onAdd,
    onRemove,
    placeholder,
    numbered,
    hint,
    error,
    disabled,
    exclude = [],
    searchUrl,
    single,
    autoFocus,
}: Props) {
    const [term, setTerm] = useState('');
    const [results, setResults] = useState<Office[]>([]);
    const [active, setActive] = useState(0);
    const [open, setOpen] = useState(false);
    const listId = useId();
    const hintId = `${id}-hint`;
    const errorId = `${id}-error`;
    const abort = useRef<AbortController | null>(null);
    const taken = new Set([...offices.map((office) => office.id), ...exclude]);
    const visible = results.filter((office) => !taken.has(office.id));

    useEffect(() => {
        if (term.trim().length < 2) {
            setResults([]);
            return;
        }
        const timer = window.setTimeout(() => {
            abort.current?.abort();
            abort.current = new AbortController();
            fetch(`${searchUrl}?q=${encodeURIComponent(term.trim())}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: abort.current.signal,
            })
                .then((response) => (response.ok ? response.json() : { data: [] }))
                .then((payload: { data: Office[] }) => {
                    setResults(payload.data);
                    setActive(0);
                    setOpen(true);
                })
                .catch(() => undefined);
        }, 200);
        return () => window.clearTimeout(timer);
    }, [term, searchUrl]);

    const choose = (office: Office) => {
        onAdd(office);
        setTerm('');
        setResults([]);
        setOpen(false);
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActive((index) => Math.min(index + 1, Math.max(visible.length - 1, 0)));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((index) => Math.max(index - 1, 0));
        } else if (event.key === 'Enter') {
            if (visible[active]) {
                event.preventDefault();
                choose(visible[active]);
            }
        } else if (event.key === 'Escape') {
            setOpen(false);
        } else if (event.key === 'Backspace' && term === '' && offices.length > 0) {
            const last = offices[offices.length - 1];
            if (!last.locked) onRemove(last.id);
        }
    };

    const describedBy = [hint ? hintId : null, error ? errorId : null].filter(Boolean).join(' ') || undefined;
    const full = single && offices.length > 0;

    return (
        <div className={cn('em-field em-office-picker', single && 'em-office-single')}>
            <label htmlFor={id}>{label}</label>
            <div className={cn('em-chips', error && 'em-invalid')}>
                {offices.map((office, index) => (
                    <span key={office.id} className={cn('em-chip', office.tone === 'thru' && 'em-chip-thru')}>
                        {numbered && <b aria-hidden="true">{index + 1}</b>}
                        {office.officer ?? office.label}
                        {!office.locked && !disabled && !single && (
                            <button type="button" aria-label={`Remove ${office.label}`} onClick={() => onRemove(office.id)}>
                                <X aria-hidden="true" />
                            </button>
                        )}
                        {office.locked && <span className="em-sr">(required)</span>}
                    </span>
                ))}
                {!full && (
                    <input
                        id={id}
                        autoFocus={autoFocus}
                        type="text"
                        role="combobox"
                        aria-expanded={open && visible.length > 0}
                        aria-controls={listId}
                        aria-autocomplete="list"
                        aria-activedescendant={open && visible[active] ? `${listId}-${visible[active].id}` : undefined}
                        aria-describedby={describedBy}
                        aria-invalid={error ? true : undefined}
                        value={term}
                        placeholder={placeholder}
                        disabled={disabled}
                        autoComplete="off"
                        onChange={(event) => setTerm(event.target.value)}
                        onKeyDown={onKeyDown}
                        onFocus={() => setOpen(true)}
                        onBlur={() => window.setTimeout(() => setOpen(false), 150)}
                    />
                )}
            </div>
            {!full && open && visible.length > 0 && (
                <ul className="em-results" id={listId} role="listbox">
                    {visible.map((office, index) => (
                        <li
                            key={office.id}
                            id={`${listId}-${office.id}`}
                            role="option"
                            aria-selected={index === active}
                            className={index === active ? 'on' : undefined}
                            onMouseDown={(event) => {
                                event.preventDefault();
                                choose(office);
                            }}
                        >
                            <strong>{office.officer ?? office.label}</strong>
                            {office.title && office.title !== office.label && <span>{office.title}</span>}
                            {office.unit && <small>{office.unit}</small>}
                        </li>
                    ))}
                </ul>
            )}
            {hint && (
                <span className="em-hint" id={hintId}>
                    {hint}
                </span>
            )}
            {error && (
                <span className="em-error" id={errorId} role="alert">
                    {error}
                </span>
            )}
        </div>
    );
}
