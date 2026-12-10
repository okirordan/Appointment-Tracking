import EMemoLayout from '@/components/ememo/layout';
import { UploadCloud } from '@/components/icons';
import { router, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

interface Props {
    signature: { image_url: string; uploaded_at: string | null } | null;
    name: string;
    /** Why a signature cannot be uploaded from this session. */
    blocked?: string | null;
    back: string | null;
}

/**
 * My signature: the officer's specimen signature, uploaded once. It is added
 * automatically to the FROM line of memos they submit and to every minute
 * they write as a memo passes through them.
 */
export default function Signature({ signature, name, blocked, back }: Props) {
    const page = usePage();
    const errors = page.props.errors as Record<string, string>;
    const [file, setFile] = useState<File | null>(null);
    const [preview, setPreview] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);
    const [touched, setTouched] = useState(false);

    const choose = (chosen: File | null) => {
        setFile(chosen);
        setPreview(chosen ? URL.createObjectURL(chosen) : null);
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setTouched(true);
        if (!file) return;
        setProcessing(true);
        router.post(route('ememo.my-signature.store'), { file, back }, { forceFormData: true, onFinish: () => setProcessing(false) });
    };

    const error = errors.file ?? (touched && !file ? 'Choose an image of your signature.' : '');

    return (
        <EMemoLayout title="My signature" folder="signature">
            <div className="em-page-head">
                <div>
                    <h1>My signature</h1>
                    <p className="em-sub">
                        Your specimen signature is added automatically when you submit a memo and to each minute you write as a memo passes through
                        you.
                    </p>
                </div>
            </div>

            {/* The layout already says why during Login As. */}
            {blocked && !page.props.impersonation && (
                <div className="em-note em-note-bad" role="status">
                    {blocked}
                </div>
            )}

            <div className="em-card em-specimen">
                <div>
                    <h3>On file for {name}</h3>
                    <div className="em-specimen-box">
                        {preview ? (
                            <img src={preview} alt="New signature, not yet saved" />
                        ) : signature ? (
                            <img src={signature.image_url} alt={`Specimen signature of ${name}`} />
                        ) : (
                            <span className="em-muted">No signature on file yet. Upload one before you act on a memo.</span>
                        )}
                    </div>
                    {signature?.uploaded_at && !preview && <p className="em-hint">Uploaded {signature.uploaded_at}.</p>}
                </div>

                <form className="em-dialog-form" onSubmit={submit} noValidate>
                    <div className="em-field">
                        <label htmlFor="em-specimen-file">{signature ? 'Replace my signature' : 'Upload my signature'}</label>
                        <input
                            id="em-specimen-file"
                            type="file"
                            accept="image/png,image/jpeg"
                            disabled={Boolean(blocked)}
                            aria-describedby="em-specimen-hint em-specimen-error"
                            aria-invalid={error ? true : undefined}
                            onChange={(event) => choose(event.target.files?.[0] ?? null)}
                        />
                        <span className="em-hint" id="em-specimen-hint">
                            Sign in dark ink on plain white paper, then scan or photograph it and crop closely. PNG or JPG, up to 1 MB. A replacement
                            applies from now on; minutes you have already signed keep the signature they were signed with.
                        </span>
                        <span className="em-error" id="em-specimen-error" role={error ? 'alert' : undefined}>
                            {error}
                        </span>
                    </div>
                    <div className="em-actions">
                        <button type="submit" className="em-btn em-btn-primary" disabled={processing || Boolean(blocked)}>
                            <UploadCloud aria-hidden="true" /> Save signature
                        </button>
                        {back && (
                            <a className="em-btn" href={back}>
                                Back to the memo
                            </a>
                        )}
                    </div>
                </form>
            </div>
        </EMemoLayout>
    );
}
