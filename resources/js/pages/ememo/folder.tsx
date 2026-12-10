import EMemoLayout from '@/components/ememo/layout';
import MemoTable from '@/components/ememo/memo-table';
import { Download, Filter, Search, Trash2 } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { activeFilters } from '@/lib/ememo';
import { cn } from '@/lib/utils';
import type { MemoRow, Option } from '@/types/ememo';
import { Link, router, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

type Filters = Partial<Record<'q' | 'tag' | 'priority' | 'type' | 'action' | 'since', string>>;

interface Props {
    folder: { key: string; label: string; hint: string };
    filters: Filters;
    rows: MemoRow[];
    pagination: { total: number; page: number; last_page: number; from: number | null; to: number | null };
    savedFilters: { id: number; name: string; filters: Filters }[];
    options: { tags: Option[]; priorities: Option[]; types: Option[]; actions: Option[] };
}

/** One memo folder with filters, saved filters and pages of 25 (FR-10.1, FR-10.4). */
export default function MemoFolder({ folder, filters, rows, pagination, savedFilters, options }: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const confirm = useConfirm();
    const [draft, setDraft] = useState<Filters>(filters);
    const [saveName, setSaveName] = useState('');
    const [saving, setSaving] = useState(false);
    const [more, setMore] = useState(['priority', 'type', 'action', 'since'].some((key) => filters[key as keyof Filters]));
    const applied = activeFilters(filters);
    const viewOnly = Boolean(usePage().props.impersonation);
    const url = route('ememo.folders.show', folder.key);

    const apply = (next: Filters, event?: FormEvent) => {
        event?.preventDefault();
        router.get(url, activeFilters(next), { preserveScroll: true, preserveState: true });
    };
    const select = (key: keyof Filters, list: Option[], label: string, any: string) => (
        <div className="em-field">
            <label htmlFor={`em-filter-${key}`} className="sr-only">
                {label}
            </label>
            <select id={`em-filter-${key}`} value={draft[key] ?? ''} onChange={(event) => setDraft({ ...draft, [key]: event.target.value })}>
                <option value="">{any}</option>
                {list.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
        </div>
    );

    return (
        <EMemoLayout title={folder.label} active="ememo-dashboard" folder={folder.key}>
            <div className="em-page-head">
                <div>
                    <h1>{folder.label}</h1>
                    <p className="em-sub">
                        {pagination.total} memo{pagination.total === 1 ? '' : 's'}
                        {folder.hint ? ` · ${folder.hint}` : ''}
                    </p>
                </div>
                <div className="em-actions">
                    <a className="em-btn" href={route('ememo.folders.export', { folder: folder.key, ...applied })}>
                        <Download aria-hidden="true" /> Export
                    </a>
                </div>
            </div>

            <form className="em-card em-filters" role="search" aria-label={`Filter ${folder.label}`} onSubmit={(event) => apply(draft, event)}>
                <div className="em-field em-filter-q">
                    <label htmlFor="em-filter-q" className="sr-only">
                        Filter by subject, office or reference
                    </label>
                    <input
                        id="em-filter-q"
                        type="search"
                        placeholder="Filter by subject, office or reference"
                        maxLength={100}
                        value={draft.q ?? ''}
                        onChange={(event) => setDraft({ ...draft, q: event.target.value })}
                    />
                </div>
                {select('tag', options.tags, 'Status', 'Any status')}
                <div className="em-actions em-filter-actions">
                    <button
                        type="button"
                        className="em-btn em-btn-sm"
                        aria-expanded={more}
                        aria-controls="em-more-filters"
                        onClick={() => setMore(!more)}
                    >
                        <Filter aria-hidden="true" /> More filters
                    </button>
                    <button type="submit" className="em-btn em-btn-primary">
                        <Search aria-hidden="true" /> Apply
                    </button>
                    {Object.keys(applied).length > 0 && (
                        <button
                            type="button"
                            className="em-btn"
                            onClick={() => {
                                setDraft({});
                                apply({});
                            }}
                        >
                            Clear
                        </button>
                    )}
                </div>
                <div id="em-more-filters" className={cn('em-extra-filters', more && 'em-extra-filters-open')} hidden={!more}>
                    {select('priority', options.priorities, 'Priority', 'All priorities')}
                    {select('type', options.types, 'Type', 'All types')}
                    {select('action', options.actions, 'Action', 'Any action')}
                    <div className="em-field">
                        <label htmlFor="em-filter-since" className="sr-only">
                            Sent since
                        </label>
                        <input
                            id="em-filter-since"
                            type="date"
                            title="Sent since"
                            value={draft.since ?? ''}
                            onChange={(event) => setDraft({ ...draft, since: event.target.value })}
                        />
                    </div>
                </div>
            </form>

            {(savedFilters.length > 0 || (Object.keys(applied).length > 0 && !viewOnly)) && (
                <div className="em-saved-filters">
                    {savedFilters.length > 0 && (
                        <ul aria-label="Saved filters">
                            {savedFilters.map((saved) => (
                                <li key={saved.id} className="em-chip">
                                    <button
                                        type="button"
                                        className="em-link"
                                        onClick={() => {
                                            setDraft(saved.filters);
                                            apply(saved.filters);
                                        }}
                                    >
                                        {saved.name}
                                    </button>
                                    <button
                                        type="button"
                                        hidden={viewOnly}
                                        aria-label={`Delete saved filter ${saved.name}`}
                                        onClick={async () => {
                                            if (
                                                await confirm({
                                                    title: `Delete “${saved.name}”?`,
                                                    message: 'Only the saved filter is deleted.',
                                                    confirmLabel: 'Delete',
                                                    variant: 'danger',
                                                })
                                            ) {
                                                router.delete(route('ememo.filters.destroy', saved.id), { preserveScroll: true });
                                            }
                                        }}
                                    >
                                        <Trash2 aria-hidden="true" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                    {Object.keys(applied).length > 0 && !viewOnly && (
                        <form
                            className="em-save-filter"
                            onSubmit={(event) => {
                                event.preventDefault();
                                setSaving(true);
                                router.post(
                                    route('ememo.filters.store'),
                                    { name: saveName, folder: folder.key, filters: applied },
                                    { preserveScroll: true, onSuccess: () => setSaveName(''), onFinish: () => setSaving(false) },
                                );
                            }}
                        >
                            <label htmlFor="em-save-filter-name">Save these filters as</label>
                            <input
                                id="em-save-filter-name"
                                type="text"
                                maxLength={80}
                                value={saveName}
                                onChange={(event) => setSaveName(event.target.value)}
                            />
                            <button type="submit" className="em-btn" disabled={saving || saveName.trim() === ''}>
                                Save filter
                            </button>
                            {(errors.name || errors.filters) && (
                                <span className="em-error" role="alert">
                                    {errors.name ?? errors.filters}
                                </span>
                            )}
                        </form>
                    )}
                </div>
            )}

            <section className="em-card em-list" aria-labelledby="em-folder-results">
                <h2 id="em-folder-results" className={cn(pagination.last_page <= 1 && 'em-sr')}>
                    {pagination.total === 0 ? 'No memos' : `${pagination.from}–${pagination.to} of ${pagination.total}`}
                </h2>
                {rows.length === 0 ? (
                    <p className="em-muted">
                        {Object.keys(applied).length > 0 ? 'No memo in this folder matches these filters.' : 'This folder is empty.'}
                    </p>
                ) : (
                    <MemoTable
                        rows={rows}
                        caption={folder.label}
                        dateColumn={folder.key === 'pending' ? 'due' : folder.key === 'bu' ? 'bring_up_on' : 'date'}
                    />
                )}
                {pagination.last_page > 1 && (
                    <nav className="em-pager" aria-label="Pages">
                        {pagination.page > 1 ? (
                            <Link href={url} data={{ ...applied, page: pagination.page - 1 }} preserveScroll className="em-btn">
                                Previous
                            </Link>
                        ) : (
                            <span />
                        )}
                        <span>
                            Page {pagination.page} of {pagination.last_page}
                        </span>
                        {pagination.page < pagination.last_page ? (
                            <Link href={url} data={{ ...applied, page: pagination.page + 1 }} preserveScroll className="em-btn">
                                Next
                            </Link>
                        ) : (
                            <span />
                        )}
                    </nav>
                )}
            </section>
        </EMemoLayout>
    );
}
