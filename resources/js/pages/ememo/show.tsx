import Modal from '@/components/ats/modal';
import { AttachmentCards } from '@/components/ememo/attachment-viewer';
import EMemoLayout from '@/components/ememo/layout';
import ThreadPanel from '@/components/ememo/memo-thread';
import { AdviceDialog, BringUpDialog, DecisionDialog, MinuteDialog, SignaturePreview, TaskDialog } from '@/components/ememo/memo-work-dialogs';
import OfficePicker from '@/components/ememo/office-picker';
import SignDialog from '@/components/ememo/sign-dialog';
import { ConfidentialPill, PriorityPill, TagPill } from '@/components/ememo/tag-pill';
import {
    Archive,
    Check,
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    ClipboardList,
    Copy,
    FolderOpen,
    Forward,
    MailCheck,
    MessageSquareText,
    Paperclip,
    Pencil,
    Printer,
    RefreshCw,
    RotateCcw,
    Send,
    ShieldCheck,
    X,
} from '@/components/icons';
import { cn } from '@/lib/utils';
import type { MemoDetail, MemoOutcome, MemoTracker, Office, Option, ThruLine } from '@/types/ememo';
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
    | 'receive'
    | 'clarify'
    | 'clarify-reply'
    | 'clarify-withdraw'
    | 'link-file';
type Tab = 'history' | 'thread' | 'route';

/** DATE and REF are issued once, when the originator first submits the memo. */
const DRAFT_ISSUE = 'Draft – issued on submission';

