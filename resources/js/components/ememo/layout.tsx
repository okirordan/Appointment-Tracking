import AppShell from '@/components/ats/app-shell';
import { Plus } from '@/components/icons';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import type { BasicActivePage } from '@/pages/mail/basic-site-header';
import type { RailFolder } from '@/types/ememo';
import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import './ememo.css';

interface Rail {
    folders: RailFolder[];
    canCompose: boolean;
}

/**
 * Frame for every e-Memo page. Basic mode keeps the Basic header (with the
 * e-Memo menu highlighted); Full mode uses the sidebar shell. The folder
 * rail comes from shared page data while the module is switched on.
 */
export default function EMemoLayout({
    title,
    active,
    folder,
    children,
}: {
    title: string;
    active?: BasicActivePage;
    folder?: string;
    children: ReactNode;
}) {
    const page = usePage();
    const basic = page.props.mailMode === 'basic';
    const rail = (page.props.ememoRail as Rail | null | undefined) ?? null;
    const content = (
        <div className={`ememo${rail ? 'em-with-rail' : ''}`}>
            {rail && <FolderRail rail={rail} current={folder} />}
            <div className="em-main">{children}</div>
        </div>
    );

    if (basic) {
        return (
            <BasicSettingsShell title={`${title} · e-Memo`} active={active}>
                <div className="workspace-basic">{content}</div>
            </BasicSettingsShell>
        );
    }

    return <AppShell title={`${title} · e-Memo`}>{content}</AppShell>;
}

function FolderRail({ rail, current }: { rail: Rail; current?: string }) {
    const primary = rail.folders.filter((item) => item.primary);
    const more = rail.folders.filter((item) => !item.primary);
    const item = (folder: RailFolder) => (
        <li key={folder.key}>
            <Link href={folder.url} aria-current={folder.key === current ? 'page' : undefined}>
                <span>{folder.label}</span>
                {folder.count !== null && folder.count > 0 && (
                    <span className="em-count">
                        {folder.count}
                        <span className="em-sr">{folder.key === 'inbox' ? ' unread' : ' memos'}</span>
                    </span>
                )}
            </Link>
        </li>
    );

    return (
        <nav className="em-rail" aria-label="Memo folders">
            {rail.canCompose && (
                <Link className="em-btn em-btn-primary em-rail-compose" href={route('ememo.create')}>
                    <Plus aria-hidden="true" /> New memo
                </Link>
            )}
            <Link className="em-rail-home" href={route('ememo.dashboard')} aria-current={current === 'dashboard' ? 'page' : undefined}>
                Dashboard
            </Link>
            <ul>{primary.map(item)}</ul>
            <details open={more.some((folder) => folder.key === current)}>
                <summary>More folders</summary>
                <ul>{more.map(item)}</ul>
            </details>
        </nav>
    );
}
