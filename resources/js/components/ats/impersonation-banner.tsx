import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';

/**
 * Session banners shown in every shell: Super Admin impersonation, and a
 * delegate acting for a principal ("Acting for: PS – Name").
 */
export default function ImpersonationBanner() {
    const { impersonation, acting, actingPrincipals = [] } = usePage<SharedData>().props;

    if (impersonation) {
        return (
            <aside className="impersonation-banner" role="status">
                <span>
                    You are currently logged in as <strong>{impersonation.user_name}</strong>.
                </span>
                <button type="button" className="btn btn-ghost" onClick={() => router.post(route('impersonation.stop'))}>
                    Return to Super Admin
                </button>
            </aside>
        );
    }

    if (!acting) return null;

    const others = actingPrincipals.filter((principal) => principal.id !== acting.principal_id);

    return (
        <aside className="acting-banner" role="status" aria-label="Acting for another officer">
            <span>
                Acting for:{' '}
                <strong>
                    {acting.principal_title} – {acting.principal_name}
                </strong>
                <span className="acting-banner-self"> · Signed in as {acting.delegate_name}</span>
            </span>
            <span className="acting-banner-actions">
                {others.length > 0 && (
                    <label>
                        <span className="sr-only">Act for another officer</span>
                        <select
                            value=""
                            onChange={(event) => event.target.value && router.post(route('acting-for.start', Number(event.target.value)))}
                        >
                            <option value="">Switch to…</option>
                            {others.map((principal) => (
                                <option key={principal.id} value={principal.id}>
                                    {principal.title} – {principal.name}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
                <button type="button" className="btn btn-ghost" onClick={() => router.post(route('acting-for.stop'))}>
                    Return to my account
                </button>
            </span>
        </aside>
    );
}
