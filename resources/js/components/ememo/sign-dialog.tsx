import Modal from '@/components/ats/modal';
import { useState, type FormEvent } from 'react';

interface Props {
    office: string | null;
    reference?: string | null;
    error?: string;
    confirmError?: string;
    processing: boolean;
    onCancel: () => void;
    onSign: (credential: string) => void;
}

/** FR-2.2: confirm the signature by re-entering the password or an authenticator code. */
export default function SignDialog({ office, error, confirmError, processing, onCancel, onSign }: Props) {
    const [credential, setCredential] = useState('');
    const [confirmed, setConfirmed] = useState(false);
    const [touched, setTouched] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setTouched(true);
        if (credential === '' || !confirmed) return;
        onSign(credential);
    };

    return (
        <Modal
            title="Confirm signature"
            description="Your stored signature will be applied to this memo. Re-enter your password or the code from your authenticator app."
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Cancel
                    </button>
                    <button type="submit" form="ememo-sign-form" className="em-btn em-btn-primary" disabled={processing}>
                        {processing ? 'Signing…' : 'Sign & dispatch'}
                    </button>
                </>
            }
        >
            <form id="ememo-sign-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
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
                    <span>I confirm I am authorised to sign for {office ?? 'this office'}.</span>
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
