import Modal from '@/components/ats/modal';
import SpecimenPanel from '@/components/ememo/specimen-panel';
import type { Specimen } from '@/types/ememo';
import { useState, type FormEvent } from 'react';

interface Props {
    office: string | null;
    reference?: string | null;
    error?: string;
    confirmError?: string;
    /** The originator's specimen signature, applied to the FROM line. */
    specimen?: Specimen;
    /** Page props to refresh after a signature is added from this dialog. */
    reload?: string[];
    signatureError?: string;
    /** Anything else that stopped the submission, so it is never silent. */
    problems?: string[];
    processing: boolean;
    onCancel: () => void;
    onSign: (credential: string) => void;
}

/** FR-2.2: confirm the signature by re-entering the password or an authenticator code. */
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
}: Props) {
    const [credential, setCredential] = useState('');
    const [confirmed, setConfirmed] = useState(false);
    const [touched, setTouched] = useState(false);
    const blocked = specimen !== undefined && (Boolean(specimen.blocked) || (specimen.required && !specimen.on_file));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setTouched(true);
        if (credential === '' || !confirmed || blocked) return;
        onSign(credential);
    };

    return (
        <Modal
            title="Sign and submit"
            description="Your specimen signature goes on the FROM line with today’s date. Re-enter your password or the code from your authenticator app."
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button type="submit" form="ememo-sign-form" className="em-btn em-btn-primary" disabled={processing || blocked}>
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
                <div className="em-field">
                    <label htmlFor="ememo-credential">Password or authenticator code</label>
                    <input
                        id="ememo-credential"
                        type="password"
                        autoComplete="current-password"
                        value={credential}
                        autoFocus
                        aria-invalid={error || (touched && credential === '') ? true : undefined}
                        aria-describedby="ememo-credential-hint ememo-credential-error"
                        onChange={(event) => setCredential(event.target.value)}
                    />
                    <span className="em-hint" id="ememo-credential-hint">
                        Enter your own password, or the 6-digit code from your authenticator app.
                    </span>
                    <span className="em-error" id="ememo-credential-error" role={error ? 'alert' : undefined}>
                        {error ?? (touched && credential === '' ? 'Enter your password or code.' : '')}
                    </span>
                </div>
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
