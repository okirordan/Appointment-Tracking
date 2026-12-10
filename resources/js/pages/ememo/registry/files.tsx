import Modal from '@/components/ats/modal';
import EMemoLayout from '@/components/ememo/layout';
import { FieldError, Pager, RegistryNav, useViewOnly, type Pages } from '@/components/ememo/registry-parts';
import { Pencil, Plus, Search } from '@/components/icons';
import { router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

interface SubjectFile {
    id: number;
    code: string;
    title: string;
    organizational_unit_id: number | null;
    unit: string | null;
    retention_class_id: number | null;
    retention: string | null;
    folios: number;
    confidential: boolean;
    open: boolean;
}

interface RetentionClass {
    id: number;
    name: string;
    retention_years: number | null;
    disposal_action: string;
    description: string | null;
    active: boolean;
    summary: string;
}

interface Option<T> {
    value: T;
    label: string;
}

interface Props {
    files: SubjectFile[];
    pagination: Pages;
    q: string;
    classes: RetentionClass[];
    actions: Option<string>[];
    units: Option<number>[];
}

/** FR-8.2 and FR-8.6: the file plan and how long each kind of file is kept. */
export default function SubjectFiles({ files, pagination, q, classes, actions, units }: Props) {
    const [file, setFile] = useState<SubjectFile | 'new' | null>(null);
    const [retention, setRetention] = useState<RetentionClass | 'new' | null>(null);
    const [term, setTerm] = useState(q);
    const viewOnly = useViewOnly();

    return (
        <EMemoLayout title="Subject files and retention" active="ememo-dashboard" folder="registry">
            <div className="em-page-head">
                <div>
                    <h1>Subject files and retention</h1>
                    <p className="em-sub">Files and retention periods are closed or retired, never deleted.</p>
                </div>
                <button type="button" className="em-btn em-btn-primary" disabled={viewOnly} onClick={() => setFile('new')}>
                    <Plus aria-hidden="true" /> Open subject file
                </button>
            </div>
            <RegistryNav current="files.index" />

            <section className="em-dcard em-dcard-results" aria-labelledby="em-files-title">
                <div className="em-dcard-head">
                    <h3 id="em-files-title">Subject files</h3>
                    <form
                        role="search"
                        className="em-actions em-registry-search"
                        onSubmit={(event) => {
                            event.preventDefault();
                            router.get(route('ememo.registry.files.index'), term.trim() ? { q: term.trim() } : {}, { preserveState: true });
                        }}
                    >
                        <div className="em-field">
                            <input
                                type="search"
                                aria-label="Search subject files"
                                placeholder="File number or title"
                                maxLength={100}
                                value={term}
                                onChange={(event) => setTerm(event.target.value)}
                            />
                        </div>
                        <button type="submit" className="em-btn em-btn-sm">
                            <Search aria-hidden="true" /> Search
                        </button>
                    </form>
                </div>
                {files.length === 0 ? (
                    <p className="em-empty">{q ? 'No subject file matches.' : 'No subject file yet. Open the first one from the MoES file plan.'}</p>
                ) : (
                    <div className="em-table-wrap">
                        <table className="em-table">
                            <thead>
                                <tr>
                                    <th scope="col">File</th>
                                    <th scope="col">Title</th>
                                    <th scope="col">Owning unit</th>
                                    <th scope="col" className="em-num">
                                        Folios
                                    </th>
                                    <th scope="col">Retention</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">
                                        <span className="em-sr">Edit</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {files.map((row) => (
                                    <tr key={row.id}>
                                        <td className="em-ref">{row.code}</td>
                                        <td>
                                            {row.title} {row.confidential && <span className="em-tag em-tag-bad">Confidential</span>}
                                        </td>
                                        <td>{row.unit ?? '—'}</td>
                                        <td className="em-num">{row.folios}</td>
                                        <td>{row.retention ?? 'Not set'}</td>
                                        <td>{row.open ? 'Open' : 'Closed'}</td>
                                        <td>
                                            <button
                                                type="button"
                                                className="em-btn em-btn-sm"
                                                disabled={viewOnly}
                                                aria-label={`Edit ${row.code}`}
                                                onClick={() => setFile(row)}
                                            >
                                                <Pencil aria-hidden="true" /> Edit
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pager pages={pagination} href={route('ememo.registry.files.index')} query={q ? { q } : {}} />
            </section>

            <section className="em-dcard" aria-labelledby="em-retention-title">
                <div className="em-dcard-head">
                    <h3 id="em-retention-title">Retention classes</h3>
                    <button type="button" className="em-btn em-btn-sm" disabled={viewOnly} onClick={() => setRetention('new')}>
                        <Plus aria-hidden="true" /> Add retention class
                    </button>
                </div>
                {classes.length === 0 ? (
                    <p className="em-empty">No retention class yet. Memos on files without one are kept.</p>
                ) : (
                    <div className="em-table-wrap">
                        <table className="em-table">
                            <thead>
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col">Kept for</th>
                                    <th scope="col">Description</th>
                                    <th scope="col">
                                        <span className="em-sr">Edit</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {classes.map((row) => (
                                    <tr key={row.id}>
                                        <td>
                                            {row.name} {!row.active && <span className="em-tag">Retired</span>}
                                        </td>
                                        <td>{row.summary}</td>
                                        <td>{row.description ?? '—'}</td>
                                        <td>
                                            <button
                                                type="button"
                                                className="em-btn em-btn-sm"
                                                disabled={viewOnly}
                                                aria-label={`Edit ${row.name}`}
                                                onClick={() => setRetention(row)}
                                            >
                                                <Pencil aria-hidden="true" /> Edit
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>

            {file !== null && <FileDialog file={file === 'new' ? null : file} classes={classes} units={units} onClose={() => setFile(null)} />}
            {retention !== null && (
                <RetentionDialog retention={retention === 'new' ? null : retention} actions={actions} onClose={() => setRetention(null)} />
            )}
        </EMemoLayout>
    );
}

function FileDialog({
    file,
    classes,
    units,
    onClose,
}: {
    file: SubjectFile | null;
    classes: RetentionClass[];
    units: Option<number>[];
    onClose: () => void;
}) {
    const form = useForm({
        code: file?.code ?? '',
        title: file?.title ?? '',
        organizational_unit_id: file?.organizational_unit_id ? String(file.organizational_unit_id) : '',
        retention_class_id: file?.retention_class_id ? String(file.retention_class_id) : '',
        confidential: file?.confidential ?? false,
        open: file?.open ?? true,
    });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (file) form.put(route('ememo.registry.files.update', file.id), options);
        else form.post(route('ememo.registry.files.store'), options);
    };

    return (
        <Modal
            title={file ? `Edit ${file.code}` : 'Open subject file'}
            onClose={onClose}
            footer={<DialogButtons form="em-file-form" label={file ? 'Save' : 'Open file'} processing={form.processing} onClose={onClose} />}
        >
            <form id="em-file-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-field">
                    <label htmlFor="em-file-code">
                        File number <span className="em-req">*</span>
                    </label>
                    <input
                        id="em-file-code"
                        type="text"
                        maxLength={60}
                        value={form.data.code}
                        onChange={(event) => form.setData('code', event.target.value)}
                    />
                    <FieldError message={form.errors.code} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-file-title">
                        Title <span className="em-req">*</span>
                    </label>
                    <input
                        type="text"
                        id="em-file-title"
                        maxLength={255}
                        value={form.data.title}
                        onChange={(event) => form.setData('title', event.target.value)}
                    />
                    <FieldError message={form.errors.title} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-file-unit">Owning unit</label>
                    <select
                        id="em-file-unit"
                        value={form.data.organizational_unit_id}
                        onChange={(event) => form.setData('organizational_unit_id', event.target.value)}
                    >
                        <option value="">None</option>
                        {units.map((unit) => (
                            <option key={unit.value} value={unit.value}>
                                {unit.label}
                            </option>
                        ))}
                    </select>
                    <FieldError message={form.errors.organizational_unit_id} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-file-retention">Retention class</label>
                    <select
                        id="em-file-retention"
                        value={form.data.retention_class_id}
                        onChange={(event) => form.setData('retention_class_id', event.target.value)}
                    >
                        <option value="">Not set (memos are kept)</option>
                        {classes
                            .filter((item) => item.active || item.id === file?.retention_class_id)
                            .map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.name} · {item.summary}
                                </option>
                            ))}
                    </select>
                    <FieldError message={form.errors.retention_class_id} />
                </div>
                <label className="em-check">
                    <input
                        type="checkbox"
                        checked={form.data.confidential}
                        onChange={(event) => form.setData('confidential', event.target.checked)}
                    />
                    For confidential memos only
                </label>
                <FieldError message={form.errors.confidential} />
                {file && (
                    <label className="em-check">
                        <input type="checkbox" checked={form.data.open} onChange={(event) => form.setData('open', event.target.checked)} />
                        Open for filing
                    </label>
                )}
            </form>
        </Modal>
    );
}

function RetentionDialog({ retention, actions, onClose }: { retention: RetentionClass | null; actions: Option<string>[]; onClose: () => void }) {
    const form = useForm({
        name: retention?.name ?? '',
        disposal_action: retention?.disposal_action ?? 'review',
        retention_years: retention?.retention_years ? String(retention.retention_years) : '',
        description: retention?.description ?? '',
        active: retention?.active ?? true,
    });
    const permanent = form.data.disposal_action === 'permanent';
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (retention) form.put(route('ememo.registry.retention.update', retention.id), options);
        else form.post(route('ememo.registry.retention.store'), options);
    };

    return (
        <Modal
            title={retention ? `Edit ${retention.name}` : 'Add retention class'}
            description={retention ? 'A change applies to every memo on the files in this class.' : undefined}
            onClose={onClose}
            footer={<DialogButtons form="em-retention-form" label={retention ? 'Save' : 'Add'} processing={form.processing} onClose={onClose} />}
        >
            <form id="em-retention-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-field">
                    <label htmlFor="em-retention-name">
                        Name <span className="em-req">*</span>
                    </label>
                    <input
                        type="text"
                        id="em-retention-name"
                        maxLength={120}
                        value={form.data.name}
                        onChange={(event) => form.setData('name', event.target.value)}
                    />
                    <FieldError message={form.errors.name} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-retention-action">When the period ends</label>
                    <select
                        id="em-retention-action"
                        value={form.data.disposal_action}
                        onChange={(event) => form.setData('disposal_action', event.target.value)}
                    >
                        {actions.map((action) => (
                            <option key={action.value} value={action.value}>
                                {action.label}
                            </option>
                        ))}
                    </select>
                </div>
                {!permanent && (
                    <div className="em-field">
                        <label htmlFor="em-retention-years">
                            Years kept after a memo is closed <span className="em-req">*</span>
                        </label>
                        <input
                            id="em-retention-years"
                            type="number"
                            min={1}
                            max={100}
                            value={form.data.retention_years}
                            onChange={(event) => form.setData('retention_years', event.target.value)}
                        />
                        <FieldError message={form.errors.retention_years} />
                    </div>
                )}
                <div className="em-field">
                    <label htmlFor="em-retention-description">Description</label>
                    <input
                        type="text"
                        id="em-retention-description"
                        maxLength={500}
                        value={form.data.description}
                        onChange={(event) => form.setData('description', event.target.value)}
                    />
                </div>
                {retention && (
                    <label className="em-check">
                        <input type="checkbox" checked={form.data.active} onChange={(event) => form.setData('active', event.target.checked)} />
                        Offer this class for subject files
                    </label>
                )}
            </form>
        </Modal>
    );
}

function DialogButtons({ form, label, processing, onClose }: { form: string; label: string; processing: boolean; onClose: () => void }) {
    return (
        <>
            <button type="button" className="em-btn" onClick={onClose}>
                Cancel
            </button>
            <button type="submit" form={form} className="em-btn em-btn-primary" disabled={processing}>
                {label}
            </button>
        </>
    );
}
