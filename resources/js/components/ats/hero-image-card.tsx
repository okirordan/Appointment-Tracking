import FormErrorSummary from '@/components/ats/form-error-summary';
import HeroPhoto from '@/components/ats/hero-photo';
import { Check, Image, Trash2 } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { router, useForm } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';

/**
 * Settings → Home page image. The preview is a small copy of the home hero:
 * the image sits behind the greeting with the same overlay, so administrators
 * can judge legibility before saving.
 */
export default function HeroImageCard({ currentUrl }: { currentUrl: string | null }) {
    const confirm = useConfirm();
    const form = useForm<{ image: File | null }>({ image: null });
    const [previewUrl, setPreviewUrl] = useState<string | null>(null);

    // Preview the chosen file before it is uploaded.
    useEffect(() => {
        if (!form.data.image) {
            setPreviewUrl(null);
            return;
        }
        const url = URL.createObjectURL(form.data.image);
        setPreviewUrl(url);
        return () => URL.revokeObjectURL(url);
    }, [form.data.image]);

    const shown = previewUrl ?? currentUrl;

    const upload = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('admin.settings.hero-image.update'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const remove = async () => {
        const ok = await confirm({
            title: 'Remove the home page image?',
            message: 'The home page goes back to the plain hero. You can upload an image again at any time.',
            confirmLabel: 'Remove image',
            variant: 'danger',
        });
        if (ok) router.delete(route('admin.settings.hero-image.destroy'), { preserveScroll: true });
    };

    return (
        <form className="card hero-image-card" onSubmit={upload}>
            <div className="card-hd">
                <h3>Home page image</h3>
            </div>
            <p className="login-photo-help">
                Shown behind the greeting at the top of the home page, in both the Full and Basic layouts. It is cropped around the centre to fill the
                banner and darkened in the ministry colours so the text stays readable. A wide landscape picture works best. JPEG, PNG or WebP, at
                least 1200 × 400 pixels, up to 5 MB.
            </p>
            <FormErrorSummary errors={form.errors} />

            <div
                className={shown ? 'hero-image-preview has-hero-image' : 'hero-image-preview'}
                aria-label="Preview of the home page banner"
                role="img"
            >
                {shown && <HeroPhoto url={shown} />}
                <strong>Good morning.</strong>
                <span>You&rsquo;re all caught up.</span>
            </div>
            {previewUrl && <p className="login-photo-status">Preview of the new image. Save to use it on the home page.</p>}

            <div className="field">
                <label htmlFor="hero-image-file">Choose an image</label>
                <input
                    id="hero-image-file"
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    onChange={(event) => form.setData('image', event.target.files?.[0] ?? null)}
                />
                {form.errors.image && <div className="field-error">{form.errors.image}</div>}
            </div>
            <div className="login-photo-actions">
                <button type="submit" className="btn btn-primary" disabled={!form.data.image || form.processing}>
                    {form.processing ? <Image aria-hidden="true" /> : <Check aria-hidden="true" />}
                    {form.processing ? 'Uploading…' : currentUrl ? 'Replace image' : 'Save image'}
                </button>
                {currentUrl && (
                    <button type="button" className="btn" onClick={remove}>
                        <Trash2 aria-hidden="true" />
                        Remove image
                    </button>
                )}
            </div>
        </form>
    );
}
