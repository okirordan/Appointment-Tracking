import Modal from '@/components/ats/modal';
import EMemoLayout from '@/components/ememo/layout';
import ThreadPanel from '@/components/ememo/memo-thread';
import { AdviceDialog, BringUpDialog, DecisionDialog, MinuteDialog, TaskDialog } from '@/components/ememo/memo-work-dialogs';
import OfficePicker from '@/components/ememo/office-picker';
import SignDialog from '@/components/ememo/sign-dialog';
import { ConfidentialPill, PriorityPill, TagPill } from '@/components/ememo/tag-pill';
import {
    Archive,
    ChevronDown,
    ClipboardList,
    Copy,
    FolderOpen,
    Forward,
    Landmark,
    MessageSquareText,
    Paperclip,
    Pencil,
    Printer,
    RotateCcw,
    Send,
    ShieldCheck,
} from '@/components/icons';
import { cn } from '@/lib/utils';
import type { MemoDetail, Office } from '@/types/ememo';
import type { RequestPayload } from '@inertiajs/core';
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';

type Dialog =
    | null
    | 'sign'
    | 'endorse'
    | 'return'
    | 'forward'
    | 'recall'
    | 'return-to-drafter'
    | 'minute'
    | 'bring-up'
    | 'task'
    | 'decision'
    | 'minister-decision'
    | 'place'
    | 'advice'
    | 'gateway-return'
    | 'flag-urgent'
    | 'close'
    | 'reopen'
    | 'link-file';
type Tab = 'thread' | 'route' | 'history';

/** DATE and REF are issued once, when the originator first submits the memo. */
const DRAFT_ISSUE = 'Draft – issued on submission';

