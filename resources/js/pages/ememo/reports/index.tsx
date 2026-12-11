import EMemoLayout from '@/components/ememo/layout';
import { ArrowLeft, BarChart3, Download, FileSpreadsheet, FileText, Search } from '@/components/icons';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';

interface ReportCard {
    key: string;
    title: string;
    description: string;
}

interface Column {
    key: string;
    label: string;
    numeric: boolean;
}

type Row = Record<string, string | number | null> & { memo_id?: number };

interface Result {
    title: string;
    description: string;
    columns: Column[];
    rows: Row[];
    total: number;
    confidential: number;
    note: string | null;
    limit: number;
}

interface Named {
    id: number;
    name: string;
    department_id?: number | null;
    division_id?: number | null;
}

interface Options {
    departments: Named[];
    divisions: Named[];
    units: Named[];
    categories: Named[];
    priorities: { value: string; label: string }[];
    periods: { value: string; label: string }[];
    default_period: string;
    scope: string;
}

interface Summary {
    dwell: { label: string; average: number; green: number; orange: number; red: number }[];
    overdue: { department: string; red: number; longest: number }[];
}

type Filters = Partial<Record<'department' | 'division' | 'unit' | 'office' | 'category' | 'priority' | 'period' | 'ref', string>>;

interface Props {
    reports: ReportCard[];
    report: string | null;
    filters: Filters;
    options: Options;
    summary: Summary | null;
    result: Result | null;
    canExport: boolean;
}

