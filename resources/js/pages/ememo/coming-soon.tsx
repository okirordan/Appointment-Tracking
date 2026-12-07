import { Clock } from '@/components/icons';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import { useMailUrl } from '@/pages/mail/mode';
import { Link } from '@inertiajs/react';

interface Props {
    page: 'create' | 'dashboard' | 'inbox';
    title: string;
    description: string;
    /** Memo search term from the home page, until memo search exists. */
    query?: string | null;
}

/** eMemo placeholder shown in the Basic-mode layout until the module ships. */
export default function EMemoComingSoon({ page, title, description, query }: Props) {
    const url = useMailUrl();
    return (
        <BasicSettingsShell title={`${title} · eMemo`} active={page === 'inbox' ? undefined : `ememo-${page}`}>
            <div className="head">
                <div>
                    <h1>{title}</h1>
                    <p className="sub">eMemo</p>
                </div>
            </div>
            <section className="card ememo-coming-soon" aria-labelledby="ememo-coming-soon-heading">
                <div className="empty">
                    <Clock aria-hidden="true" className="ememo-coming-soon-icon" />
                    <strong id="ememo-coming-soon-heading">Coming soon</strong>
                    <p>{description}</p>
                    {query && (
                        <p className="ememo-search-note" role="status">
                            Memo search will be available here when eMemo launches. No memos were searched for “{query}”.
                        </p>
                    )}
                    <p>
                        <Link className="btn g" href={url('/home?type=all', { view: null, section: null, page: null, q: null })}>
                            Back to Home
                        </Link>
                    </p>
                </div>
            </section>
        </BasicSettingsShell>
    );
}