export default function ShowMemo({ memo }: { memo: MemoDetail }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [dialog, setDialog] = useState<Dialog>(null);
    const [tab, setTab] = useState<Tab>(memo.thread ? 'thread' : 'route');
    const [processing, setProcessing] = useState(false);
    const can = memo.can;

    const post = (url: string, data: RequestPayload, keepOpenOn: string[] = [], withFiles = false) => {
        setProcessing(true);
        router.post(url, data, {
            preserveScroll: true,
            forceFormData: withFiles,
            onSuccess: () => setDialog(null),
            onError: (errs) => {
                if (!keepOpenOn.some((key) => errs[key])) setDialog(null);
            },
            onFinish: () => setProcessing(false),
        });
    };

    const primary: ReactNode[] = [];
    const button = (key: Exclude<Dialog, null>, label: ReactNode, main = true) => (
        <button key={key} type="button" className={cn('em-btn', main && 'em-btn-primary')} onClick={() => setDialog(key)}>
            {label}
        </button>
    );
    if (can.gateway) {
        primary.push(
            button(
                'place',
                <>
                    <ShieldCheck aria-hidden="true" /> Place before principal
                </>,
            ),
        );
        primary.push(
            button(
                'advice',
                <>
                    <MessageSquareText aria-hidden="true" /> Route for advice
                </>,
                false,
            ),
        );
        primary.push(
            button(
                'gateway-return',
                <>
                    <RotateCcw aria-hidden="true" /> Return to sender
                </>,
                false,
            ),
        );
    }
    if (can.decide)
        primary.push(
            button(
                'decision',
                <>
                    <Landmark aria-hidden="true" /> Record decision
                </>,
            ),
        );
    if (can.minister_decision) primary.push(button('minister-decision', 'Record the Minister’s decision'));
    if (can.acknowledge)
        primary.push(
            <button
                key="acknowledge"
                type="button"
                className="em-btn em-btn-primary"
                onClick={() => post(route('ememo.actions.acknowledge', memo.uuid), {})}
            >
                Acknowledge for my office
            </button>,
        );
    if (can.edit)
        primary.push(
            <Link key="edit" className="em-btn em-btn-primary" href={route('ememo.drafts.edit', memo.uuid)}>
                <Pencil aria-hidden="true" />{' '}
                {memo.status.value === 'returned'
                    ? 'Revise and resubmit'
                    : memo.status.value === 'under_review'
                      ? 'Review and edit'
                      : 'Continue editing'}
            </Link>,
        );
    if (can.dispatch && !can.edit)
        primary.push(
            <button key="sign" type="button" className="em-btn em-btn-primary" onClick={() => setDialog('sign')}>
                <Send aria-hidden="true" /> {memo.status.value === 'returned' ? 'Resubmit' : 'Submit memo'}
            </button>,
        );
    if (can.endorse)
        primary.push(
            <button key="endorse" type="button" className="em-btn em-btn-primary" onClick={() => setDialog('endorse')}>
                <Forward aria-hidden="true" /> Forward / endorse
            </button>,
        );
    if (can.return)
        primary.push(
            <button key="return" type="button" className="em-btn" onClick={() => setDialog('return')}>
                <RotateCcw aria-hidden="true" /> Return for revision
            </button>,
        );
    if (can.minute)
        primary.push(
            <button key="minute" type="button" className={cn('em-btn', !can.decide && 'em-btn-primary')} onClick={() => setDialog('minute')}>
                <ClipboardList aria-hidden="true" /> Minute
            </button>,
        );
    if (can.forward)
        primary.push(
            <button key="forward" type="button" className="em-btn" onClick={() => setDialog('forward')}>
                <Forward aria-hidden="true" /> Forward
            </button>,
        );
    if (can.close)
        primary.push(
            button(
                'close',
                <>
                    <Archive aria-hidden="true" /> Close memo
                </>,
                false,
            ),
        );
    if (can.reopen)
        primary.push(
            button(
                'reopen',
                <>
                    <RotateCcw aria-hidden="true" /> Reopen
                </>,
                false,
            ),
        );
    if (can.copy)
        primary.push(
            <button key="copy" type="button" className="em-btn em-btn-primary" onClick={() => router.post(route('ememo.actions.copy', memo.uuid))}>
                <Copy aria-hidden="true" /> Copy to a new draft
            </button>,
        );

    const more: { label: string; run: () => void; danger?: boolean }[] = [];
    if (can.dispatch && can.edit) more.push({ label: memo.status.value === 'returned' ? 'Resubmit' : 'Submit memo', run: () => setDialog('sign') });
    if (can.return_to_drafter) more.push({ label: 'Return to drafter', run: () => setDialog('return-to-drafter') });
    if (can.print) more.push({ label: 'Print', run: () => window.open(route('ememo.print', memo.uuid), '_blank', 'noopener') });
    if (can.print)
        more.push({ label: 'Download PDF', run: () => window.open(`${route('ememo.print', memo.uuid)}?format=pdf`, '_blank', 'noopener') });
    if (can.task) more.push({ label: 'Create linked ATS assignment', run: () => setDialog('task') });
    if (can.bring_up && !memo.personal.bring_up) more.push({ label: 'Bring up on a date', run: () => setDialog('bring-up') });
    if (can.bring_up && memo.personal.bring_up)
        more.push({
            label: 'Cancel bring-up',
            run: () => router.delete(route('ememo.actions.bring-up.cancel', memo.uuid), { preserveScroll: true }),
        });
    if (can.flag)
        more.push({
            label: memo.personal.flagged ? 'Remove flag' : 'Flag for follow-up',
            run: () => router.post(route('ememo.actions.flag', memo.uuid), {}, { preserveScroll: true }),
        });
    if (can.link_file) more.push({ label: 'Link subject file', run: () => setDialog('link-file') });
    if (can.gateway && !memo.flagged_urgent) more.push({ label: 'Flag urgent', run: () => setDialog('flag-urgent') });
    if (memo.acknowledgement?.coverage_url) {
        const coverage = memo.acknowledgement.coverage_url;
        more.push({ label: 'Acknowledgement coverage', run: () => router.visit(coverage) });
    }
    more.push({ label: 'View memo history', run: () => setTab('history') });
    if (can.recall) more.push({ label: 'Recall memo', run: () => setDialog('recall'), danger: true });
    if (can.discard) more.push({ label: 'Discard draft', run: () => router.delete(route('ememo.drafts.destroy', memo.uuid)), danger: true });

    return (
        <EMemoLayout title={memo.reference ?? memo.subject ?? 'Memo'} active="ememo-dashboard">
            <nav className="em-crumbs" aria-label="Breadcrumb">
                <Link href={route('ememo.dashboard')}>e-Memo</Link> › {memo.type.label} › <span className="em-ref">{memo.reference ?? 'Draft'}</span>
            </nav>

            <div className="em-status-bar">
                <TagPill tag={memo.tag} />
                <strong>{memo.status.label}</strong>
                {memo.awaiting && <span className="em-muted">· {memo.awaiting}</span>}
                <span className="em-status-pills">
                    <span className="em-pill">{memo.action.label}</span>
                    <PriorityPill priority={memo.priority} />
                    <ConfidentialPill show={memo.confidential} />
                    {memo.due && <span className="em-pill">Due {memo.due}</span>}
                    {memo.personal.flagged && <span className="em-pill">Flagged</span>}
                    {memo.flagged_urgent && <span className="em-pill em-pill-bad">Flagged urgent by the gateway</span>}
                    {memo.acknowledgement && (
                        <span className="em-pill">
                            {memo.acknowledgement.acknowledged} of {memo.acknowledgement.addressed} acknowledged
                        </span>
                    )}
                </span>
            </div>

            {errors.memo && (
                <div className="em-note em-note-bad" role="alert">
                    {errors.memo}
                </div>
            )}
            {memo.gateway && (
                <div className="em-note">
                    Waiting at the {memo.gateway.unit ?? 'gateway'}
                    {memo.gateway.due ? `, to be placed by ${memo.gateway.due}` : ''}.
                    {memo.gateway.advisers.length > 0 && (
                        <> Advice: {memo.gateway.advisers.map((adviser) => `${adviser.office} (${adviser.state.toLowerCase()})`).join('; ')}.</>
                    )}
                </div>
            )}
            {memo.decisions.map((decision) => (
                <div key={decision.for} className={`em-note ${decision.outcome.value === 'not_approved' ? 'em-note-bad' : 'em-note-good'}`}>
                    <strong>
                        {decision.for}: {decision.outcome.label}
                    </strong>{' '}
                    · {decision.decided_by}
                    {decision.office ? `, ${decision.office}` : ''} · {decision.when}
                    {decision.recorded_by && ` · recorded by ${decision.recorded_by}`}
                    {decision.note && <p className="em-decision-note">{decision.note}</p>}
                </div>
            ))}
            {memo.closing_note && <div className="em-note">Closing note: {memo.closing_note}</div>}
            {memo.personal.bring_up && (
                <div className="em-note">
                    You set this memo aside until {memo.personal.bring_up.on} ({memo.personal.bring_up.reason.toLowerCase()})
                    {memo.personal.bring_up.note ? `: ${memo.personal.bring_up.note}` : '.'}
                </div>
            )}
            {memo.parent && (
                <div className="em-note">
                    Correction of <Link href={route('ememo.show', memo.parent.uuid)}>{memo.parent.reference}</Link>.
                </div>
            )}

            <div className="em-actions em-toolbar">
                {primary}
                {more.length > 0 && <MoreMenu items={more} />}
                {memo.date && (
                    <span className="em-pill em-file-pill" title={memo.subject_file?.title}>
                        <FolderOpen aria-hidden="true" />{' '}
                        {memo.subject_file
                            ? `${memo.subject_file.code}${memo.subject_file.folio ? ` · Folio ${memo.subject_file.folio}` : ''}`
                            : 'Not yet filed'}
                    </span>
                )}
            </div>

            <div className="em-memo-layout">
                <article className="em-paper" aria-label="Memo">
                    {memo.confidential && (
                        <div className="em-watermark" aria-hidden="true">
                            CONFIDENTIAL
                        </div>
                    )}
                    {memo.closed_at && (
                        <div className="em-stamp" aria-hidden="true">
                            CLOSED
                            <br />
                            {memo.closed_at}
                        </div>
                    )}
                    <header className="em-letterhead">
                        <img src="/images/moes-crest.jpg" alt="Coat of arms of the Republic of Uganda" />
                        <p className="em-country">The Republic of Uganda</p>
                        <p className="em-ministry">{memo.letterhead.line_1}</p>
                        {memo.letterhead.line_2 && <p>{memo.letterhead.line_2}</p>}
                        {memo.letterhead.address && <p className="em-address">{memo.letterhead.address}</p>}
                    </header>
                    <div className="em-flag" aria-hidden="true">
                        <i />
                        <i />
                        <i />
                    </div>
                    <p className="em-mtype">{memo.type.heading}</p>
                    <dl className="em-hdr">
                        <dt>TO:</dt>
                        <dd>{memo.address.to.join('; ') || '—'}</dd>
                        {memo.address.thru.length > 0 && (
                            <>
                                <dt>THRU:</dt>
                                <dd>
                                    <ol className="em-thru">
                                        {memo.address.thru.map((office, index) => (
                                            <li key={`${index}-${office}`}>{office}</li>
                                        ))}
                                    </ol>
                                </dd>
                            </>
                        )}
                        {memo.address.cc.length > 0 && (
                            <>
                                <dt>CC:</dt>
                                <dd>{memo.address.cc.join('; ')}</dd>
                            </>
                        )}
                        <dt>FROM:</dt>
                        <dd>{memo.address.from ?? '—'}</dd>
                        <dt>DATE:</dt>
                        <dd>{memo.date ?? DRAFT_ISSUE}</dd>
                        <dt>REF:</dt>
                        <dd className="em-ref">{memo.reference ?? DRAFT_ISSUE}</dd>
                        {memo.revision && (
                            <>
                                <dt>REVISION:</dt>
                                <dd>
                                    Version {memo.revision.version}, resubmitted {memo.revision.date}
                                </dd>
                            </>
                        )}
                    </dl>
                    <h2 className="em-subjline">{memo.subject || '(No subject yet)'}</h2>
                    {/* body_html is cleaned on the server (allow-listed formatting tags only). */}
                    <div className="em-body" dangerouslySetInnerHTML={{ __html: memo.body_html }} />
                    <div className="em-sig">
                        {memo.signature ? (
                            <>
                                {memo.signature.image_url && (
                                    <img src={memo.signature.image_url} alt={`Signature of ${memo.signature.signed_by ?? 'the signatory'}`} />
                                )}
                                <strong>{memo.signature.office}</strong>
                                <span>
                                    {memo.signature.statement} · {memo.signature.signed_at}
                                </span>
                            </>
                        ) : (
                            <span className="em-pill">Signature applied on dispatch</span>
                        )}
                    </div>
                    {memo.attachments.length > 0 && (
                        <ul className="em-attachments-list" aria-label="Attachments">
                            {memo.attachments.map((attachment) => (
                                <li key={attachment.id}>
                                    <Paperclip aria-hidden="true" />
                                    <a href={attachment.download_url}>{attachment.name}</a>
                                    <small>
                                        {attachment.size}
                                        {attachment.added_by ? ` · added by ${attachment.added_by}` : ''}
                                    </small>
                                </li>
                            ))}
                        </ul>
                    )}
                </article>

                <aside className="em-card em-side-panel">
                    <div className="em-tabs" role="tablist" aria-label="Memo details">
                        {memo.thread && (
                            <button
                                type="button"
                                role="tab"
                                id="em-tab-thread"
                                aria-selected={tab === 'thread'}
                                aria-controls="em-panel-thread"
                                onClick={() => setTab('thread')}
                            >
                                Thread {memo.thread.messages.length > 0 && <span className="em-count">{memo.thread.messages.length}</span>}
                            </button>
                        )}
                        <button
                            type="button"
                            role="tab"
                            id="em-tab-route"
                            aria-selected={tab === 'route'}
                            aria-controls="em-panel-route"
                            onClick={() => setTab('route')}
                        >
                            Route
                        </button>
                        <button
                            type="button"
                            role="tab"
                            id="em-tab-history"
                            aria-selected={tab === 'history'}
                            aria-controls="em-panel-history"
                            onClick={() => setTab('history')}
                        >
                            History
                        </button>
                    </div>
                    {tab === 'thread' && memo.thread ? (
                        <div role="tabpanel" id="em-panel-thread" aria-labelledby="em-tab-thread" className="em-panel">
                            <ThreadPanel uuid={memo.uuid} thread={memo.thread} />
                        </div>
                    ) : tab === 'route' ? (
                        <div role="tabpanel" id="em-panel-route" aria-labelledby="em-tab-route" className="em-panel">
                            <ol className="em-route">
                                {memo.route.map((stop, index) => (
                                    <li key={`${stop.role}-${index}`} className={`em-stop em-stop-${stop.state}`}>
                                        <strong>{stop.label}</strong>
                                        <span>
                                            {stop.role} · {stopState(stop.state)}
                                        </span>
                                        {stop.note && <small>{stop.note}</small>}
                                    </li>
                                ))}
                            </ol>
                            <h3>Clocks on this memo</h3>
                            {memo.clocks.length === 0 ? (
                                <p className="em-muted">No clock has started yet.</p>
                            ) : (
                                <div className="em-table-wrap">
                                    <table className="em-table">
                                        <thead>
                                            <tr>
                                                <th scope="col">Office</th>
                                                <th scope="col">Step</th>
                                                <th scope="col">Due</th>
                                                <th scope="col">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {memo.clocks.map((clock, index) => (
                                                <tr key={index}>
                                                    <td>{clock.office}</td>
                                                    <td>{clock.kind}</td>
                                                    <td>{clock.due}</td>
                                                    <td>{clock.state === 'Open' ? <TagPill tag={clock.tag} /> : clock.state}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            {memo.tasks.length > 0 && (
                                <>
                                    <h3>Linked ATS assignments</h3>
                                    <ul className="em-plain-list">
                                        {memo.tasks.map((task) => (
                                            <li key={task.reference}>
                                                {task.url ? (
                                                    <Link href={task.url}>{task.reference}</Link>
                                                ) : (
                                                    <span className="em-ref">{task.reference}</span>
                                                )}{' '}
                                                · {task.status} · {task.progress}%{task.due ? ` · due ${task.due}` : ''}
                                            </li>
                                        ))}
                                    </ul>
                                </>
                            )}
                        </div>
                    ) : (
                        <div role="tabpanel" id="em-panel-history" aria-labelledby="em-tab-history" className="em-panel">
                            <p className="em-hint">This history can only be added to. Nobody can change or delete it, administrators included.</p>
                            <ol className="em-history">
                                {memo.history.map((entry) => (
                                    <li key={entry.sequence}>
                                        <strong>{entry.event}</strong>
                                        <span>
                                            {entry.actor}
                                            {entry.post && `, ${entry.post}`}
                                        </span>
                                        <time>{entry.when}</time>
                                        {(entry.detail || entry.version) && (
                                            <small>
                                                {[entry.version ? `Version ${entry.version}` : null, entry.detail].filter(Boolean).join(' · ')}
                                            </small>
                                        )}
                                    </li>
                                ))}
                            </ol>
                            {memo.versions.length > 0 && (
                                <section className="em-versions" aria-labelledby="em-versions-title">
                                    <h3 id="em-versions-title">Versions</h3>
                                    {memo.versions.map((version) => (
                                        <details key={version.version} open={version.version === memo.version && memo.versions.length === 1}>
                                            <summary>
                                                Version {version.version} · {version.submitted_by} · {version.submitted_at}
                                            </summary>
                                            <p className="em-subjline">{version.subject}</p>
                                            {/* Stored as cleaned when submitted (allow-listed formatting tags only). */}
                                            <div className="em-body" dangerouslySetInnerHTML={{ __html: version.body_html }} />
                                            {version.attachments.length > 0 && <small>Attachments: {version.attachments.join(', ')}</small>}
                                        </details>
                                    ))}
                                </section>
                            )}
                        </div>
                    )}
                </aside>
            </div>

            {dialog === 'sign' && (
                <SignDialog
                    office={memo.address.from}
                    error={errors.credential}
                    confirmError={errors.confirm}
                    processing={processing}
                    onCancel={() => setDialog(null)}
                    onSign={(credential) =>
                        post(route('ememo.dispatch', memo.uuid), { credential, confirm: true, lock_version: memo.lock_version }, [
                            'credential',
                            'confirm',
                        ])
                    }
                />
            )}
            {dialog === 'endorse' && (
                <TextDialog
                    title="Forward / endorse"
                    description="The memo moves to the next officer in the chain, or to the addressee. Your minute is recorded in the audit trail."
                    label="Minute or comment (optional)"
                    submitLabel="Forward"
                    optional
                    processing={processing}
                    error={errors.note}
                    onCancel={() => setDialog(null)}
                    onSubmit={(note) => post(route('ememo.actions.endorse', memo.uuid), { note }, ['note'])}
                />
            )}
            {dialog === 'return' && (
                <TextDialog
                    title="Return for revision"
                    description="The memo goes straight back to the originator, who revises and resubmits it. It keeps its date and reference."
                    label="Reason (for example: revise, more information required)"
                    submitLabel="Return memo"
                    processing={processing}
                    error={errors.reason}
                    onCancel={() => setDialog(null)}
                    onSubmit={(reason) => post(route('ememo.actions.return', memo.uuid), { reason }, ['reason'])}
                />
            )}
            {dialog === 'return-to-drafter' && (
                <TextDialog
                    title="Return to the drafter"
                    description="The draft goes back to the officer who prepared it, with your note."
                    label="What should change?"
                    submitLabel="Return draft"
                    processing={processing}
                    error={errors.note}
                    onCancel={() => setDialog(null)}
                    onSubmit={(note) => post(route('ememo.drafts.return', memo.uuid), { note }, ['note'])}
                />
            )}
            {dialog === 'recall' && (
                <TextDialog
                    title="Recall this memo?"
                    description="Recall is only possible until a recipient opens the memo. You can then copy it to a new draft."
                    label="Reason for the recall"
                    submitLabel="Recall memo"
                    danger
                    processing={processing}
                    error={errors.reason}
                    onCancel={() => setDialog(null)}
                    onSubmit={(reason) => post(route('ememo.actions.recall', memo.uuid), { reason }, ['reason'])}
                />
            )}
            {dialog === 'minute' && memo.minute_options && (
                <MinuteDialog
                    memo={memo}
                    canTask={can.task}
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) =>
                        post(route('ememo.actions.minute', memo.uuid), data as RequestPayload, [
                            'targets',
                            'body',
                            'due_on',
                            'create_task',
                            'action_type',
                        ])
                    }
                />
            )}
            {dialog === 'bring-up' && (
                <BringUpDialog
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) => post(route('ememo.actions.bring-up', memo.uuid), data as RequestPayload, ['bring_up_on', 'reason', 'note'])}
                />
            )}
            {dialog === 'task' && (
                <TaskDialog
                    memo={memo}
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) =>
                        post(route('ememo.actions.task', memo.uuid), data as RequestPayload, ['title', 'assigned_to_user_ids', 'due_on'])
                    }
                />
            )}
            {(dialog === 'decision' || dialog === 'minister-decision') && (
                <DecisionDialog
                    memo={memo}
                    minister={dialog === 'minister-decision'}
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) =>
                        dialog === 'decision'
                            ? post(route('ememo.actions.decision', memo.uuid), data as RequestPayload, ['outcome', 'note'])
                            : post(
                                  route('ememo.actions.minister-decision', memo.uuid),
                                  data as RequestPayload,
                                  ['outcome', 'note', 'decided_by', 'file'],
                                  true,
                              )
                    }
                />
            )}
            {dialog === 'advice' && (
                <AdviceDialog
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) => post(route('ememo.gateway.advice', memo.uuid), data as RequestPayload, ['position_id', 'question'])}
                />
            )}
            {dialog === 'place' && (
                <TextDialog
                    title="Place before the principal"
                    description={
                        memo.gateway?.advisers.some((adviser) => adviser.state === 'Awaiting brief')
                            ? 'Some advice has not come back yet. The memo is delivered now; a brief that arrives later appears in the thread.'
                            : 'The memo is delivered to the addressed office. This is recorded as your action on behalf of the gateway.'
                    }
                    label="Note for the principal (optional)"
                    submitLabel="Place memo"
                    optional
                    processing={processing}
                    error={errors.note}
                    onCancel={() => setDialog(null)}
                    onSubmit={(note) => post(route('ememo.gateway.place', memo.uuid), { note }, ['note'])}
                />
            )}
            {dialog === 'gateway-return' && (
                <TextDialog
                    title="Return to the sender"
                    description="The memo goes back to the sending office for correction. Its clocks stop."
                    label="What needs correcting?"
                    submitLabel="Return memo"
                    processing={processing}
                    error={errors.reason}
                    onCancel={() => setDialog(null)}
                    onSubmit={(reason) => post(route('ememo.gateway.return', memo.uuid), { reason }, ['reason'])}
                />
            )}
            {dialog === 'flag-urgent' && (
                <TextDialog
                    title="Flag urgent"
                    description="The principal sees that the gateway flagged this memo as urgent. The signed memo is not changed."
                    label="Why it is urgent (optional)"
                    submitLabel="Flag urgent"
                    optional
                    processing={processing}
                    error={errors.note}
                    onCancel={() => setDialog(null)}
                    onSubmit={(note) => post(route('ememo.gateway.flag-urgent', memo.uuid), { note }, ['note'])}
                />
            )}
            {dialog === 'close' &&
                (memo.close_blockers.length > 0 ? (
                    <Modal
                        title="This memo cannot close yet"
                        onClose={() => setDialog(null)}
                        footer={
                            <button type="button" className="em-btn em-btn-primary" onClick={() => setDialog(null)}>
                                OK
                            </button>
                        }
                    >
                        <ul className="ememo em-plain-list">
                            {memo.close_blockers.map((blocker) => (
                                <li key={blocker}>{blocker}</li>
                            ))}
                        </ul>
                    </Modal>
                ) : (
                    <TextDialog
                        title="Close memo"
                        description="Every clock on the memo stops and the thread becomes read-only. The closing office can reopen it within the reopen window."
                        label="Closing note (optional)"
                        submitLabel="Close memo"
                        optional
                        processing={processing}
                        error={errors.note}
                        onCancel={() => setDialog(null)}
                        onSubmit={(note) => post(route('ememo.actions.close', memo.uuid), { note })}
                    />
                ))}
            {dialog === 'reopen' && (
                <TextDialog
                    title="Reopen memo"
                    description="The memo returns to the office that closed it, with a new clock."
                    label="Reason for reopening"
                    submitLabel="Reopen"
                    processing={processing}
                    error={errors.reason}
                    onCancel={() => setDialog(null)}
                    onSubmit={(reason) => post(route('ememo.actions.reopen', memo.uuid), { reason }, ['reason'])}
                />
            )}
            {dialog === 'link-file' && (
                <LinkFileDialog
                    current={memo.subject_file?.id ?? null}
                    files={memo.subject_files}
                    processing={processing}
                    error={errors.subject_file_id}
                    onCancel={() => setDialog(null)}
                    onSubmit={(id) => post(route('ememo.actions.subject-file', memo.uuid), { subject_file_id: id }, ['subject_file_id'])}
                />
            )}
            {dialog === 'forward' && (
                <ForwardDialog
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) => post(route('ememo.actions.forward', memo.uuid), data, ['position_id', 'note'])}
                />
            )}
        </EMemoLayout>
    );
}

