import Modal from '@/components/ats/modal';
import SpecimenPanel from '@/components/ememo/specimen-panel';
import { csrfHeaders } from '@/lib/csrf';
import type { SigningCodeSent, Specimen } from '@/types/ememo';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';

interface Props {
    office: string | null;
    reference?: string | null;
    error?: string;
    confirmError?: string;
    /** The originator's specimen signature, applied to the FROM line, and how their one-time code reaches them. */
    specimen?: Specimen;
    /** Page props to refresh after a signature is added from this dialog. */
    reload?: string[];
    signatureError?: string;
    /** Anything else that stopped the submission, so it is never silent. */
    problems?: string[];
    processing: boolean;
    onCancel: () => void;
    onSign: (credential: string) => void;
    /** The memo to sign. The compose form saves first; null when it could not be saved. */
    memoForCode: () => Promise<string | null>;
    /** The memo is not ready to submit, so no code was sent. Return true when the page shows the problems itself. */
    onNotReady?: (errors: Record<string, string>) => boolean;
}

/** FR-2.2: confirm the signature with a one-time code, emailed, texted or from an authenticator app. */
export default function SignDialog({
    office,
    error,
    confirmError,
    specimen,
    reload = [],
    signatureError,
    problems = [],
    processing,
    onCancel,
    onSign,
    memoForCode,
    onNotReady,
}: Props) {
    const [code, setCode] = useState('');
    const [confirmed, setConfirmed] = useState(false);
    const [touched, setTouched] = useState(false);
    const [sending, setSending] = useState(false);
    const [sent, setSent] = useState<SigningCodeSent | null>(null);
    const [sendError, setSendError] = useState<string | null>(null);
    const [wait, setWait] = useState(0);
    const input = useRef<HTMLInputElement>(null);

    const ways = specimen?.code ?? { destinations: [], app: false, shown: false, setup_url: '', contacts_url: '' };
    const [chosen, setChosen] = useState<string | null>(null);
    const to = ways.destinations.find((place) => place.id === chosen) ?? ways.destinations[0] ?? null;
    const canSend = to !== null || ways.shown;
    const noWay = !ways.app && !canSend;
    const blocked = specimen !== undefined && (Boolean(specimen.blocked) || (specimen.required && !specimen.on_file));
    const complete = /^\d{6}$/.test(code);

    useEffect(() => {
        if (wait <= 0) return;
        const timer = window.setTimeout(() => setWait((seconds) => seconds - 1), 1000);
        return () => window.clearTimeout(timer);
    }, [wait]);

    // The authenticator app or a contact is set up in another tab: notice it when the officer comes back.
    const reloadKey = reload.join(',');
    useEffect(() => {
        if (!noWay || reloadKey === '') return;
        const refresh = () => router.reload({ only: reloadKey.split(',') });
        window.addEventListener('focus', refresh);
        return () => window.removeEventListener('focus', refresh);
    }, [noWay, reloadKey]);

    const sendCode = async () => {
        setSending(true);
        setSendError(null);
        try {
            const uuid = await memoForCode();
            if (uuid === null) {
                setSendError('The memo could not be saved, so no code was sent. Please try again.');
                return;
            }
            const response = await fetch(route('ememo.signing-code', uuid), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({ to: to?.id ?? null }),
            });
            const data = await response.json().catch(() => ({}));
            if (response.ok) {
                setSent(data as SigningCodeSent);
                setWait((data as SigningCodeSent).resend_seconds);
                setCode('');
                input.current?.focus();
                return;
            }
            const errors = Object.fromEntries(
                Object.entries((data.errors ?? {}) as Record<string, string[]>).map(([key, messages]) => [key.split('.')[0], messages[0]]),
            );
            if (response.status === 422 && onNotReady?.(errors)) return;
            setSendError(
                response.status === 429
                    ? 'You have asked for too many codes. Wait a minute, then try again.'
                    : Object.values(errors).join(' ') || 'The code could not be sent. Please try again.',
            );
        } catch {
            setSendError('A network error occurred and no code was sent. Please try again.');
        } finally {
            setSending(false);
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setTouched(true);
        if (!complete || !confirmed || blocked || noWay) return;
        onSign(code);
    };

    const send = to?.channel === 'phone' ? 'Text me a code' : 'Email me a code';
    const sendLabel = sent ? 'Send a new code' : to ? (ways.app ? `${send} instead` : send) : 'Get a code';
    const codeError = error ?? (touched && !complete ? 'Enter the 6-digit code.' : '');

    return (
        <Modal
            title="Sign and submit"
            description="Your specimen signature goes on the FROM line with today’s date. Confirm it is you with a one-time code."
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button type="submit" form="ememo-sign-form" className="em-btn em-btn-primary" disabled={processing || blocked || noWay}>
                        {processing ? 'Submitting…' : 'Sign & submit'}
                    </button>
                </>
            }
        >
            <form id="ememo-sign-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                {problems.length > 0 && (
                    <div className="em-note em-note-bad" role="alert">
                        {problems.length === 1 ? (
                            problems[0]
                        ) : (
                            <ul>
                                {problems.map((problem) => (
                                    <li key={problem}>{problem}</li>
                                ))}
                            </ul>
                        )}
                    </div>
                )}
                {specimen && (
                    <SpecimenPanel
                        specimen={specimen}
                        error={signatureError}
                        reload={reload}
                        note="This signature is placed on the FROM line with today’s date and time."
                    />
                )}
                {noWay ? (
                    !specimen?.blocked && (
                        <div className="em-note em-note-warn">
                            There is no way to send you a code yet.{' '}
                            <a href={ways.setup_url} target="_blank" rel="noreferrer">
                                Set up an authenticator app
                            </a>
                            {' or '}
                            <a href={ways.contacts_url} target="_blank" rel="noreferrer">
                                add your contact details
                            </a>
                            . Your memo stays in Drafts.
                        </div>
                    )
                ) : (
                    <div className="em-field">
                        {ways.destinations.length > 1 && (
                            <>
                                <label htmlFor="ememo-code-to">Send the code to</label>
                                <select id="ememo-code-to" value={to?.id} onChange={(event) => setChosen(event.target.value)}>
                                    {ways.destinations.map((place) => (
                                        <option key={place.id} value={place.id}>
                                            {place.label}
                                        </option>
                                    ))}
                                </select>
                            </>
                        )}
                        <label htmlFor="ememo-credential">One-time code</label>
                        <div className="em-code-row">
                            <input
                                ref={input}
                                id="ememo-credential"
                                type="text"
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                maxLength={6}
                                value={code}
                                autoFocus
                                aria-invalid={codeError ? true : undefined}
                                aria-describedby="ememo-credential-hint ememo-credential-error"
                                onChange={(event) => setCode(event.target.value.replace(/\D/g, '').slice(0, 6))}
                            />
                            {canSend && (
                                <button type="button" className="em-btn" onClick={() => void sendCode()} disabled={sending || wait > 0 || blocked}>
                                    {sending ? 'Sending…' : wait > 0 ? `Send a new code in ${wait}s` : sendLabel}
                                </button>
                            )}
                        </div>
                        <span className="em-hint" id="ememo-credential-hint" aria-live="polite">
                            {sent
                                ? `${sent.sent_to ? `Code sent to ${sent.sent_to}.` : 'Code ready.'} It works once and expires in ${sent.minutes} minutes.`
                                : ways.app
                                  ? 'Enter the 6-digit code from your authenticator app.'
                                  : to
                                    ? `We will ${to.channel === 'phone' ? 'text' : 'email'} a 6-digit code to ${to.label}.`
                                    : 'Get a 6-digit code, then enter it here.'}
                        </span>
                        {ways.contacts_url && (
                            <a className="em-hint" href={ways.contacts_url} target="_blank" rel="noreferrer">
                                Change where codes are sent
                            </a>
                        )}
                        {sent?.code && (
                            <div className="em-note em-note-warn em-dev-code">
                                <span>
                                    Test environment only. Your code is <strong>{sent.code}</strong>
                                </span>
                                <button type="button" className="em-btn" onClick={() => setCode(sent.code ?? '')}>
                                    Use this code
                                </button>
                            </div>
                        )}
                        {sendError && (
                            <span className="em-error" role="alert">
                                {sendError}
                            </span>
                        )}
                        <span className="em-error" id="ememo-credential-error" role={error ? 'alert' : undefined}>
                            {codeError}
                        </span>
                    </div>
                )}
                <label className="em-switch">
                    <input type="checkbox" role="switch" checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)} />
                    <span>{office ? `I confirm I am authorised to sign for ${office}.` : 'I confirm this memo is from me and I am signing it.'}</span>
                </label>
                {(confirmError || (touched && !confirmed)) && (
                    <span className="em-error" role="alert">
                        {confirmError ?? 'Turn on the confirmation to sign.'}
                    </span>
                )}
            </form>
        </Modal>
    );
}