/** §12: reports within the viewer's scope. Confidential memos appear as counts only. */
export default function EMemoReports({ reports, report, filters, options, summary, result, canExport }: Props) {
    const [values, setValues] = useState<Filters>(filters);
    const clean = (next: Filters) => Object.fromEntries(Object.entries(next).filter(([, value]) => value !== undefined && value !== '')) as Filters;
    const apply = (next: Filters) => {
        setValues(next);
        router.get(route('ememo.reports.index', report ?? undefined), clean(next), { preserveState: true, preserveScroll: true });
    };
    const set = (key: keyof Filters, value: string) => {
        const next = { ...values, [key]: value };
        // A narrower choice that no longer fits the wider one is cleared.
        if (key === 'department') {
            delete next.division;
            delete next.unit;
        }
        if (key === 'division') delete next.unit;
        apply(next);
    };
    const query = clean(values);
    const divisions = options.divisions.filter((division) => !values.department || String(division.department_id) === values.department);
    const units = options.units.filter(
        (unit) =>
            (!values.department || String(unit.department_id) === values.department) &&
            (!values.division || String(unit.division_id) === values.division),
    );
    const exportUrl = (format: 'xlsx' | 'pdf') =>
        report ? `${route('ememo.reports.export', report)}?${new URLSearchParams({ ...query, format })}` : '#';
    const noMemoHistory = report === 'history';

    return (
        <EMemoLayout title={result ? `${result.title} report` : 'Reports'} active="ememo-dashboard" folder="reports">
            <div className="em-page-head">
                <div>
                    {result && (
                        <Link href={route('ememo.reports.index', query)} className="em-back">
                            <ArrowLeft aria-hidden="true" /> All reports
                        </Link>
                    )}
                    <h1>{result ? result.title : 'Reports'}</h1>
                    <p className="em-sub">
                        {result ? `${result.description}. ` : ''}Confidential memos appear as counts only. Scope: {options.scope}.
                    </p>
                </div>
                {result && canExport && (
                    <div className="em-actions">
                        <a className="em-btn" href={exportUrl('xlsx')}>
                            <FileSpreadsheet aria-hidden="true" /> Excel
                        </a>
                        <a className="em-btn" href={exportUrl('pdf')}>
                            <FileText aria-hidden="true" /> PDF
                        </a>
                    </div>
                )}
            </div>

            <section className="em-dcard em-dcard-results" aria-label="Report filters">
                <div className="em-report-filters">
                    <FilterSelect
                        id="em-rf-department"
                        label="Department"
                        value={values.department}
                        onChange={(value) => set('department', value)}
                        all="All departments"
                    >
                        {options.departments.map((item) => (
                            <option key={item.id} value={item.id}>
                                {item.name}
                            </option>
                        ))}
                    </FilterSelect>
                    <FilterSelect
                        id="em-rf-division"
                        label="Division"
                        value={values.division}
                        onChange={(value) => set('division', value)}
                        all="All divisions"
                    >
                        {divisions.map((item) => (
                            <option key={item.id} value={item.id}>
                                {item.name}
                            </option>
                        ))}
                    </FilterSelect>
                    <FilterSelect id="em-rf-unit" label="Unit" value={values.unit} onChange={(value) => set('unit', value)} all="All units">
                        {units.map((item) => (
                            <option key={item.id} value={item.id}>
                                {item.name}
                            </option>
                        ))}
                    </FilterSelect>
                    <FilterSelect
                        id="em-rf-period"
                        label="Period"
                        value={values.period ?? options.default_period}
                        onChange={(value) => set('period', value)}
                    >
                        {options.periods.map((item) => (
                            <option key={item.value} value={item.value}>
                                {item.label}
                            </option>
                        ))}
                    </FilterSelect>
                    <FilterSelect
                        id="em-rf-category"
                        label="Category"
                        value={values.category}
                        onChange={(value) => set('category', value)}
                        all="All categories"
                    >
                        {options.categories.map((item) => (
                            <option key={item.id} value={item.id}>
                                {item.name}
                            </option>
                        ))}
                    </FilterSelect>
                    <FilterSelect
                        id="em-rf-priority"
                        label="Priority"
                        value={values.priority}
                        onChange={(value) => set('priority', value)}
                        all="All priorities"
                    >
                        {options.priorities.map((item) => (
                            <option key={item.value} value={item.value}>
                                {item.label}
                            </option>
                        ))}
                    </FilterSelect>
                </div>
                {noMemoHistory && <HistorySearch value={values.ref ?? ''} onSearch={(ref) => apply({ ...values, ref })} />}
            </section>

            {summary && (
                <section className="em-dcard em-dcard-results" aria-label="Headline figures">
                    <div className="em-grid em-dcard-body">
                        <div className="em-span-6">
                            <h3 className="em-section-title">Gateway and Thru dwell (avg. working days)</h3>
                            {summary.dwell.length === 0 ? (
                                <p className="em-empty">No gateway or Thru stop in this period.</p>
                            ) : (
                                <ul className="em-bars">
                                    {summary.dwell.map((bar) => (
                                        <DwellBar key={bar.label} {...bar} />
                                    ))}
                                </ul>
                            )}
                        </div>
                        <div className="em-span-6">
                            <h3 className="em-section-title">Overdue by department (open, red)</h3>
                            {summary.overdue.length === 0 ? (
                                <p className="em-empty">Nothing is overdue.</p>
                            ) : (
                                <div className="em-table-wrap">
                                    <table className="em-table">
                                        <caption className="em-sr">Open overdue memos by department</caption>
                                        <thead>
                                            <tr>
                                                <th scope="col">Department</th>
                                                <th scope="col" className="em-num">
                                                    Red
                                                </th>
                                                <th scope="col" className="em-num">
                                                    Longest
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {summary.overdue.map((row) => (
                                                <tr key={row.department}>
                                                    <td>{row.department}</td>
                                                    <td className="em-num">{row.red}</td>
                                                    <td className="em-num">{row.longest} days</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    </div>
                </section>
            )}

            {result ? (
                <ResultTable result={result} />
            ) : (
                <ul className="em-report-cards">
                    {reports.map((card) => (
                        <li key={card.key} className="em-dcard">
                            <div className="em-dcard-body">
                                <strong>{card.title}</strong>
                                <p className="em-sub">{card.description}</p>
                                <Link href={route('ememo.reports.index', [card.key, query])} className="em-btn em-btn-sm">
                                    <BarChart3 aria-hidden="true" /> Run report
                                </Link>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </EMemoLayout>
    );
}

function FilterSelect({
    id,
    label,
    value,
    onChange,
    all,
    children,
}: {
    id: string;
    label: string;
    value?: string;
    onChange: (value: string) => void;
    all?: string;
    children: ReactNode;
}) {
    return (
        <div className="em-field">
            <label htmlFor={id}>{label}</label>
            <select id={id} value={value ?? ''} onChange={(event) => onChange(event.target.value)}>
                {all && <option value="">{all}</option>}
                {children}
            </select>
        </div>
    );
}

function HistorySearch({ value, onSearch }: { value: string; onSearch: (ref: string) => void }) {
    const [term, setTerm] = useState(value);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        onSearch(term.trim());
    };

    return (
        <form role="search" className="em-report-ref" onSubmit={submit}>
            <div className="em-field">
                <label htmlFor="em-rf-ref">Memo reference</label>
                <input
                    id="em-rf-ref"
                    type="search"
                    maxLength={120}
                    placeholder="MoES/LEIT/MEMO/2026/0001"
                    value={term}
                    onChange={(event) => setTerm(event.target.value)}
                />
            </div>
            <button type="submit" className="em-btn em-btn-primary">
                <Search aria-hidden="true" /> Show history
            </button>
        </form>
    );
}

function DwellBar({ label, average, green, orange, red }: Summary['dwell'][number]) {
    const total = Math.max(1, green + orange + red);

    return (
        <li className="em-bar-row">
            <span className="em-bar-label">{label}</span>
            <span className="em-bar" aria-hidden="true">
                <i className="em-bar-green" style={{ width: `${(green / total) * 100}%` }} />
                <i className="em-bar-orange" style={{ width: `${(orange / total) * 100}%` }} />
                <i className="em-bar-red" style={{ width: `${(red / total) * 100}%` }} />
            </span>
            <span className="em-bar-value">{average}</span>
            <span className="em-sr">
                {green} on time, {orange} due soon, {red} overdue; average {average} working days.
            </span>
        </li>
    );
}

function ResultTable({ result }: { result: Result }) {
    return (
        <section className="em-dcard em-dcard-results" aria-labelledby="em-report-result">
            <div className="em-dcard-head">
                <h3 id="em-report-result">
                    {result.total === 1 ? '1 row' : `${result.total.toLocaleString()} rows`}
                    {result.total > result.rows.length && <span className="em-sub"> · showing the first {result.rows.length.toLocaleString()}</span>}
                </h3>
                {result.confidential > 0 && (
                    <span className="em-tag em-tag-grey">
                        {result.confidential} confidential {result.confidential === 1 ? 'memo' : 'memos'} counted, not listed
                    </span>
                )}
            </div>
            {result.rows.length === 0 ? (
                <p className="em-empty">{result.note ?? 'Nothing to report for these filters.'}</p>
            ) : (
                <div className="em-table-wrap">
                    <table className="em-table">
                        <caption className="em-sr">{result.title}</caption>
                        <thead>
                            <tr>
                                {result.columns.map((column) => (
                                    <th key={column.key} scope="col" className={cn(column.numeric && 'em-num')}>
                                        {column.label}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {result.rows.map((row, index) => (
                                <tr key={index}>
                                    {result.columns.map((column) => (
                                        <td key={column.key} className={cn(column.numeric && 'em-num', column.key === 'reference' && 'em-ref')}>
                                            {column.key === 'reference' && row.memo_id && row.reference ? (
                                                <Link href={route('ememo.show', row.memo_id)}>{row.reference}</Link>
                                            ) : (
                                                (row[column.key] ?? '—')
                                            )}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {result.note && result.rows.length > 0 && <p className="em-dcard-foot">{result.note}</p>}
            {result.total > result.rows.length && (
                <p className="em-dcard-foot">
                    <Download aria-hidden="true" /> Export to Excel for every row.
                </p>
            )}
        </section>
    );
}