/** Prototype "Link subject file": the holder picks an open file; Records give it a folio later. */
function LinkFileDialog({
    current,
    files,
    processing,
    error,
    onCancel,
    onSubmit,
}: {
    current: number | null;
    files: { value: number; label: string }[];
    processing: boolean;
    error?: string;
    onCancel: () => void;
    onSubmit: (id: number | null) => void;
}) {
    const [value, setValue] = useState<string>(current ? String(current) : '');

    return (
        <Modal
            title="Link to subject file"
            description="Subject file from the MoES file plan."
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button type="submit" form="em-link-file-form" className="em-btn em-btn-primary" disabled={processing || value === ''}>
                        Link file
                    </button>
                </>
            }
        >
            <form
                id="em-link-file-form"
                className="ememo em-dialog-form"
                onSubmit={(event) => {
                    event.preventDefault();
                    onSubmit(value ? Number(value) : null);
                }}
            >
                <div className="em-field">
                    <label htmlFor="em-link-file">
                        Subject file <span className="em-req">*</span>
                    </label>
                    <select
                        id="em-link-file"
                        value={value}
                        onChange={(event) => setValue(event.target.value)}
                        aria-invalid={error ? true : undefined}
                    >
                        <option value="">Choose a file</option>
                        {files.map((file) => (
                            <option key={file.value} value={file.value}>
                                {file.label}
                            </option>
                        ))}
                    </select>
                    <span className="em-hint">
                        {files.length === 0
                            ? 'No open subject file is available. Ask Records to open one.'
                            : 'The memo takes the next folio number on the file and inherits its retention class.'}
                    </span>
                    {error && (
                        <span className="em-error" role="alert">
                            {error}
                        </span>
                    )}
                </div>
            </form>
        </Modal>
    );
}

