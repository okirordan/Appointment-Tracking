import EMemoLayout from '@/components/ememo/layout';
import { Pager, RegistryNav, type Pages } from '@/components/ememo/registry-parts';
import { Download, Search } from '@/components/icons';
import { Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

interface Row {
    uuid: string;
    url: string;
    reference: string | null;
    date: string | null;
    type: string;
    subject: string;
    from: string | null;
    to: string;
    status: string;
    file: string | null;
    folio: number | null;
    original_reference: string | null;
    original_date: string | null;
}

interface Props {
    rows: Row[];
    pagination: Pages;
    filters: Record<string, string>;
    types: { value: string; label: string }[];
    confidential: number;
}

/** FR-8.4: every memo issued or scanned in, and where it is filed. */
export default function MemoRegister({ rows, pagination, filters, types, confidential }: Props) {
    const [draft, setDraft] = useState<Record<string, string>>(filters);
    const filtered = Object.keys(filters).length > 0;
    const field = (key: string) => ({
        id: `em-register-${key}`,
        value: draft[key] ?? '',
        onChange: (event: { target: { value: string } }) => setDraft({ ...draft, [key]: event.target.value }),
    });
    const apply = (event: FormEvent) => {
        event.preventDefault();
        router.get(route('ememo.registry.register'), Object.fromEntries(Object.entries(draft).filter(([, value]) => value.trim() !== '')), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    return (
        <EMemoLayout title="Memo register" active="ememo-dashboard" folder="register">
            <div className="em-page-head">
                <div>
                    <h1>Memo register</h1>
                    <p className="em-sub">
                        {pagination.total} memo{pagination.total === 1 ? '' : 's'}
                        {filtered ? ' match' : ''}
                        {confidential > 0 && ` · ${confidential} confidential memo${confidential === 1 ? ' is' : 's are'} not listed`}
                    </p>
                </div>
                <a href={`${route('ememo.registry.register.export')}?${new URLSearchParams(filters).toString()}`} className="em-btn">
                    <Download aria-hidden="true" /> Export to Excel
                </a>
            </div>
            <RegistryNav current="register" />

            <form className="em-card em-registry-filters" role="search" aria-label="Filter the register" onSubmit={apply}>
                <div className="em-field em-registry-q">
                    <label htmlFor="em-register-q">Search</label>
                    <input type="search" maxLength={100} placeholder="Subject, office or reference" {...field('q')} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-register-type">Type</label>
                    <select {...field('type')}>
                        <option value="">All types</option>
                        {types.map((type) => (
                            <option key={type.value} value={type.value}>
                                {type.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="em-field">
                    <label htmlFor="em-register-show">Show</label>
                    <select {...field('show')}>
                        <option value="">All memos</option>
                        <option value="filed">Filed</option>
                        <option value="unfiled">Not filed</option>
                        <option value="paper">Scanned in</option>
                    </select>
                </div>
                <div className="em-field">
                    <label htmlFor="em-register-since">From date</label>
                    <input type="date" {...field('since')} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-register-until">To date</label>
                    <input type="date" {...field('until')} />
                </div>
                <div className="em-actions">
                    <button type="submit" className="em-btn em-btn-primary">
                        <Search aria-hidden="true" /> Apply
                    </button>
                    {filtered && (
                        <Link href={route('ememo.registry.register')} className="em-btn" onClick={() => setDraft({})}>
                            Clear
                        </Link>
                    )}
                </div>
            </form>

            <section className="em-dcard" aria-label="Memos">
                {rows.length === 0 ? (
                    <p className="em-empty">{filtered ? 'No memo matches these filters.' : 'No memo has been issued yet.'}</p>
                ) : (
                    <div className="em-table-wrap">
                        <table className="em-table">
                            <thead>
                                <tr>
                                    <th scope="col">Reference</th>
                                    <th scope="col">Subject</th>
                                    <th scope="col">From</th>
                                    <th scope="col">To</th>
                                    <th scope="col">File</th>
                                    <th scope="col">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row) => (
                                    <tr key={row.uuid}>
                                        <td>
                                            <span className="em-ref">{row.reference}</span>
                                            <div className="em-row-meta">{row.date}</div>
                                        </td>
                                        <td>
                                            <Link href={row.url} className="em-row-link">
                                                {row.subject}
                                            </Link>
                                            <div className="em-row-meta">
                                                {row.type}
                                                {row.original_date && ` dated ${row.original_date}`}
                                                {row.original_reference && ` · original reference ${row.original_reference}`}
                                            </div>
                                        </td>
                                        <td>{row.from ?? '—'}</td>
                                        <td>{row.to || '—'}</td>
                                        <td>
                                            {row.file ? (
                                                <>
                                                    <span className="em-ref">{row.file}</span>
                                                    <div className="em-row-meta">Folio {row.folio}</div>
                                                </>
                                            ) : (
                                                <span className="em-tag em-tag-warn">Not filed</span>
                                            )}
                                        </td>
                                        <td>{row.status}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pager pages={pagination} href={route('ememo.registry.register')} query={filters} />
            </section>
        </EMemoLayout>
    );
}
