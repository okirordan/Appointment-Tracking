import FormErrorSummary from '@/components/ats/form-error-summary';
import { Check, Image, Trash2 } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import type { SharedData } from '@/types';
import { router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';

/**
 * Settings → Login page photo. The preview is a small copy of the sign-in
 * panel: the photo sits behind the ministry crest and text with the same
 * overlay, so administrators can judge legibility before saving.
 */
export default function LoginPhotoCard({ currentUrl }: { currentUrl: string | null }) {
    const { branding } = usePage<SharedData>().props;
    const confirm = useConfirm();
    const form = useForm<{ photo: File | null }>({ photo: null });
    const [previewUrl, setPreviewUrl] = useState<string | null>(null);

    // Preview the chosen file before it is uploaded.
    useEffect(() => {
        if (!form.data.photo) {
            setPreviewUrl(null);
            return;
        }
        const url = URL.createObjectURL(form.data.photo);
        setPreviewUrl(url);
        return () => URL.revokeObjectURL(url);
    }, [form.data.photo]);

    const shown = previewUrl ?? currentUrl;

    const upload = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('admin.settings.login-photo.update'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const remove = async () => {
        const ok = await confirm({
            title: 'Remove the login photo?',
            message: 'The sign-in page goes back to the plain ministry panel. You can upload a photo again at any time.',
            confirmLabel: 'Remove photo',
            variant: 'danger',
        });
        if (ok) router.delete(route('admin.settings.login-photo.destroy'), { preserveScroll: true });
    };

    return (
        <form className="card login-photo-card" onSubmit={upload}>
            <div className="card-hd">
                <h3>Login page photo</h3>
            </div>
            <p className="login-photo-help">
                Shown beside the sign-in form, behind the ministry crest and title. It is cropped to fill the panel and darkened so the text stays
                readable. JPEG, PNG or WebP, at least 800 × 600 pixels, up to 5 MB.
            </p>
            <FormErrorSummary errors={form.errors} />

            <div
                className={shown ? 'login-hero login-photo-preview has-photo' : 'login-hero login-photo-preview'}
                aria-label="Preview of the sign-in panel"
                role="img"
            >
                {shown && <img className="login-hero-photo" src={shown} alt="" />}
                <img className="login-hero-crest" src="/images/moes-crest.jpg" alt="" />
                <strong>{branding?.system_title ?? 'Assignment Tracking System'}</strong>
                <span>{branding?.ministry_full_name ?? 'Ministry of Education and Sports'}</span>
            </div>
            {previewUrl && <p className="login-photo-status">Preview of the new photo. Save to use it on the sign-in page.</p>}

            <div className="field">
                <label htmlFor="login-photo-file">Choose a photo</label>
                <input
                    id="login-photo-file"
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    onChange={(event) => form.setData('photo', event.target.files?.[0] ?? null)}
                />
                {form.errors.photo && <div className="field-error">{form.errors.photo}</div>}
            </div>
            <div className="login-photo-actions">
                <button type="submit" className="btn btn-primary" disabled={!form.data.photo || form.processing}>
                    {form.processing ? <Image aria-hidden="true" /> : <Check aria-hidden="true" />}
                    {form.processing ? 'Uploading…' : currentUrl ? 'Replace photo' : 'Save photo'}
                </button>
                {currentUrl && (
                    <button type="button" className="btn" onClick={remove}>
                        <Trash2 aria-hidden="true" />
                        Remove photo
                    </button>
                )}
            </div>
        </form>
    );
}
