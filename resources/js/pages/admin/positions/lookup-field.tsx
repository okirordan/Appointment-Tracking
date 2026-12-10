import { cn } from '@/lib/utils';
import { useEffect, useId, useState } from 'react';
import type { Option } from './types';

interface Props {
    label: string;
    /** Returns `{ data: Option[] }` for `?q=`. */
    endpoint: string;
    value: Option | null;
    onChange: (option: Option | null) => void;
    placeholder?: string;
    help?: string;
    error?: string;
}

/** Search for one position or officer. There are too many of either for a plain list. */
export default function LookupField({ label, endpoint, value, onChange, placeholder, help, error }: Props) {
    const id = useId();
    const [query, setQuery] = useState('');
    const [open, setOpen] = useState(false);
    const [options, setOptions] = useState<Option[]>([]);
    const [state, setState] = useState<'idle' | 'loading' | 'failed'>('idle');
    const [active, setActive] = useState(-1);
    const term = query.trim();

    useEffect(() => {
        if (!open || term.length < 2) return;
        const controller = new AbortController();
        setState('loading');
        const timer = setTimeout(async () => {
            try {
                const response = await fetch(`${endpoint}${endpoint.includes('?') ? '&' : '?'}q=${encodeURIComponent(term)}`, {
                    signal: controller.signal,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!response.ok) throw new Error('Search failed');
                const payload = (await response.json()) as { data: Option[] };
                setOptions(payload.data);
                setActive(-1);
                setState('idle');
            } catch {
                if (!controller.signal.aborted) setState('failed');
            }
        }, 220);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [term, open, endpoint]);

    const pick = (option: Option) => {
        onChange(option);
        setQuery('');
        setOptions([]);
        setOpen(false);
    };

    if (value !== null) {
        return (
            <div className="field">
                <span className="text-xs font-semibold text-[var(--label)]">{label}</span>
                <div className="flex items-center justify-between gap-3 border border-[var(--border)] px-3 py-2">
                    <span className="min-w-0 break-words">
                        {value.label}
                        {value.detail && <small className="block text-[var(--label)]">{value.detail}</small>}
                    </span>
                    <button type="button" className="btn btn-ghost" onClick={() => onChange(null)} aria-label={`Change ${label.replace(' *', '')}`}>
                        Change
                    </button>
                </div>
                {error && <div className="field-error">{error}</div>}
            </div>
        );
    }

    const showList = open && term.length >= 2;
    return (
        <div className="field relative">
            <label htmlFor={id}>{label}</label>
            <input
                id={id}
                type="text"
                role="combobox"
                autoComplete="off"
                aria-expanded={showList}
                aria-controls={`${id}-list`}
                aria-activedescendant={showList && active >= 0 ? `${id}-${active}` : undefined}
                aria-invalid={error ? 'true' : undefined}
                placeholder={placeholder}
                value={query}
                onChange={(event) => {
                    setQuery(event.target.value);
                    setOpen(true);
                }}
                onFocus={() => setOpen(true)}
                onBlur={() => setOpen(false)}
                onKeyDown={(event) => {
                    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                        event.preventDefault();
                        if (options.length > 0)
                            setActive((active + (event.key === 'ArrowDown' ? 1 : options.length - (active < 0 ? 0 : 1))) % options.length);
                    } else if (event.key === 'Enter' && showList) {
                        event.preventDefault();
                        if (options[active]) pick(options[active]);
                    } else if (event.key === 'Escape' && showList) {
                        event.stopPropagation();
                        setOpen(false);
                    }
                }}
            />
            {showList && (
                <ul
                    id={`${id}-list`}
                    role="listbox"
                    aria-label={label}
                    className="absolute top-full right-0 left-0 z-20 m-0 max-h-60 list-none overflow-y-auto border border-[var(--border)] bg-[var(--card)] p-0"
                >
                    {state !== 'idle' || options.length === 0 ? (
                        <li className="px-3 py-2 text-sm text-[var(--label)]" role="status">
                            {state === 'loading' ? 'Searching…' : state === 'failed' ? 'The search did not work. Try again.' : 'Nothing found'}
                        </li>
                    ) : (
                        options.map((option, index) => (
                            <li
                                key={option.id}
                                id={`${id}-${index}`}
                                role="option"
                                aria-selected={index === active}
                                className={cn(
                                    'cursor-pointer px-3 py-2 text-sm hover:bg-[var(--pri-soft)]',
                                    index === active && 'bg-[var(--pri-soft)]',
                                )}
                                onMouseDown={(event) => {
                                    event.preventDefault();
                                    pick(option);
                                }}
                            >
                                {option.label}
                                {option.detail && <small className="block text-[var(--label)]">{option.detail}</small>}
                            </li>
                        ))
                    )}
                </ul>
            )}
            {help && <div className="field-help">{help}</div>}
            {error && <div className="field-error">{error}</div>}
        </div>
    );
}
