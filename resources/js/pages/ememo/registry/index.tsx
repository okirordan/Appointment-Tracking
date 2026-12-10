import Modal from '@/components/ats/modal';
import EMemoLayout from '@/components/ememo/layout';
import OfficePicker from '@/components/ememo/office-picker';
import { FieldError, Pager, RegistryNav, useViewOnly, type Pages } from '@/components/ememo/registry-parts';
import { ClipboardList, FolderOpen, UploadCloud } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { Office } from '@/types/ememo';
import { Link, router, useForm } from '@inertiajs/react';
import { useRef, useState, type FormEvent } from 'react';

interface UnfiledRow {
    uuid: string;
    reference: string | null;
    subject: string;
    from: string | null;
    date: string | null;
    suggested: number | null;
    url: string;
}

interface FileOption {
    value: number;
    label: string;
    next_folio: number;
}

interface Props {
    counts: {
        unfiled: number;
        unfiled_confidential: number;
        issued: number;
        paper: number;
        gaps: number;
        year: number;
        due_for_disposal: number;
    };
    unfiled: UnfiledRow[];
    pagination: Pages;
    files: FileOption[];
    series: { id: number; office: string; type: string; issued: number; next: string }[];
    subjectFiles: { id: number; code: string; title: string; folios: number; retention: string | null }[];
    edrmsConnected: boolean;
    maxScanMb: number;
}