function stopState(state: string): string {
    return ({ done: 'Done', current: 'Now', pending: 'Waiting', skipped: 'Removed', returned: 'Returned' } as Record<string, string>)[state] ?? state;
}

function MoreMenu({ items }: { items: { label: string; run: () => void; danger?: boolean }[] }) {
    const [open, setOpen] = useState(false);
    const ref = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return;
        const close = (event: MouseEvent | KeyboardEvent) => {
            if (event instanceof KeyboardEvent ? event.key === 'Escape' : !ref.current?.contains(event.target as Node)) setOpen(false);
        };
        document.addEventListener('mousedown', close);
        document.addEventListener('keydown', close);
        return () => {
            document.removeEventListener('mousedown', close);
            document.removeEventListener('keydown', close);
        };
    }, [open]);

    return (
        <div className="em-more" ref={ref}>
            <button type="button" className="em-btn" aria-haspopup="menu" aria-expanded={open} onClick={() => setOpen((value) => !value)}>
                More <ChevronDown aria-hidden="true" />
            </button>
            {open && (
                <div className="em-menu" role="menu">
                    {items.map((item) => (
                        <button
                            key={item.label}
                            type="button"
                            role="menuitem"
                            className={item.danger ? 'em-danger' : undefined}
                            onClick={() => {
                                setOpen(false);
                                item.run();
                            }}
                        >
                            {item.label === 'Print' && <Printer aria-hidden="true" />}
                            {item.label.startsWith('Return') && <RotateCcw aria-hidden="true" />}
                            {item.label}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

function TextDialog({
    title,
    description,
    label,
    submitLabel,
    optional,
    danger,
    processing,
    error,
    onCancel,
    onSubmit,
}: {
    title: string;
    description: string;
    label: string;
    submitLabel: string;
    optional?: boolean;
    danger?: boolean;
    processing: boolean;
    error?: string;
    onCancel: () => void;
    onSubmit: (text: string) => void;
}) {
    const [text, setText] = useState('');
    const [touched, setTouched] = useState(false);
    const missing = !optional && text.trim() === '';
    const shown = error ?? (touched && missing ? 'This is required.' : '');

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setTouched(true);
        if (!missing) onSubmit(text.trim());
    };

    return (
        <Modal
            title={title}
            description={description}
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button
                        type="submit"
                        form="em-text-dialog"
                        className={`em-btn ${danger ? 'em-btn-danger' : 'em-btn-primary'}`}
                        disabled={processing}
                    >
                        {submitLabel}
                    </button>
                </>
            }
        >
            <form id="em-text-dialog" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-field">
                    <label htmlFor="em-text-dialog-input">
                        {label} {!optional && <span className="em-req">*</span>}
                    </label>
                    <textarea
                        id="em-text-dialog-input"
                        rows={3}
                        maxLength={1000}
                        value={text}
                        autoFocus
                        aria-invalid={shown ? true : undefined}
                        aria-describedby="em-text-dialog-error"
                        onChange={(event) => setText(event.target.value)}
                    />
                    <span className="em-error" id="em-text-dialog-error" role={shown ? 'alert' : undefined}>
                        {shown}
                    </span>
                </div>
            </form>
        </Modal>
    );
}

function ForwardDialog({
    processing,
    errors,
    onCancel,
    onSubmit,
}: {
    processing: boolean;
    errors: Record<string, string>;
    onCancel: () => void;
    onSubmit: (data: { position_id: number; note: string }) => void;
}) {
    const [office, setOffice] = useState<Office | null>(null);
    const [note, setNote] = useState('');
    const [touched, setTouched] = useState(false);

    return (
        <Modal
            title="Forward to another office"
            description="The office gets its own clock. Attachments go with the memo."
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button type="submit" form="em-forward-form" className="em-btn em-btn-primary" disabled={processing}>
                        Forward
                    </button>
                </>
            }
        >
            <form
                id="em-forward-form"
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    setTouched(true);
                    if (office) onSubmit({ position_id: office.id, note: note.trim() });
                }}
            >
                <OfficePicker
                    id="em-forward-office"
                    label={
                        <>
                            Office <span className="em-req">*</span>
                        </>
                    }
                    offices={office ? [office] : []}
                    placeholder={office ? '' : 'Type an office title'}
                    searchUrl={route('ememo.offices.search')}
                    disabled={false}
                    onAdd={(chosen) => setOffice(chosen)}
                    onRemove={() => setOffice(null)}
                    error={errors.position_id ?? (touched && !office ? 'Choose the office to forward to.' : undefined)}
                />
                <div className="em-field">
                    <label htmlFor="em-forward-note">Note (optional)</label>
                    <textarea id="em-forward-note" rows={2} maxLength={1000} value={note} onChange={(event) => setNote(event.target.value)} />
                </div>
            </form>
        </Modal>
    );
}
