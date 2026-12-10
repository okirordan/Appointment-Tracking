import Modal from '@/components/ats/modal';
import EMemoLayout from '@/components/ememo/layout';
import { FieldError, Pager, RegistryNav, useViewOnly, type Pages } from '@/components/ememo/registry-parts';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

interface MemoLine {
    uuid: string;
    reference: string | null;
    subject: string;
    file: string;
    url: string;
}

interface DueMemo extends MemoLine {
    id: number;
    closed: string | null;
    rule: string | null;
}

interface DisposalList {
    id: number;
    title: string;
    status: { value: string; label: string };
    prepared: string;
    approved: string | null;
    authority: string | null;
    carried_out: string | null;
    cancel_reason: string | null;
    memos: MemoLine[];
    can: { approve: boolean; carry_out: boolean; cancel: boolean };
}

interface Props {
    due: DueMemo[];
    duePages: Pages;
    dueConfidential: number;
    lists: DisposalList[];
    pagination: Pages;
}

type Action = 'approve' | 'carry-out' | 'cancel';

/** BR-18: one Records officer prepares a list, another approves it, and only then is disposal recorded. */
export default function DisposalLists({ due, duePages, dueConfidential, lists, pagination }: Props) {
    const [chosen, setChosen] = useState<number[]>([]);
    const [preparing, setPreparing] = useState(false);
    const [acting, setActing] = useState<{ list: DisposalList; action: Action } | null>(null);
    const viewOnly = useViewOnly();
    // After a list is prepared its memos leave the table, so only count what is still shown.
    const selected = chosen.filter((id) => due.some((memo) => memo.id === id));
    const all = due.length > 0 && selected.length === due.length;

    return (
        <EMemoLayout title="Disposal lists" active="ememo-dashboard" folder="registry">
            <div className="em-page-head">
                <div>
                    <h1>Disposal lists</h1>
                    <p className="em-sub">One Records officer prepares a list and another approves it. Disposal is recorded; nothing is deleted.</p>
                </div>
            </div>
            <RegistryNav current="disposal.index" />

            <section className="em-dcard em-dcard-results" aria-labelledby="em-due">
                <div className="em-dcard-head">
                    <h3 id="em-due">Past their retention period</h3>
                    <button
                        type="button"
                        className="em-btn em-btn-sm em-btn-primary"
                        disabled={viewOnly || selected.length === 0}
                        onClick={() => setPreparing(true)}
                    >
                        Prepare list{selected.length > 0 ? ` (${selected.length})` : ''}
                    </button>
                </div>
                {dueConfidential > 0 && (
                    <p className="em-empty">
                        {dueConfidential} confidential memo{dueConfidential === 1 ? ' is' : 's are'} also past the retention period and cannot be
                        listed here.
                    </p>
                )}
                {due.length === 0 ? (
                    <p className="em-empty">No memo is due for disposal.</p>
                ) : (
                    <div className="em-table-wrap">
                        <table className="em-table">
                            <thead>
                                <tr>
                                    <th scope="col">
                                        <input
                                            type="checkbox"
                                            aria-label="Choose all memos on this page"
                                            checked={all}
                                            disabled={viewOnly}
                                            onChange={() => setChosen(all ? [] : due.map((memo) => memo.id))}
                                        />
                                    </th>
                                    <th scope="col">Reference</th>
                                    <th scope="col">Subject</th>
                                    <th scope="col">File</th>
                                    <th scope="col">Closed</th>
                                    <th scope="col">Retention</th>
                                </tr>
                            </thead>
                            <tbody>
                                {due.map((memo) => (
                                    <tr key={memo.uuid}>
                                        <td>
                                            <input
                                                type="checkbox"
                                                aria-label={`Choose ${memo.reference}`}
                                                checked={selected.includes(memo.id)}
                                                disabled={viewOnly}
                                                onChange={(event) =>
                                                    setChosen(event.target.checked ? [...selected, memo.id] : selected.filter((id) => id !== memo.id))
                                                }
                                            />
                                        </td>
                                        <td className="em-ref">{memo.reference}</td>
                                        <td>
                                            <Link href={memo.url} className="em-row-link">
                                                {memo.subject}
                                            </Link>
                                        </td>
                                        <td>{memo.file}</td>
                                        <td>{memo.closed}</td>
                                        <td>{memo.rule}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pager pages={duePages} href={route('ememo.registry.disposal.index')} name="due" />
            </section>

            {lists.length === 0 ? (
                <p className="em-empty">No disposal list has been prepared.</p>
            ) : (
                lists.map((list) => (
                    <section key={list.id} className="em-dcard em-dcard-results" aria-labelledby={`em-list-${list.id}`}>
                        <div className="em-dcard-head">
                            <h3 id={`em-list-${list.id}`}>
                                {list.title}{' '}
                                <span
                                    className={cn(
                                        'em-tag',
                                        list.status.value === 'draft' && 'em-tag-warn',
                                        list.status.value === 'approved' && 'em-tag-good',
                                    )}
                                >
                                    {list.status.label}
                                </span>
                            </h3>
                            <div className="em-actions">
                                {list.can.approve && (
                                    <button
                                        type="button"
                                        className="em-btn em-btn-sm em-btn-primary"
                                        disabled={viewOnly}
                                        onClick={() => setActing({ list, action: 'approve' })}
                                    >
                                        Approve
                                    </button>
                                )}
                                {list.can.carry_out && (
                                    <button
                                        type="button"
                                        className="em-btn em-btn-sm em-btn-primary"
                                        disabled={viewOnly}
                                        onClick={() => setActing({ list, action: 'carry-out' })}
                                    >
                                        Record as carried out
                                    </button>
                                )}
                                {list.can.cancel && (
                                    <button
                                        type="button"
                                        className="em-btn em-btn-sm"
                                        disabled={viewOnly}
                                        onClick={() => setActing({ list, action: 'cancel' })}
                                    >
                                        Cancel list
                                    </button>
                                )}
                            </div>
                        </div>
                        <div className="em-registry-list">
                            <p>
                                Prepared by {list.prepared}
                                {list.approved && ` · Approved by ${list.approved} (${list.authority})`}
                                {list.carried_out && ` · Carried out by ${list.carried_out}`}
                                {list.cancel_reason && ` · Cancelled: ${list.cancel_reason}`}
                            </p>
                            <details>
                                <summary>
                                    {list.memos.length} memo{list.memos.length === 1 ? '' : 's'}
                                </summary>
                                <ul>
                                    {list.memos.map((memo) => (
                                        <li key={memo.uuid}>
                                            <span className="em-ref">{memo.reference}</span> <Link href={memo.url}>{memo.subject}</Link> · {memo.file}
                                        </li>
                                    ))}
                                </ul>
                            </details>
                        </div>
                    </section>
                ))
            )}
            <Pager pages={pagination} href={route('ememo.registry.disposal.index')} />

            {preparing && (
                <TextPrompt
                    title="Prepare disposal list"
                    description={`${selected.length} memo${selected.length === 1 ? '' : 's'} will be listed. Another Records officer must approve the list.`}
                    label="Title of the list"
                    field="title"
                    submit="Prepare list"
                    url={route('ememo.registry.disposal.store')}
                    data={{ memos: selected }}
                    onClose={() => setPreparing(false)}
                />
            )}
            {acting?.action === 'approve' && (
                <TextPrompt
                    title={`Approve “${acting.list.title}”`}
                    description="You confirm that these memos may be disposed of."
                    label="Reference of the approval"
                    field="authority"
                    submit="Approve list"
                    url={route('ememo.registry.disposal.approve', acting.list.id)}
                    onClose={() => setActing(null)}
                />
            )}
            {acting?.action === 'cancel' && (
                <TextPrompt
                    title={`Cancel “${acting.list.title}”`}
                    description="Its memos can go on another list. This one stays on record."
                    label="Reason"
                    field="reason"
                    submit="Cancel list"
                    url={route('ememo.registry.disposal.cancel', acting.list.id)}
                    onClose={() => setActing(null)}
                />
            )}
            {acting?.action === 'carry-out' && (
                <TextPrompt
                    title={`Record “${acting.list.title}” as carried out`}
                    description="Each memo is marked as disposed and can no longer be reopened. This cannot be undone. The records stay in e-Memo."
                    submit="Record as carried out"
                    url={route('ememo.registry.disposal.carry-out', acting.list.id)}
                    onClose={() => setActing(null)}
                />
            )}
        </EMemoLayout>
    );
}

/** A confirmation, with one line of text when the step needs it. */
function TextPrompt({
    title,
    description,
    label,
    field,
    submit,
    url,
    data = {},
    onClose,
}: {
    title: string;
    description: string;
    label?: string;
    field?: string;
    submit: string;
    url: string;
    data?: Record<string, number[]>;
    onClose: () => void;
}) {
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const send = (event: FormEvent) => {
        event.preventDefault();
        router.post(
            url,
            { ...data, ...(field ? { [field]: text.trim() } : {}) },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: onClose,
                onError: setErrors,
            },
        );
    };

    return (
        <Modal
            title={title}
            description={description}
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onClose}>
                        Back
                    </button>
                    <button
                        type="submit"
                        form="em-disposal-form"
                        className="em-btn em-btn-primary"
                        disabled={busy || (field && text.trim() === '') || false}
                    >
                        {submit}
                    </button>
                </>
            }
        >
            <form id="em-disposal-form" className="ememo em-dialog-form" onSubmit={send} noValidate>
                {field && (
                    <div className="em-field">
                        <label htmlFor="em-disposal-text">
                            {label} <span className="em-req">*</span>
                        </label>
                        <input
                            type="text"
                            id="em-disposal-text"
                            maxLength={field === 'authority' ? 150 : field === 'title' ? 255 : 500}
                            value={text}
                            onChange={(event) => setText(event.target.value)}
                        />
                    </div>
                )}
                <FieldError message={Object.values(errors)[0]} />
            </form>
        </Modal>
    );
}