/** E8: where Records files memos, scans in paper ones and watches the reference series. */
export default function RegistryDesk({ counts, unfiled, pagination, files, series, subjectFiles, edrmsConnected, maxScanMb }: Props) {
    const [scanning, setScanning] = useState(false);
    const viewOnly = useViewOnly();

    return (
        <EMemoLayout title="Registry desk" active="ememo-dashboard" folder="registry">
            <div className="em-page-head">
                <div>
                    <h1>Registry desk</h1>
                    <p className="em-sub">References, subject files, folios, scan-in and retention.</p>
                </div>
                <div className="em-actions">
                    <button type="button" className="em-btn em-btn-primary" disabled={viewOnly} onClick={() => setScanning(true)}>
                        <UploadCloud aria-hidden="true" /> Scan in paper memo
                    </button>
                    <Link href={route('ememo.registry.register')} className="em-btn">
                        <ClipboardList aria-hidden="true" /> Memo register
                    </Link>
                </div>
            </div>
            <RegistryNav current="index" />

            <ul className="em-kpis">
                <li className={cn('em-kpi', counts.unfiled > 0 ? 'em-kpi-bad' : 'em-kpi-good')}>
                    <span className="em-kpi-label">Unfiled memos</span>
                    <span className="em-kpi-count">{counts.unfiled}</span>
                </li>
                <li className="em-kpi">
                    <span className="em-kpi-label">Memos issued in {counts.year}</span>
                    <span className="em-kpi-count">{counts.issued}</span>
                </li>
                <li className="em-kpi em-kpi-warn">
                    <span className="em-kpi-label">Paper memos scanned in</span>
                    <span className="em-kpi-count">{counts.paper}</span>
                </li>
                <li className={cn('em-kpi', counts.gaps > 0 ? 'em-kpi-bad' : 'em-kpi-good')}>
                    <span className="em-kpi-label">Reference gaps</span>
                    <span className="em-kpi-count">{counts.gaps}</span>
                </li>
            </ul>

            <section className="em-dcard em-dcard-results" aria-labelledby="em-unfiled">
                <div className="em-dcard-head">
                    <h3 id="em-unfiled">Unfiled queue</h3>
                </div>
                {counts.unfiled_confidential > 0 && (
                    <p className="em-empty">
                        {counts.unfiled_confidential} confidential memo{counts.unfiled_confidential === 1 ? ' is' : 's are'} also unfiled. The office
                        holding {counts.unfiled_confidential === 1 ? 'it' : 'each one'} files it.
                    </p>
                )}
                {unfiled.length === 0 ? (
                    <p className="em-empty">All memos are filed.</p>
                ) : (
                    <>
                        {files.length === 0 && (
                            <p className="em-empty">
                                There is no open subject file yet. <Link href={route('ememo.registry.files.index')}>Open one</Link> to start filing.
                            </p>
                        )}
                        <div className="em-table-wrap">
                            <table className="em-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Reference</th>
                                        <th scope="col">Subject</th>
                                        <th scope="col">From</th>
                                        <th scope="col">Suggested file</th>
                                        <th scope="col">
                                            <span className="em-sr">File the memo</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {unfiled.map((row) => (
                                        <UnfiledMemo key={row.uuid} row={row} files={files} viewOnly={viewOnly} />
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <Pager pages={pagination} href={route('ememo.registry.index')} />
                    </>
                )}
            </section>

            <div className="em-registry-grid">
                <section className="em-dcard" aria-labelledby="em-series">
                    <div className="em-dcard-head">
                        <h3 id="em-series">Reference series</h3>
                    </div>
                    {series.length === 0 ? (
                        <p className="em-empty">No reference has been issued in {counts.year} yet.</p>
                    ) : (
                        <div className="em-table-wrap">
                            <table className="em-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Office</th>
                                        <th scope="col">Type</th>
                                        <th scope="col" className="em-num">
                                            Issued
                                        </th>
                                        <th scope="col">Next</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {series.map((row) => (
                                        <tr key={row.id}>
                                            <td>{row.office}</td>
                                            <td>{row.type}</td>
                                            <td className="em-num">{row.issued}</td>
                                            <td className="em-ref">{row.next}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
                <section className="em-dcard" aria-labelledby="em-files">
                    <div className="em-dcard-head">
                        <h3 id="em-files">Subject files and retention</h3>
                        <Link href={route('ememo.registry.files.index')} className="em-btn em-btn-sm">
                            All files
                        </Link>
                    </div>
                    {subjectFiles.length === 0 ? (
                        <p className="em-empty">No subject file is open.</p>
                    ) : (
                        <div className="em-table-wrap">
                            <table className="em-table">
                                <thead>
                                    <tr>
                                        <th scope="col">File</th>
                                        <th scope="col">Title</th>
                                        <th scope="col" className="em-num">
                                            Folios
                                        </th>
                                        <th scope="col">Retention</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {subjectFiles.map((file) => (
                                        <tr key={file.id}>
                                            <td className="em-ref">{file.code}</td>
                                            <td>{file.title}</td>
                                            <td className="em-num">{file.folios}</td>
                                            <td>{file.retention ?? 'Not set'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>

            <div className="em-note">
                Nothing is destroyed except through an approved{' '}
                <Link href={route('ememo.registry.disposal.index')}>
                    disposal list{counts.due_for_disposal > 0 ? ` (${counts.due_for_disposal} due)` : ''}
                </Link>
                . {edrmsConnected ? 'The government EDRMS (eDocs+) is connected.' : 'Export to the government EDRMS (eDocs+) is not connected yet.'}
            </div>

            {scanning && <ScanDialog maxMb={maxScanMb} onClose={() => setScanning(false)} />}
        </EMemoLayout>
    );
}

function UnfiledMemo({ row, files, viewOnly }: { row: UnfiledRow; files: FileOption[]; viewOnly: boolean }) {
    const [choice, setChoice] = useState(row.suggested === null ? '' : String(row.suggested));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string>();
    const folio = files.find((file) => String(file.value) === choice)?.next_folio;

    const file = () =>
        router.post(
            route('ememo.registry.file', row.uuid),
            { subject_file_id: choice },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) => setError(errors.subject_file_id ?? errors.reason ?? errors.memo),
            },
        );

    return (
        <tr>
            <td>
                <span className="em-ref">{row.reference}</span>
                <div className="em-row-meta">{row.date}</div>
            </td>
            <td>
                <Link href={row.url} className="em-row-link">
                    {row.subject}
                </Link>
            </td>
            <td>{row.from ?? '—'}</td>
            <td>
                <div className="em-field em-registry-choice">
                    <select
                        aria-label={`Subject file for ${row.reference}`}
                        value={choice}
                        disabled={viewOnly || files.length === 0}
                        onChange={(event) => {
                            setChoice(event.target.value);
                            setError(undefined);
                        }}
                    >
                        <option value="">Choose a file</option>
                        {files.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                    <FieldError message={error} />
                </div>
            </td>
            <td>
                <button
                    type="button"
                    className="em-btn em-btn-sm em-registry-file"
                    disabled={viewOnly || busy || choice === ''}
                    aria-label={`File ${row.reference}${folio ? ` as folio ${folio}` : ''}`}
                    onClick={file}
                >
                    <FolderOpen aria-hidden="true" /> File · {folio ? `folio ${folio}` : 'next folio'}
                </button>
            </td>
        </tr>
    );
}

function ScanDialog({ maxMb, onClose }: { maxMb: number; onClose: () => void }) {
    const form = useForm<{
        scan: File | null;
        original_reference: string;
        original_date: string;
        from_position_id: number | null;
        to_position_id: number | null;
        subject: string;
    }>({ scan: null, original_reference: '', original_date: '', from_position_id: null, to_position_id: null, subject: '' });
    const [from, setFrom] = useState<Office | null>(null);
    const [to, setTo] = useState<Office | null>(null);
    const [dragging, setDragging] = useState(false);
    const input = useRef<HTMLInputElement>(null);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('ememo.registry.scan'), { forceFormData: true, preserveScroll: true, onSuccess: onClose });
    };
    const office = (key: 'from_position_id' | 'to_position_id', label: string, value: Office | null, set: (office: Office | null) => void) => (
        <OfficePicker
            id={`em-scan-${key}`}
            label={
                <>
                    {label} <span className="em-req">*</span>
                </>
            }
            offices={value ? [value] : []}
            single
            placeholder="Type a title or abbreviation"
            searchUrl={route('ememo.offices.search')}
            error={form.errors[key]}
            onAdd={(chosen) => {
                set(chosen);
                form.setData(key, chosen.id);
            }}
            onRemove={() => {
                set(null);
                form.setData(key, null);
            }}
        />
    );

    return (
        <Modal
            title="Scan in paper memo"
            onClose={onClose}
            dismissible={false}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="submit" form="em-scan-form" className="em-btn em-btn-primary" disabled={form.processing}>
                        Register memo
                    </button>
                </>
            }
        >
            <form id="em-scan-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-field">
                    <div
                        className={cn('em-drop', dragging && 'em-drop-active')}
                        onDragOver={(event) => {
                            event.preventDefault();
                            setDragging(true);
                        }}
                        onDragLeave={() => setDragging(false)}
                        onDrop={(event) => {
                            event.preventDefault();
                            setDragging(false);
                            form.setData('scan', event.dataTransfer.files[0] ?? null);
                        }}
                    >
                        <UploadCloud aria-hidden="true" />
                        <span>
                            {form.data.scan ? form.data.scan.name : 'Drop the scanned PDF here'} or{' '}
                            <button type="button" className="em-link" onClick={() => input.current?.click()}>
                                browse
                            </button>{' '}
                            · up to {maxMb} MB
                        </span>
                    </div>
                    <input
                        ref={input}
                        type="file"
                        hidden
                        accept=".pdf,application/pdf"
                        aria-label="Scanned PDF"
                        onChange={(event) => form.setData('scan', event.target.files?.[0] ?? null)}
                    />
                    <FieldError message={form.errors.scan ?? (form.errors as Record<string, string>).file} />
                </div>
                <div className="em-grid">
                    <div className="em-field em-span-6">
                        <label htmlFor="em-scan-reference">Original reference</label>
                        <input
                            type="text"
                            id="em-scan-reference"
                            maxLength={150}
                            value={form.data.original_reference}
                            onChange={(event) => form.setData('original_reference', event.target.value)}
                        />
                        <FieldError message={form.errors.original_reference} />
                    </div>
                    <div className="em-field em-span-6">
                        <label htmlFor="em-scan-date">
                            Date on memo <span className="em-req">*</span>
                        </label>
                        <input
                            id="em-scan-date"
                            type="date"
                            value={form.data.original_date}
                            onChange={(event) => form.setData('original_date', event.target.value)}
                        />
                        <FieldError message={form.errors.original_date} />
                    </div>
                </div>
                {office('from_position_id', 'From office', from, setFrom)}
                {office('to_position_id', 'To office', to, setTo)}
                <div className="em-field">
                    <label htmlFor="em-scan-subject">
                        Subject <span className="em-req">*</span>
                    </label>
                    <input
                        type="text"
                        id="em-scan-subject"
                        maxLength={255}
                        value={form.data.subject}
                        onChange={(event) => form.setData('subject', event.target.value)}
                    />
                    <FieldError message={form.errors.subject} />
                </div>
                <div className="em-note">
                    Registered as a memo flagged <strong>paper origin</strong>; it continues in e-Memo from here. Do not scan in confidential memos:
                    Records can see every memo registered here.
                </div>
            </form>
        </Modal>
    );
}
