import { UploadCloud } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { Specimen } from '@/types/ememo';
import { router } from '@inertiajs/react';
import { useEffect, useId, useState, type ChangeEvent } from 'react';

/**
 * The officer's specimen signature inside a sign or act dialog. With one on
 * file it shows what will be applied; without one the officer can add it
 * right here, so a missing signature never leaves them stuck on the page.
 */
export default function SpecimenPanel({
    specimen,
    note,
    error,
    reload,
}: {
    specimen: Specimen;
    /** What happens to the signature, e.g. "added to this minute". */
    note: string;
    error?: string;
    /** Page props to refresh once the signature is saved. */
    reload: string[];
}) {
    const id = useId();
    const [file, setFile] = useState<File | null>(null);
    const [preview, setPreview] = useState<string | null>(null);
    const [uploadError, setUploadError] = useState<string | null>(null);
    const [uploading, setUploading] = useState(false);

    useEffect(() => {
        if (!file) {
            setPreview(null);
            return;
        }
        const url = URL.createObjectURL(file);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [file]);

    if (specimen.blocked) {
        return (
            <div className="em-note em-note-bad" role="alert">
                {specimen.blocked}
            </div>
        );
    }

    if (specimen.on_file && specimen.image_url) {
        return (
            <>
                <div className="em-sign-preview">
                    <img src={specimen.image_url} alt="Your specimen signature" />
                    <span>{note}</span>
                </div>
                {error && (
                    <span className="em-error" role="alert">
                        {error}
                    </span>
                )}
            </>
        );
    }

    const choose = (event: ChangeEvent<HTMLInputElement>) => {
        setUploadError(null);
        setFile(event.target.files?.[0] ?? null);
    };
    const save = () => {
        if (!file) {
            setUploadError('Choose an image of your signature.');
            return;
        }
        setUploading(true);
        router.post(
            specimen.store_url,
            { file, back: window.location.pathname },
            {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                only: [...reload, 'flash'],
                onError: (errors) => setUploadError(errors.file ?? 'The signature could not be saved. Please try again.'),
                onSuccess: () => setFile(null),
                onFinish: () => setUploading(false),
            },
        );
    };

    return (
        <div className={cn('em-specimen-add', (error || specimen.required) && 'is-needed')} role={error ? 'alert' : undefined}>
            <p className="em-specimen-add-lead">
                <strong>{error ?? 'You have no specimen signature on file.'}</strong>{' '}
                {specimen.required
                    ? 'Add it once here; it is then applied automatically.'
                    : 'You can add one here; it is then applied automatically.'}
            </p>
            <div className="em-specimen-add-row">
                <label className="em-specimen-drop" htmlFor={`${id}-file`}>
                    {preview ? <img src={preview} alt="Signature to upload" /> : <UploadCloud aria-hidden="true" />}
                    <span>{file ? file.name : 'Choose a PNG or JPG of your signature'}</span>
                </label>
                <input id={`${id}-file`} className="em-sr" type="file" accept="image/png,image/jpeg" onChange={choose} />
                <button type="button" className="em-btn em-btn-primary" onClick={save} disabled={uploading || !file}>
                    {uploading ? 'Saving…' : 'Save signature'}
                </button>
            </div>
            <span className="em-hint">
                Sign in dark ink on plain white paper, then photograph or scan it and crop closely. Up to 1 MB.{' '}
                <a className="em-link" href={specimen.upload_url}>
                    Open My signature
                </a>
            </span>
            {uploadError && (
                <span className="em-error" role="alert">
                    {uploadError}
                </span>
            )}
        </div>
    );
}
