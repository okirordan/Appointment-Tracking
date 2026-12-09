import { Paperclip } from '@/components/icons';
import { composerRule } from '@/lib/ememo';
import type { MemoThread, ThreadMessage } from '@/types/ememo';
import { router, usePage } from '@inertiajs/react';
import { useRef, useState, type FormEvent } from 'react';

/** The memo thread (FR-5.2): every kind of message, oldest first, with the composer underneath. */
export default function ThreadPanel({ uuid, thread }: { uuid: string; thread: MemoThread }) {
    const [quoted, setQuoted] = useState<ThreadMessage | null>(null);
    const byId = new Map(thread.messages.map((message) => [message.id, message]));

    return (
        <div className="em-thread">
            {thread.messages.length === 0 ? (
                <p className="em-muted">No messages yet.</p>
            ) : (
                <ol className="em-messages" aria-label="Thread messages">
                    {thread.messages.map((message) => (
                        <li key={message.id} id={`em-message-${message.id}`} className={`em-message em-message-${message.kind.value}`}>
                            <div className="em-message-head">
                                <span className="em-pill">{message.kind.label}</span>
                                <strong>{message.author}</strong>
                                {message.office && <span>{message.acting ?? message.office}</span>}
                                <time>{message.when}</time>
                            </div>
                            {message.direct_to && <p className="em-message-direct">Only for {message.direct_to} and you</p>}
                            {message.corrects !== null && (
                                <p className="em-message-ref">
                                    Corrects{' '}
                                    <a href={`#em-message-${message.corrects}`}>
                                        {byId.get(message.corrects)?.kind.label.toLowerCase() ?? 'a message'} above
                                    </a>
                                </p>
                            )}
                            {message.answers !== null && (
                                <p className="em-message-ref">
                                    Answers <a href={`#em-message-${message.answers}`}>the query above</a>
                                </p>
                            )}
                            {message.quoted && <blockquote>{message.quoted}</blockquote>}
                            {message.minute && (
                                <p className="em-message-minute">
                                    To {message.minute.to.join('; ')} · {message.minute.action}
                                    {message.minute.due && ` · due ${message.minute.due}`}
                                    {message.minute.task && ` · ATS assignment ${message.minute.task}`}
                                </p>
                            )}
                            <p className="em-message-body">{message.body}</p>
                            {message.attachments.length > 0 && (
                                <ul className="em-attachments-list">
                                    {message.attachments.map((file) => (
                                        <li key={file.id}>
                                            <Paperclip aria-hidden="true" />
                                            <a href={file.download_url}>{file.name}</a>
                                            <small>{file.size}</small>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <div className="em-message-foot">
                                {message.corrected_by.length > 0 && <span className="em-pill em-pill-warn">Corrected below</span>}
                                {message.answered === false && <span className="em-pill em-pill-warn">Awaiting answer</span>}
                                {message.answered === true && <span className="em-pill">Answered</span>}
                                {thread.can_post && message.kind.value !== 'minute' && (
                                    <button type="button" className="em-link" onClick={() => setQuoted(message)}>
                                        Quote
                                    </button>
                                )}
                            </div>
                        </li>
                    ))}
                </ol>
            )}
            {thread.locked && <p className="em-note">This memo is closed. Its thread can be read but not added to.</p>}
            {thread.can_post && <Composer uuid={uuid} thread={thread} quoted={quoted} onClearQuote={() => setQuoted(null)} />}
        </div>
    );
}

function Composer({
    uuid,
    thread,
    quoted,
    onClearQuote,
}: {
    uuid: string;
    thread: MemoThread;
    quoted: ThreadMessage | null;
    onClearQuote: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [kind, setKind] = useState(thread.kinds[0]?.value ?? 'comment');
    const [audience, setAudience] = useState<'all' | 'direct'>('all');
    const [direct, setDirect] = useState('');
    const [target, setTarget] = useState('');
    const [body, setBody] = useState('');
    const [files, setFiles] = useState<File[]>([]);
    const [processing, setProcessing] = useState(false);
    const fileInput = useRef<HTMLInputElement>(null);
    const rule = composerRule(kind);
    const showDirect = rule.audience === 'direct' || (rule.audience === 'choose' && audience === 'direct');
    const targets = rule.needs === 'query' ? thread.open_queries : rule.needs === 'own' ? thread.own_messages : [];
    const unavailable =
        (rule.needs === 'query' && targets.length === 0 && 'No query is waiting for your answer.') ||
        (rule.needs === 'own' && targets.length === 0 && 'You have no message to correct.') ||
        (showDirect && thread.direct_offices.length === 0 && 'There is no other office on this memo to write to directly.') ||
        null;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setProcessing(true);
        router.post(
            route('ememo.actions.message', uuid),
            {
                kind,
                body,
                audience: rule.audience === 'direct' ? 'direct' : rule.audience === 'inherit' ? null : audience,
                direct_position_id: showDirect && direct ? Number(direct) : null,
                answers_message_id: rule.needs === 'query' && target ? Number(target) : null,
                corrects_message_id: rule.needs === 'own' && target ? Number(target) : null,
                quoted_message_id: quoted?.id ?? null,
                files,
            },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    setBody('');
                    setFiles([]);
                    setTarget('');
                    onClearQuote();
                    if (fileInput.current) fileInput.current.value = '';
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <form className="em-composer em-form" onSubmit={submit} noValidate aria-labelledby="em-composer-title">
            <h3 id="em-composer-title">Write in the thread</h3>
            <div className="em-field">
                <label htmlFor="em-composer-kind">Message type</label>
                <select
                    id="em-composer-kind"
                    value={kind}
                    onChange={(event) => {
                        setKind(event.target.value);
                        setTarget('');
                    }}
                    aria-describedby="em-composer-kind-hint"
                >
                    {thread.kinds.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
                <span className="em-hint" id="em-composer-kind-hint">
                    {rule.hint}
                </span>
                <span className="em-error" role={errors.kind ? 'alert' : undefined}>
                    {errors.kind}
                </span>
            </div>

            {rule.audience === 'choose' && thread.direct_offices.length > 0 && (
                <fieldset className="em-toggles">
                    <legend className="em-label">Who sees it</legend>
                    <label className="em-check">
                        <input type="radio" name="em-audience" checked={audience === 'all'} onChange={() => setAudience('all')} /> Everyone on the
                        memo
                    </label>
                    <label className="em-check">
                        <input type="radio" name="em-audience" checked={audience === 'direct'} onChange={() => setAudience('direct')} /> One office
                        only
                    </label>
                </fieldset>
            )}
            {showDirect && thread.direct_offices.length > 0 && (
                <div className="em-field">
                    <label htmlFor="em-composer-direct">
                        Office <span className="em-req">*</span>
                    </label>
                    <select
                        id="em-composer-direct"
                        value={direct}
                        onChange={(event) => setDirect(event.target.value)}
                        aria-invalid={errors.direct_position_id ? true : undefined}
                    >
                        <option value="">Choose an office</option>
                        {thread.direct_offices.map((office) => (
                            <option key={office.id} value={office.id}>
                                {office.label}
                            </option>
                        ))}
                    </select>
                    <span className="em-error" role={errors.direct_position_id ? 'alert' : undefined}>
                        {errors.direct_position_id}
                    </span>
                </div>
            )}
            {rule.needs !== null && targets.length > 0 && (
                <div className="em-field">
                    <label htmlFor="em-composer-target">
                        {rule.needs === 'query' ? 'Query you are answering' : 'Your message to correct'} <span className="em-req">*</span>
                    </label>
                    <select id="em-composer-target" value={target} onChange={(event) => setTarget(event.target.value)}>
                        <option value="">Choose</option>
                        {targets.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                    <span className="em-error" role={errors.answers_message_id || errors.corrects_message_id ? 'alert' : undefined}>
                        {errors.answers_message_id ?? errors.corrects_message_id}
                    </span>
                </div>
            )}

            {quoted && (
                <div className="em-quote-preview">
                    <blockquote>{quoted.body.slice(0, 200)}</blockquote>
                    <button type="button" className="em-link" onClick={onClearQuote}>
                        Remove quote
                    </button>
                </div>
            )}

            <div className="em-field">
                <label htmlFor="em-composer-body">
                    Message <span className="em-req">*</span>
                </label>
                <textarea
                    id="em-composer-body"
                    rows={4}
                    maxLength={5000}
                    value={body}
                    onChange={(event) => setBody(event.target.value)}
                    aria-invalid={errors.body ? true : undefined}
                    aria-describedby="em-composer-body-error"
                />
                <span className="em-error" id="em-composer-body-error" role={errors.body ? 'alert' : undefined}>
                    {errors.body}
                </span>
            </div>
            <div className="em-field">
                <label htmlFor="em-composer-files">Attach files (optional, up to 5)</label>
                <input
                    id="em-composer-files"
                    ref={fileInput}
                    type="file"
                    multiple
                    accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png"
                    onChange={(event) => setFiles(Array.from(event.target.files ?? []).slice(0, 5))}
                />
                <span className="em-error" role={errors.files || errors['files.0'] ? 'alert' : undefined}>
                    {errors.files ?? errors['files.0']}
                </span>
            </div>
            {unavailable && <p className="em-hint em-hint-warn">{unavailable}</p>}
            <div className="em-form-actions">
                <button type="submit" className="em-btn em-btn-primary" disabled={processing || body.trim() === '' || unavailable !== null}>
                    Post {thread.kinds.find((option) => option.value === kind)?.label.toLowerCase() ?? 'message'}
                </button>
            </div>
        </form>
    );
}
