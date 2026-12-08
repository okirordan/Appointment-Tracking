import HeroIllustration from '@/components/ats/hero-illustrations';
import { DASHBOARD_ILLUSTRATIONS, type DashboardKey } from '@/components/ats/page-hero';
import { Check, Image, Trash2 } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { router, useForm } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';

export interface DashboardImageSetting {
    key: DashboardKey;
    label: string;
    url: string | null;
}

/** One dashboard: a preview of its hero picture (or drawing), upload, replace and remove. */
function DashboardImageRow({ item }: { item: DashboardImageSetting }) {
    const confirm = useConfirm();
    const form = useForm<{ image: File | null }>({ image: null });
    const [previewUrl, setPreviewUrl] = useState<string | null>(null);
    const inputId = `dashboard-image-${item.key}`;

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

    const shown = previewUrl ?? item.url;

    const upload = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('admin.settings.dashboard-image.update', item.key), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const remove = async () => {
        const ok = await confirm({
            title: `Remove the ${item.label} picture?`,
            message: 'The hero goes back to its built-in drawing. You can upload a picture again at any time.',
            confirmLabel: 'Remove picture',
            variant: 'danger',
        });
        if (ok) router.delete(route('admin.settings.dashboard-image.destroy', item.key), { preserveScroll: true });
    };

    return (
        <li className="dashboard-image-row">
            <div className="dashboard-image-preview" role="img" aria-label={`${item.label} hero: ${shown ? 'uploaded picture' : 'built-in drawing'}`}>
                {shown ? <img src={shown} alt="" /> : <HeroIllustration name={DASHBOARD_ILLUSTRATIONS[item.key]} />}
            </div>
            <form onSubmit={upload}>
                <strong>{item.label}</strong>
                <small>{previewUrl ? 'Preview of the new picture. Save to use it.' : item.url ? 'Uploaded picture' : 'Built-in drawing'}</small>
                <div className="dashboard-image-controls">
                    <label htmlFor={inputId} className="sr-only">
                        Choose a picture for {item.label}
                    </label>
                    <input
                        id={inputId}
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        onChange={(event) => form.setData('image', event.target.files?.[0] ?? null)}
                    />
                    <button type="submit" className="btn btn-primary" disabled={!form.data.image || form.processing}>
                        {form.processing ? <Image aria-hidden="true" /> : <Check aria-hidden="true" />}
                        {form.processing ? 'Uploading…' : item.url ? 'Replace' : 'Save'}
                    </button>
                    {item.url && (
                        <button type="button" className="btn" onClick={remove}>
                            <Trash2 aria-hidden="true" />
                            Remove
                        </button>
                    )}
                </div>
                {form.errors.image && <div className="field-error">{form.errors.image}</div>}
            </form>
        </li>
    );
}

/**
 * Settings → Dashboard pictures. Each dashboard hero shows a built-in
 * line-art drawing; an administrator can replace it with a picture of their
 * own, and remove it again to go back to the drawing.
 */
export default function DashboardImagesCard({ items }: { items: DashboardImageSetting[] }) {
    return (
        <section className="card dashboard-images-card" aria-labelledby="dashboard-images-title">
            <div className="card-hd">
                <h3 id="dashboard-images-title">Dashboard pictures</h3>
            </div>
            <p className="login-photo-help">
                Each dashboard opens with a heading and a small drawing on the right. Upload a picture to use instead; it fills the right side of the
                heading and fades into the background so the text stays readable. It is hidden on phones. A wide landscape picture works best. JPEG,
                PNG or WebP, at least 600 × 300 pixels, up to 5 MB.
            </p>
            <ul className="dashboard-images-list">
                {items.map((item) => (
                    <DashboardImageRow key={item.key} item={item} />
                ))}
            </ul>
        </section>
    );
}
