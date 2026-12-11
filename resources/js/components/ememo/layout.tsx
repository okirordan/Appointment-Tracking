import AppShell from '@/components/ats/app-shell';
import {
    Archive,
    BarChart3,
    CalendarDays,
    ChevronRight,
    ClipboardList,
    Clock,
    Edit3,
    FileText,
    FolderOpen,
    Forward,
    Home,
    Inbox,
    Landmark,
    Megaphone,
    Pencil,
    Plus,
    RefreshCw,
    Send,
    Settings,
    ShieldCheck,
    Tags,
    type IconComponent,
} from '@/components/icons';
import { cn } from '@/lib/utils';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import type { BasicActivePage } from '@/pages/mail/basic-site-header';
import type { RailFolder } from '@/types/ememo';
import { Link, usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import './ememo.css';

interface Rail {
    folders: RailFolder[];
    canCompose: boolean;
    work?: { key: string; label: string; url: string; count?: number }[];
    acting?: { office: string; until: string | null } | null;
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
    const viewOnly = Boolean(page.props.impersonation);
    const content = (
        <div className={rail ? 'ememo em-with-rail' : 'ememo'}>
            {rail && <FolderRail rail={rail} current={folder} viewOnly={viewOnly} />}
            <div className="em-main">
                {viewOnly && (
                    <div className="em-note" role="status">
                        <strong>View only.</strong> You are using Login As, so New memo and all memo actions are switched off. They work as normal
                        when the officer signs in themselves.
                    </div>
                )}
                {children}
            </div>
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

const FOLDER_ICONS: Record<string, IconComponent> = {
    inbox: Inbox,
    pending: Clock,
    gateway: ShieldCheck,
    decision: Landmark,
    thru: Forward,
    sent: Send,
    drafts: Pencil,
    copied: FileText,
    minuted: ClipboardList,
    bu: CalendarDays,
    acting: RefreshCw,
    flagged: Tags,
    closed: Archive,
};

const WORK_ICONS: Record<string, IconComponent> = {
    registry: Archive,
    register: ClipboardList,
    circulars: Megaphone,
    delegation: RefreshCw,
    signature: Edit3,
    reports: BarChart3,
    admin: Settings,
};

/** The prototype's order for the main folders. */
const PRIMARY_ORDER = ['inbox', 'pending', 'gateway', 'decision', 'thru', 'sent', 'drafts'];

/** Counts show on the urgent folders and on Drafts, as in the prototype. */
const COUNT_SHOWN = ['inbox', 'pending', 'gateway', 'decision', 'drafts'];

function FolderRail({ rail, current, viewOnly }: { rail: Rail; current?: string; viewOnly: boolean }) {
    const order = (folder: RailFolder) => {
        const index = PRIMARY_ORDER.indexOf(folder.key);
        return index === -1 ? PRIMARY_ORDER.length : index;
    };
    const primary = rail.folders.filter((item) => item.primary).sort((a, b) => order(a) - order(b));
    const more = rail.folders.filter((item) => !item.primary);
    const [showMore, setShowMore] = useState(true);

    const item = (folder: RailFolder) => {
        const Icon = FOLDER_ICONS[folder.key] ?? FolderOpen;
        const count = COUNT_SHOWN.includes(folder.key) && folder.count !== null && folder.count > 0 ? folder.count : null;

        return (
            <li key={folder.key}>
                <Link href={folder.url} aria-current={folder.key === current ? 'page' : undefined}>
                    <Icon className="em-rail-icon" aria-hidden="true" />
                    <span className="em-rail-label">{folder.label}</span>
                    {count !== null && (
                        <span className={cn('em-rail-count', folder.overdue && 'em-rail-count-bad')}>
                            {count}
                            <span className="em-sr">
                                {folder.key === 'inbox' ? ' unread' : ' memos'}
                                {folder.overdue ? ', some overdue' : ''}
                            </span>
                        </span>
                    )}
                </Link>
            </li>
        );
    };

    return (
        <nav className="em-rail" aria-label="e-Memo">
            {rail.canCompose ? (
                <Link className="em-rail-compose" href={route('ememo.create')}>
                    <Plus aria-hidden="true" /> New memo
                </Link>
            ) : (
                viewOnly && (
                    // Still shown during Login As, so it does not look as if it was removed.
                    <button type="button" className="em-rail-compose" disabled title="Not available during Login As">
                        <Plus aria-hidden="true" /> New memo
                    </button>
                )
            )}
            <ul>
                <li>
                    <Link href={route('ememo.dashboard')} aria-current={current === 'dashboard' ? 'page' : undefined}>
                        <Home className="em-rail-icon" aria-hidden="true" />
                        <span className="em-rail-label">Home</span>
                    </Link>
                </li>
            </ul>
            <div className="em-rail-section" id="em-rail-memos">
                Memos
            </div>
            <ul aria-labelledby="em-rail-memos">
                {primary.map(item)}
                {more.length > 0 && (
                    <li>
                        <button type="button" className="em-rail-more" aria-expanded={showMore} onClick={() => setShowMore((open) => !open)}>
                            <ChevronRight className="em-rail-chevron" aria-hidden="true" />
                            {showMore ? 'Fewer folders' : 'More folders'}
                        </button>
                    </li>
                )}
                {showMore && more.map(item)}
            </ul>
            {rail.work && rail.work.length > 0 && (
                <>
                    <div className="em-rail-section" id="em-rail-work">
                        Work
                    </div>
                    <ul aria-labelledby="em-rail-work">
                        {rail.work.map((link) => {
                            const Icon = WORK_ICONS[link.key] ?? FolderOpen;
                            return (
                                <li key={link.key}>
                                    <Link href={link.url} aria-current={link.key === current ? 'page' : undefined}>
                                        <Icon className="em-rail-icon" aria-hidden="true" />
                                        <span className="em-rail-label">{link.label}</span>
                                        {link.count !== undefined && link.count > 0 && (
                                            <span className="em-rail-count em-rail-count-bad">
                                                {link.count}
                                                <span className="em-sr"> unfiled memos</span>
                                            </span>
                                        )}
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </>
            )}
            {rail.acting && (
                <p className="em-rail-acting">
                    <RefreshCw aria-hidden="true" />
                    <span>
                        Acting {rail.acting.office}
                        {rail.acting.until && (
                            <>
                                {' '}
                                until <strong>{rail.acting.until}</strong>
                            </>
                        )}
                    </span>
                </p>
            )}
        </nav>
    );
}