export default function ShowMemo({ memo }: { memo: MemoDetail }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [dialog, setDialog] = useState<Dialog>(null);
    const [tab, setTab] = useState<Tab>('history');
    const [processing, setProcessing] = useState(false);
    const [decisionOutcome, setDecisionOutcome] = useState<string | undefined>(undefined);
    const can = memo.can;
    // Every action on the chain writes a signed minute: without a specimen on file the officer uploads one first.
    const acts = can.endorse || can.return || can.decide || can.close || can.forward || can.receive || can.clarify_reply || can.clarify_withdraw;
    const blocked = Boolean(memo.specimen.blocked);
    const needsSpecimen = !blocked && acts && !memo.specimen.on_file && memo.type.value !== 'circular';
    const openDecision = (outcome?: string) => {
        setDecisionOutcome(outcome);
        setDialog('decision');
    };

    const post = (url: string, data: RequestPayload, keepOpenOn: string[] = [], withFiles = false) => {
        setProcessing(true);
        router.post(url, data, {
            preserveScroll: true,
            forceFormData: withFiles,
            onSuccess: () => setDialog(null),
            onError: (errs) => {
                // A missing specimen signature is fixed inside the dialog, so it stays open for that too.
                if (![...keepOpenOn, 'signature'].some((key) => errs[key])) setDialog(null);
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
    // The addressee is the last step: Approve, Not approved, or Comment & close.
    if (can.decide) {
        primary.push(
            <button key="approve" type="button" className="em-btn em-btn-primary" onClick={() => openDecision('approved')}>
                <CheckCircle2 aria-hidden="true" /> Approve
            </button>,
        );
        primary.push(
            <button key="not-approve" type="button" className="em-btn" onClick={() => openDecision('not_approved')}>
                <X aria-hidden="true" /> Not approved
            </button>,
        );
    }
    // Closed and back with the originator: the memo is complete once they say they received it.
    if (can.receive)
        primary.push(
            button(
                'receive',
                <>
                    <MailCheck aria-hidden="true" /> Mark as received
                </>,
            ),
        );
    if (can.clarify_reply)
        primary.push(
            button(
                'clarify-reply',
                <>
                    <MessageSquareText aria-hidden="true" /> Reply &amp; send back
                </>,
            ),
        );
    if (can.clarify_withdraw)
        primary.push(
            button(
                'clarify-withdraw',
                <>
                    <RotateCcw aria-hidden="true" /> Withdraw request
                </>,
                false,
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
                <Forward aria-hidden="true" /> Comment &amp; forward
            </button>,
        );
    if (can.return)
        primary.push(
            <button key="return" type="button" className="em-btn" onClick={() => setDialog('return')}>
                <RotateCcw aria-hidden="true" /> Return
            </button>,
        );
    if (can.clarify)
        primary.push(
            button(
                'clarify',
                <>
                    <RefreshCw aria-hidden="true" /> Request clarification
                </>,
                false,
            ),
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
    const circular = memo.type.value === 'circular';
    if (can.close)
        primary.push(
            button(
                'close',
                <>
                    <Archive aria-hidden="true" /> {circular ? 'Close memo' : 'Comment & close'}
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
    if (can.decide) more.push({ label: 'Other decision (with conditions, deferred)', run: () => openDecision(undefined) });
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
    if (can.link_file)
        more.push({ label: memo.subject_file?.folio ? 'Move to another file' : 'Link subject file', run: () => setDialog('link-file') });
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
            {blocked && (acts || can.minute || can.dispatch) && (
                <div className="em-note em-note-bad" role="status">
                    {memo.specimen.blocked}
                </div>
            )}
            {!blocked && (needsSpecimen || errors.signature) && (
                <div className="em-note em-note-bad" role="alert">
                    {errors.signature ?? 'Upload your specimen signature before you act on this memo. It is added to your minute automatically.'}{' '}
                    <a className="em-link" href={memo.specimen.upload_url}>
                        Upload my signature
                    </a>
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
            {memo.clarification && (
                <div className="em-note em-note-warn" role="status">
                    <strong>
                        <RefreshCw aria-hidden="true" /> {memo.clarification.asker} asked {memo.clarification.asked} for clarification
                    </strong>{' '}
                    · {memo.clarification.when}
                    {memo.clarification.question && <p className="em-decision-note">{memo.clarification.question}</p>}
                </div>
            )}
            {memo.outcome && <OutcomePanel outcome={memo.outcome} />}
            {/* The outcome panel already carries the addressee's decision on a closed memo. */}
            {memo.decisions
                .filter((decision) => !memo.outcome || decision.for !== 'Decision')
                .map((decision) => (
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

            {memo.personal.bring_up && (
                <div className="em-note">
                    You set this memo aside until {memo.personal.bring_up.on} ({memo.personal.bring_up.reason.toLowerCase()})
                    {memo.personal.bring_up.note ? `: ${memo.personal.bring_up.note}` : '.'}
                </div>
            )}
            {memo.disposed_at && (
                <div className="em-note em-note-warn">
                    <strong>Disposed on {memo.disposed_at}</strong> through an approved disposal list. The record stays in e-Memo and cannot be
                    reopened.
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

            {memo.date && <StatusTracker tracker={memo.tracker} />}

            <div className="em-memo-layout">
                <article className="em-paper" aria-label="Memo">
                    {memo.confidential && (
                        <div className="em-watermark" aria-hidden="true">
                            CONFIDENTIAL
                        </div>
                    )}
                    {/* One standard header on screen, in print and in the PDF: crest and ministry on one line, address beneath. */}
                    <header className="em-memohead">
                        <img src="/images/moes-crest.jpg" alt="Ministry of Education and Sports logo" />
                        <span>Ministry of Education and Sports</span>
                    </header>
                    <div className="em-headlines">
                        {memo.letterhead.address && <p>{memo.letterhead.address}</p>}
                        {memo.letterhead.department && <p className="em-headdept">{memo.letterhead.department}</p>}
                    </div>
                    <hr className="em-memorule" />
                    <div className="em-mtype-row">
                        <p className="em-mtype">{memo.type.heading}</p>
                        {memo.closed_at && (
                            <div className="em-stamp" aria-hidden="true">
                                CLOSED
                                <br />
                                {memo.closed_at}
                            </div>
                        )}
                    </div>
                    <dl className="em-fields">
                        <dt>TO:</dt>
                        <dd>{memo.address.to.join('; ') || '—'}</dd>
                        {memo.address.thru.map((line) => (
                            <ThruRow key={line.label} line={line} />
                        ))}
                        <dt>FROM:</dt>
                        <dd className="em-from">
                            <span>{memo.address.from ?? '—'}</span>
                            {memo.signature ? (
                                <>
                                    {memo.signature.image_url && (
                                        <img src={memo.signature.image_url} alt={`Signature of ${memo.signature.signed_by ?? 'the originator'}`} />
                                    )}
                                    <small>
                                        {memo.signature.mode === 'for' ? `${memo.signature.statement} · ` : 'Signed '}
                                        {memo.signature.signed_at}
                                    </small>
                                </>
                            ) : (
                                <small>{memo.paper ? 'Signed on the paper original' : 'Signature and date added on submission'}</small>
                            )}
                        </dd>
                        {memo.address.cc.length > 0 && <FieldRow label="CC:" value={memo.address.cc.join('; ')} />}
                        <dt>DATE:</dt>
                        <dd>{memo.date ?? DRAFT_ISSUE}</dd>
                        <dt>REF:</dt>
                        <dd className="em-ref">{memo.reference ?? DRAFT_ISSUE}</dd>
                        {memo.paper && (
                            <FieldRow
                                label="ORIGINAL:"
                                value={[`Paper memo dated ${memo.paper.date}`, memo.paper.reference && `reference ${memo.paper.reference}`]
                                    .filter(Boolean)
                                    .join(', ')}
                            />
                        )}
                        {memo.revision && (
                            <FieldRow label="REVISION:" value={`Version ${memo.revision.version}, resubmitted ${memo.revision.date}`} />
                        )}
                        <dt>SUBJECT:</dt>
                        <dd className="em-subject-field">{memo.subject || '(No subject yet)'}</dd>
                    </dl>
                    {/* body_html is cleaned on the server (allow-listed formatting tags only). */}
                    <div className="em-body" dangerouslySetInnerHTML={{ __html: memo.body_html }} />
                    {memo.attachments.length > 0 && (
                        <section className="em-memo-files" aria-labelledby="em-memo-files">
                            <h3 id="em-memo-files">
                                <Paperclip aria-hidden="true" /> Attachments ({memo.attachments.length})
                            </h3>
                            <AttachmentCards files={memo.attachments} />
                        </section>
                    )}
                    {memo.date && <MinutesSection memo={memo} />}
                </article>

                <aside className="em-card em-side-panel">
                    <div className="em-tabs" role="tablist" aria-label="Memo details">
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
                                            {stop.mark && ` · ${stop.mark}`}
                                            {stop.rounds > 0 && ` · ${clarified(stop.rounds)}`}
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
                            <p className="em-hint">The main actions on this memo. Nobody can change or delete them, administrators included.</p>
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
                    specimen={memo.specimen}
                    reload={['memo']}
                    memoForCode={async () => memo.uuid}
                    signatureError={errors.signature}
                    problems={Object.entries(errors)
                        .filter(([key]) => !['credential', 'confirm', 'signature'].includes(key))
                        .map(([, message]) => message)}
                    processing={processing}
                    onCancel={() => setDialog(null)}
                    onSign={(credential) =>
                        post(route('ememo.dispatch', memo.uuid), { credential, confirm: true, lock_version: memo.lock_version }, [
                            'credential',
                            'confirm',
                            'memo',
                            'position_id',
                        ])
                    }
                />
            )}
            {dialog === 'endorse' && (
                <TextDialog
                    title="Comment & forward"
                    description={`Your minute is written on the memo with your signature and the date, and the memo goes on to ${nextStop(memo)}. It cannot be edited afterwards.`}
                    label="Your minute"
                    submitLabel="Sign and forward"
                    phrases={memo.phrases}
                    footer={<SignaturePreview specimen={memo.specimen} error={errors.signature} />}
                    blocked={blocked || !memo.specimen.on_file}
                    processing={processing}
                    error={errors.note}
                    onCancel={() => setDialog(null)}
                    onSubmit={(note) => post(route('ememo.actions.endorse', memo.uuid), { note }, ['note', 'signature'])}
                />
            )}
            {dialog === 'return' && memo.return_targets && (
                <ReturnDialog
                    targets={memo.return_targets}
                    specimen={memo.specimen}
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) => post(route('ememo.actions.return', memo.uuid), data, ['reason', 'to', 'signature'])}
                />
            )}
            {dialog === 'clarify' && (
                <ClarifyDialog
                    targets={memo.clarify_targets}
                    specimen={memo.specimen}
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) => post(route('ememo.clarification.store', memo.uuid), data, ['target', 'question', 'signature'])}
                />
            )}
            {dialog === 'clarify-reply' && memo.clarification && (
                <TextDialog
                    title="Reply & send back"
                    description={`Your reply is written on the memo with your signature and the date, and the memo goes straight back to ${memo.clarification.asker}. It cannot be edited afterwards.`}
                    label={`Your reply to ${memo.clarification.asker}`}
                    submitLabel="Sign and send back"
                    intro={memo.clarification.question}
                    footer={<SignaturePreview specimen={memo.specimen} error={errors.signature} />}
                    blocked={blocked || !memo.specimen.on_file}
                    processing={processing}
                    error={errors.reply}
                    onCancel={() => setDialog(null)}
                    onSubmit={(reply) => post(route('ememo.clarification.reply', memo.uuid), { reply }, ['reply', 'signature'])}
                />
            )}
            {dialog === 'clarify-withdraw' && memo.clarification && (
                <TextDialog
                    title="Withdraw your request?"
                    description={`The memo comes back to you without a reply from ${memo.clarification.asked}. Your question stays on the memo, and the withdrawal is added below it.`}
                    label="Reason (optional)"
                    submitLabel="Sign and take it back"
                    optional
                    footer={<SignaturePreview specimen={memo.specimen} error={errors.signature} />}
                    blocked={blocked || !memo.specimen.on_file}
                    processing={processing}
                    error={errors.reason}
                    onCancel={() => setDialog(null)}
                    onSubmit={(reason) => post(route('ememo.clarification.withdraw', memo.uuid), { reason }, ['reason', 'signature'])}
                />
            )}
            {dialog === 'receive' && (
                <TextDialog
                    title="Mark as received"
                    description="This confirms that the closed memo reached you. It is signed and dated in the minutes, and the memo is then complete."
                    label="Comment (optional)"
                    submitLabel="Sign as received"
                    optional
                    footer={<SignaturePreview specimen={memo.specimen} error={errors.signature} />}
                    blocked={blocked || !memo.specimen.on_file}
                    processing={processing}
                    error={errors.note}
                    onCancel={() => setDialog(null)}
                    onSubmit={(note) => post(route('ememo.actions.receive', memo.uuid), { note }, ['note', 'signature'])}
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
                    initialOutcome={dialog === 'decision' ? decisionOutcome : undefined}
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) =>
                        dialog === 'decision'
                            ? post(route('ememo.actions.decision', memo.uuid), data as RequestPayload, ['outcome', 'note', 'signature'])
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
                        title={circular ? 'Close memo' : 'Comment & close'}
                        description={
                            circular
                                ? 'Every clock on the memo stops and the thread becomes read-only. The closing office can reopen it within the reopen window.'
                                : 'Your closing minute is written on the memo with your signature and the date. The memo goes back to the originator, and the officers it passed through get a copy. You can reopen it within the reopen window.'
                        }
                        warning={memo.unfiled_warning}
                        label={circular ? 'Closing note (optional)' : 'Your closing minute'}
                        submitLabel={circular ? 'Close memo' : 'Sign and close'}
                        optional={circular}
                        phrases={circular ? undefined : memo.phrases}
                        footer={circular ? undefined : <SignaturePreview specimen={memo.specimen} error={errors.signature} />}
                        blocked={!circular && (blocked || !memo.specimen.on_file)}
                        processing={processing}
                        error={errors.note}
                        onCancel={() => setDialog(null)}
                        onSubmit={(note) => post(route('ememo.actions.close', memo.uuid), { note }, ['note', 'signature'])}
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
                    moving={Boolean(memo.subject_file?.folio)}
                    error={errors.subject_file_id}
                    reasonError={errors.reason}
                    onCancel={() => setDialog(null)}
                    onSubmit={(id, reason) =>
                        post(
                            route(can.registry_file ? 'ememo.registry.file' : 'ememo.actions.subject-file', memo.uuid),
                            { subject_file_id: id, ...(reason ? { reason } : {}) },
                            ['subject_file_id', 'reason'],
                        )
                    }
                />
            )}
            {dialog === 'forward' && (
                <ForwardDialog
                    specimen={memo.specimen}
                    processing={processing}
                    errors={errors}
                    onCancel={() => setDialog(null)}
                    onSubmit={(data) => post(route('ememo.actions.forward', memo.uuid), data, ['position_id', 'note', 'signature'])}
                />
            )}
        </EMemoLayout>
    );
}

/** Prototype "Link subject file": the holder picks an open file; Records give it a folio later. */
function LinkFileDialog({
    current,
    files,
    moving,
    processing,
    error,
    reasonError,
    onCancel,
    onSubmit,
}: {
    current: number | null;
    files: { value: number; label: string }[];
    processing: boolean;
    error?: string;
    onCancel: () => void;
    /** The memo has a folio already: Records moves it, and says why. */
    moving?: boolean;
    reasonError?: string;
    onSubmit: (id: number | null, reason: string) => void;
}) {
    const [value, setValue] = useState<string>(current ? String(current) : '');
    const [reason, setReason] = useState('');

    return (
        <Modal
            title={moving ? 'Move to another subject file' : 'Link to subject file'}
            description={
                moving
                    ? 'The memo takes the next folio on the new file. The folio it leaves is not used again.'
                    : 'The memo takes the next folio number on the file and inherits its retention class.'
            }
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button
                        type="submit"
                        form="em-link-file-form"
                        className="em-btn em-btn-primary"
                        disabled={processing || value === '' || (moving && (reason.trim() === '' || value === String(current)))}
                    >
                        {moving ? 'Move memo' : 'Link file'}
                    </button>
                </>
            }
        >
            <form
                id="em-link-file-form"
                className="ememo em-dialog-form"
                onSubmit={(event) => {
                    event.preventDefault();
                    onSubmit(value ? Number(value) : null, reason.trim());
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
                {moving && (
                    <div className="em-field">
                        <label htmlFor="em-link-reason">
                            Reason for moving it <span className="em-req">*</span>
                        </label>
                        <input type="text" id="em-link-reason" maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} />
                        {reasonError && (
                            <span className="em-error" role="alert">
                                {reasonError}
                            </span>
                        )}
                    </div>
                )}
            </form>
        </Modal>
    );
}

function stopState(state: string): string {
    return (
        (
            {
                done: 'Done',
                current: 'Now',
                pending: 'Waiting',
                skipped: 'Removed',
                returned: 'Returned',
                clarifying: 'On hold',
            } as Record<string, string>
        )[state] ?? state
    );
}

/** Rounds of clarification already answered at a stop. */
function clarified(rounds: number): string {
    return rounds === 1 ? 'asked for clarification once' : `asked for clarification ${rounds} times`;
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
    phrases,
    intro,
    warning,
    footer,
    blocked,
    processing,
    error,
    onCancel,
    onSubmit,
}: {
    title: string;
    description: string;
    /** Something to know first that does not stop the action. */
    warning?: string | null;
    label: string;
    submitLabel: string;
    optional?: boolean;
    danger?: boolean;
    /** Standard minute phrases: a click fills the text, which can then be edited. */
    phrases?: string[];
    /** What is being answered, shown above the text box. */
    intro?: string | null;
    footer?: ReactNode;
    /** The action cannot be taken yet (no specimen signature on file). */
    blocked?: boolean;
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
                        disabled={processing || blocked}
                    >
                        {submitLabel}
                    </button>
                </>
            }
        >
            <form id="em-text-dialog" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                {warning && <div className="em-note em-note-warn">{warning}</div>}
                {intro && <blockquote className="em-dialog-quote">{intro}</blockquote>}
                <div className="em-field">
                    <label htmlFor="em-text-dialog-input">
                        {label} {!optional && <span className="em-req">*</span>}
                    </label>
                    {phrases && phrases.length > 0 && (
                        <div className="em-phrases" aria-label="Standard minutes">
                            {phrases.map((phrase) => (
                                <button key={phrase} type="button" onClick={() => setText(phrase)}>
                                    {phrase}
                                </button>
                            ))}
                        </div>
                    )}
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
                {footer}
            </form>
        </Modal>
    );
}

/** Where a Comment & forward sends the memo next, in words. */
function nextStop(memo: MemoDetail): string {
    const current = memo.route.findIndex((stop) => stop.state === 'current' && stop.role === 'Thru');
    const next = memo.route.slice(current + 1).find((stop) => stop.state !== 'skipped' && stop.role !== 'Forwarded');
    return next?.label ?? 'the addressee';
}

function FieldRow({ label, value }: { label: string; value: string }) {
    return (
        <>
            <dt>{label}</dt>
            <dd>{value}</dd>
        </>
    );
}

/** A Thru officer, and once they have acted their signature, the time and their comment, set out like FROM. */
function ThruRow({ line: { label, officer, minute } }: { line: ThruLine }) {
    return (
        <>
            <dt>{label}</dt>
            <dd className="em-from">
                <span>{officer}</span>
                {minute?.signature_url && <img src={minute.signature_url} alt={`Signature of ${minute.name}`} />}
                {minute && <small>{minute.status}</small>}
                {minute?.comment && <p className="em-from-comment">{minute.comment}</p>}
            </dd>
        </>
    );
}

/** ITO ✔ → SITO ✔ → PITO (with it now) → C/LEIT, with who holds it and for how long. */
function StatusTracker({ tracker }: { tracker: MemoTracker }) {
    return (
        <section className="em-tracker" aria-label="Where this memo is">
            <ol>
                {tracker.steps.map((step, index) => (
                    <li key={`${step.role}-${step.label}-${index}`}>
                        {index > 0 && <ChevronRight className="em-track-arrow" aria-hidden="true" />}
                        <span className={cn('em-track-step', `em-track-${step.state}`)}>
                            {step.state === 'done' && <Check aria-hidden="true" />}
                            {step.label}
                            <span className="em-sr">
                                {' '}
                                ({step.role}, {trackState(step.state)})
                            </span>
                            {step.state === 'clarifying' && <RefreshCw aria-hidden="true" />}
                            {step.mark && <span> ({step.mark})</span>}
                            {step.rounds > 0 && (
                                <span className="em-track-rounds" title={clarified(step.rounds)}>
                                    <RefreshCw aria-hidden="true" />
                                    <span aria-hidden="true">{step.rounds}</span>
                                    <span className="em-sr"> {clarified(step.rounds)}</span>
                                </span>
                            )}
                            {step.state === 'current' && step.role !== 'Return' && <span aria-hidden="true"> · now</span>}
                            {step.state === 'returned' && <span aria-hidden="true"> · returned</span>}
                        </span>
                    </li>
                ))}
            </ol>
            {tracker.holder && (
                <p>
                    With <strong>{tracker.holder.label}</strong>
                    {tracker.holder.for && (
                        <>
                            {' '}
                            for <strong>{tracker.holder.for}</strong>
                        </>
                    )}
                    {tracker.holder.since && <> · since {tracker.holder.since}</>}
                </p>
            )}
        </section>
    );
}

function trackState(state: string): string {
    return (
        ({ done: 'done', current: 'has it now', pending: 'waiting', returned: 'returned', clarifying: 'on hold' } as Record<string, string>)[state] ??
        state
    );
}

/**
 * How the memo ended: the final minute with who signed it and when, the
 * decision, and whether it has been received. The originator and the Thru
 * officers see it first thing when they open the closed memo.
 */
function OutcomePanel({ outcome }: { outcome: MemoOutcome }) {
    return (
        <section className={cn('em-outcome', `em-outcome-${outcome.tone}`)} aria-labelledby="em-outcome-title">
            <div>
                <h2 id="em-outcome-title">
                    {outcome.decision ? `Decision: ${outcome.decision}` : outcome.comment ? 'Closed with comment' : 'Closed'}
                    {outcome.copy && <span className="em-pill">For your information</span>}
                </h2>
                {outcome.comment && <p className="em-minute-text">{outcome.comment}</p>}
                <p className="em-outcome-meta">
                    {outcome.returned_to ? `Returned to ${outcome.returned_to}. ` : ''}
                    {outcome.received
                        ? `Received by ${outcome.received.by ?? 'the originator'} on ${outcome.received.when}.`
                        : outcome.returned_to
                          ? 'Not yet marked as received.'
                          : ''}
                </p>
            </div>
            <div className="em-minute-sign">
                {outcome.signature_url && <img src={outcome.signature_url} alt={`Signature of ${outcome.name ?? 'the officer'}`} />}
                <strong>{[outcome.office, outcome.name].filter(Boolean).join(' – ')}</strong>
                <time>{outcome.when}</time>
            </div>
        </section>
    );
}

/**
 * Minutes / endorsements on the memo: each officer's name and post, minute,
 * specimen signature, date and time, and the action, oldest first, the way
 * minutes run down a paper memo. Entries are never edited.
 */
function MinutesSection({ memo }: { memo: MemoDetail }) {
    const { submitted, flow } = memo;

    return (
        <section className="em-minutes" aria-labelledby="em-minutes-title">
            <h3 id="em-minutes-title">Minutes and comments</h3>
            {flow.length > 1 && (
                <p className="em-minutes-flow">
                    <strong>Flow:</strong> {flow.join(' → ')}
                </p>
            )}
            <ol>
                {submitted && (
                    <li className="em-minute">
                        <div>
                            <div className="em-minute-head">
                                <span className="em-minute-stage">From</span>
                                <strong>{[submitted.name, submitted.role].filter(Boolean).join(' – ')}</strong>
                                <span className="em-tag">Submitted to {submitted.target}</span>
                            </div>
                        </div>
                        <div className="em-minute-sign">
                            <time>{submitted.when}</time>
                        </div>
                    </li>
                )}
                {memo.endorsements.map((entry) => (
                    <li key={`${entry.source}-${entry.id}`} className="em-minute">
                        <div>
                            <div className="em-minute-head">
                                <span className="em-minute-stage">{entry.role}</span>
                                <strong>
                                    {entry.name} – {entry.short_title ?? entry.title}
                                </strong>
                                <span className={cn('em-tag', entry.action.tone !== 'neutral' && `em-tag-${entry.action.tone}`)}>
                                    {entry.action.text}
                                </span>
                                {entry.version > 1 && <span className="em-muted">Version {entry.version}</span>}
                            </div>
                            {entry.comment && <p className="em-minute-text">{entry.comment}</p>}
                        </div>
                        <div className="em-minute-sign">
                            {entry.signature_url ? (
                                <img src={entry.signature_url} alt={`Signature of ${entry.name}`} />
                            ) : (
                                <span className="em-minute-nosig">{entry.signature_note ?? 'No signature on file'}</span>
                            )}
                            <time>{entry.when}</time>
                        </div>
                    </li>
                ))}
            </ol>
            {memo.endorsements.length === 0 && <p className="em-muted">No comments yet. Each officer’s comment appears here when they act.</p>}
        </section>
    );
}

/** Ask an officer who has already acted on the memo; it comes back here when they reply. */
function ClarifyDialog({
    targets,
    specimen,
    processing,
    errors,
    onCancel,
    onSubmit,
}: {
    targets: Option[];
    specimen: MemoDetail['specimen'];
    processing: boolean;
    errors: Record<string, string>;
    onCancel: () => void;
    onSubmit: (data: { target: string; question: string }) => void;
}) {
    const [target, setTarget] = useState(targets.length === 1 ? targets[0].value : '');
    const [question, setQuestion] = useState('');
    const [touched, setTouched] = useState(false);
    const targetError = errors.target ?? (touched && target === '' ? 'Choose the officer to ask.' : '');
    const questionError = errors.question ?? (touched && question.trim() === '' ? 'Write your question.' : '');

    return (
        <Modal
            title="Request clarification"
            description="The memo goes to the officer you choose and comes straight back to you when they reply. Officers further along see nothing until you forward it. Your question and their reply stay on the memo as signed, dated minutes."
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button
                        type="submit"
                        form="em-clarify-form"
                        className="em-btn em-btn-primary"
                        disabled={processing || Boolean(specimen.blocked) || !specimen.on_file}
                    >
                        Sign and ask
                    </button>
                </>
            }
        >
            <form
                id="em-clarify-form"
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    setTouched(true);
                    if (target !== '' && question.trim() !== '') onSubmit({ target, question: question.trim() });
                }}
            >
                <div className="em-field">
                    <label htmlFor="em-clarify-target">
                        Ask <span className="em-req">*</span>
                    </label>
                    <select
                        id="em-clarify-target"
                        value={target}
                        aria-invalid={targetError ? true : undefined}
                        aria-describedby="em-clarify-target-error"
                        onChange={(event) => setTarget(event.target.value)}
                    >
                        <option value="">Choose an officer who has already acted</option>
                        {targets.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                    <span className="em-error" id="em-clarify-target-error" role={targetError ? 'alert' : undefined}>
                        {targetError}
                    </span>
                </div>
                <div className="em-field">
                    <label htmlFor="em-clarify-question">
                        Your question <span className="em-req">*</span>
                    </label>
                    <textarea
                        id="em-clarify-question"
                        rows={3}
                        maxLength={1000}
                        value={question}
                        aria-invalid={questionError ? true : undefined}
                        aria-describedby="em-clarify-question-error"
                        onChange={(event) => setQuestion(event.target.value)}
                    />
                    <span className="em-error" id="em-clarify-question-error" role={questionError ? 'alert' : undefined}>
                        {questionError}
                    </span>
                </div>
                <SignaturePreview specimen={specimen} error={errors.signature} />
            </form>
        </Modal>
    );
}

/** Return with a comment: to the officer before you in the chain, or straight to the originator. */
function ReturnDialog({
    targets,
    specimen,
    processing,
    errors,
    onCancel,
    onSubmit,
}: {
    targets: { previous: string | null; originator: string };
    specimen: MemoDetail['specimen'];
    processing: boolean;
    errors: Record<string, string>;
    onCancel: () => void;
    onSubmit: (data: { to: 'previous' | 'originator'; reason: string }) => void;
}) {
    const [to, setTo] = useState<'previous' | 'originator'>(targets.previous ? 'previous' : 'originator');
    const [reason, setReason] = useState('');
    const [touched, setTouched] = useState(false);
    const missing = reason.trim() === '';
    const shown = errors.reason ?? (touched && missing ? 'Say why you are returning it.' : '');

    return (
        <Modal
            title="Return"
            description="Your comment is written on the memo as a signed, dated minute, and the memo goes back. It cannot be edited afterwards."
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button
                        type="submit"
                        form="em-return-form"
                        className="em-btn em-btn-primary"
                        disabled={processing || Boolean(specimen.blocked) || !specimen.on_file}
                    >
                        Sign and return
                    </button>
                </>
            }
        >
            <form
                id="em-return-form"
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    setTouched(true);
                    if (!missing) onSubmit({ to, reason: reason.trim() });
                }}
            >
                <fieldset className="em-radio-list">
                    <legend>Return to</legend>
                    {targets.previous && (
                        <label>
                            <input type="radio" name="em-return-to" checked={to === 'previous'} onChange={() => setTo('previous')} />
                            {targets.previous} (the previous officer), who can forward it again or return it further
                        </label>
                    )}
                    <label>
                        <input type="radio" name="em-return-to" checked={to === 'originator'} onChange={() => setTo('originator')} />
                        {targets.originator} (the originator), to revise and resubmit with the same date and reference
                    </label>
                    {errors.to && (
                        <span className="em-error" role="alert">
                            {errors.to}
                        </span>
                    )}
                </fieldset>
                <div className="em-field">
                    <label htmlFor="em-return-reason">
                        Comment explaining why <span className="em-req">*</span>
                    </label>
                    <textarea
                        id="em-return-reason"
                        rows={3}
                        maxLength={1000}
                        value={reason}
                        autoFocus
                        aria-invalid={shown ? true : undefined}
                        aria-describedby="em-return-reason-error"
                        onChange={(event) => setReason(event.target.value)}
                    />
                    <span className="em-error" id="em-return-reason-error" role={shown ? 'alert' : undefined}>
                        {shown}
                    </span>
                </div>
                <SignaturePreview specimen={specimen} error={errors.signature} />
            </form>
        </Modal>
    );
}

function ForwardDialog({
    specimen,
    processing,
    errors,
    onCancel,
    onSubmit,
}: {
    specimen: MemoDetail['specimen'];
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
                    <button type="submit" form="em-forward-form" className="em-btn em-btn-primary" disabled={processing || Boolean(specimen.blocked)}>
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
                <SignaturePreview specimen={specimen} error={errors.signature} />
            </form>
        </Modal>
    );
}
