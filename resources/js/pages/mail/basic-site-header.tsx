import InterfaceSwitcher from '@/components/ats/interface-switcher';
import NotificationBell from '@/components/ats/notification-bell';
import AppIcon from '@/components/ats/app-icon';
import { Archive, BriefcaseBusiness, FileEdit, FileText, Home, Inbox, LayoutDashboard, Mail, Menu, Rows3, Send, Settings2, X } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import NavDropdown, { type NavDropdownItem } from './basic-nav-dropdown';
import BasicProfileMenu from './basic-profile-menu';
import { useMailUrl } from './mode';
import { allowModeSwitch, modeTarget, rememberModeSwitch, useModePreferences } from './mode-preferences-api';
import type { MailMode } from './navigation';

export type BasicActivePage = 'home' | 'incoming' | 'outgoing' | 'ememo-create' | 'ememo-dashboard' | 'officer-dashboard' | 'tasks' | 'correspondence';

type MenuId = 'mails' | 'mode' | 'ememo' | 'work';

function useMediaQuery(query: string): boolean {
    const [matches, setMatches] = useState(() => typeof window !== 'undefined' && window.matchMedia?.(query).matches === true);
    useEffect(() => {
        if (typeof window === 'undefined' || !window.matchMedia) return;
        const media = window.matchMedia(query);
        const update = () => setMatches(media.matches);
        update();
        media.addEventListener?.('change', update);
        return () => media.removeEventListener?.('change', update);
    }, [query]);
    return matches;
}

export default function BasicSiteHeader({ active }: { active?: BasicActivePage }) {
    const url = useMailUrl();
    const { url: current, props } = usePage<SharedData>();
    const preferences = useModePreferences();
    const mailMode = ((props.mailMode as MailMode | undefined) ?? 'basic') as MailMode;
    const [openMenu, setOpenMenu] = useState<MenuId | null>(null);
    const [mobileOpen, setMobileOpen] = useState(false);
    const compact = useMediaQuery('(max-width: 720px)');
    const pointer = useMediaQuery('(hover: hover) and (pointer: fine)');
    const hover = pointer && !compact;
    const root = useRef<HTMLElement>(null);
    const toggle = useRef<HTMLButtonElement>(null);
    const state = useRef({ openMenu, mobileOpen });
    state.current = { openMenu, mobileOpen };

    // Close menus on outside click/tap, on Esc, and after navigating.
    useEffect(() => {
        const outside = (event: PointerEvent) => {
            if (root.current && !root.current.contains(event.target as Node)) {
                setOpenMenu(null);
                setMobileOpen(false);
            }
        };
        const escape = (event: KeyboardEvent) => {
            if (event.key !== 'Escape') return;
            if (state.current.openMenu !== null) {
                setOpenMenu(null);
            } else if (state.current.mobileOpen) {
                setMobileOpen(false);
                toggle.current?.focus();
            }
        };
        document.addEventListener('pointerdown', outside);
        document.addEventListener('keydown', escape);
        const stop = router.on('navigate', () => {
            setOpenMenu(null);
            setMobileOpen(false);
        });
        return () => {
            document.removeEventListener('pointerdown', outside);
            document.removeEventListener('keydown', escape);
            stop();
        };
    }, []);

    useEffect(() => {
        if (!compact) setMobileOpen(false);
    }, [compact]);

    const clean = { view: null, section: null, page: null, q: null, status: null, recipient: null, date_from: null, date_to: null, category: null };
    const menuProps = (id: MenuId) => ({
        id: `basic-nav-${id}`,
        open: openMenu === id,
        hover,
        onOpenChange: (open: boolean) => setOpenMenu((menu) => (open ? id : menu === id ? null : menu)),
        onNavigate: () => setMobileOpen(false),
    });

    const mails: NavDropdownItem[] = [
        {
            key: 'incoming',
            label: 'Incoming Mail',
            icon: <Inbox aria-hidden="true" />,
            href: url(route('mail.incoming.index'), clean),
            current: active === 'incoming',
        },
        {
            key: 'outgoing',
            label: 'Outgoing Mail',
            icon: <Send aria-hidden="true" />,
            href: url(route('mail.outgoing.index'), clean),
            current: active === 'outgoing',
        },
        ...(props.nav ?? [])
            .filter((item) => item.key === 'filed')
            .map((item) => ({ key: item.key, label: item.label, icon: <Archive aria-hidden="true" />, href: item.href, current: item.active })),
    ];
    const modes: NavDropdownItem[] = (['basic', 'full'] as const).map((mode) => ({
        key: mode,
        label: mode === 'basic' ? 'Basic' : 'Full',
        hint: mode === 'basic' ? 'Default' : 'Legacy',
        icon: mode === 'basic' ? <Rows3 aria-hidden="true" /> : <LayoutDashboard aria-hidden="true" />,
        href: modeTarget(current, mode),
        checked: mailMode === mode,
        onClick: (event) => {
            if (!allowModeSwitch()) event.preventDefault();
            else if (mailMode !== mode) rememberModeSwitch(preferences?.user_id, mode);
        },
    }));
    // Every other destination the person's role offers (the links the Full
    // sidebar shows), so the Basic header reaches the whole interface. Home,
    // Mails and Filed already have their own entries above.
    const nav = props.nav ?? [];
    const work: NavDropdownItem[] = nav
        .filter((item) => !['search', 'mail', 'filed'].includes(item.key))
        .map((item) => ({
            key: item.key,
            label: item.label,
            icon: <AppIcon name={item.icon} />,
            href: item.href,
            current: item.active,
        }));
    const workLabel = props.auth?.user?.can_switch_work_mode && props.auth.user.work_mode === 'administration' ? 'Administration' : 'My Work';
    const ememo: NavDropdownItem[] = [
        {
            key: 'create',
            label: 'Create Memo',
            icon: <FileEdit aria-hidden="true" />,
            href: url(route('ememo.create'), clean),
            current: active === 'ememo-create',
        },
        {
            key: 'dashboard',
            label: 'Memo Dashboard',
            icon: <LayoutDashboard aria-hidden="true" />,
            href: url(route('ememo.dashboard'), clean),
            current: active === 'ememo-dashboard',
        },
    ];

    return (
        <header className="site-header" ref={root}>
            <div className="topbar">
                <Link className="ats-brand" href={url('/home?type=all', clean)}>
                    <img src="/images/moes-crest.jpg" alt="Uganda coat of arms" />
                    <span>
                        <strong>{props.branding?.ministry_full_name ?? 'Ministry of Education and Sports'}</strong>
                        <small>{props.branding?.system_title ?? 'Assignment Tracking System'}</small>
                    </span>
                </Link>
                <nav
                    id="basic-nav"
                    aria-label="Mail navigation"
                    className={cn('basic-nav', compact && 'is-compact', mobileOpen && 'is-open')}
                    hidden={compact && !mobileOpen}
                >
                    {/* Secondary, low-emphasis: sits at the far left beside the brand. */}
                    {Boolean(props.canSwitchMailMode) && (
                        <div className="basic-nav-secondary">
                            <NavDropdown {...menuProps('mode')} label="Mail Mode" icon={<Settings2 aria-hidden="true" />} subtle items={modes} />
                        </div>
                    )}
                    <div className="basic-nav-primary">
                        <Link
                            className="nav-item"
                            href={url('/home?type=all', clean)}
                            aria-current={active === 'home' ? 'page' : undefined}
                            onClick={() => setMobileOpen(false)}
                        >
                            <span className="basic-nav-icon">
                                <Home aria-hidden="true" />
                            </span>
                            Home
                        </Link>
                        {/* Incoming/Outgoing Mail is only offered to people with mail access. */}
                        {props.basicFeatures?.mail !== false && (
                            <NavDropdown
                                {...menuProps('mails')}
                                label="Mails"
                                icon={<Mail aria-hidden="true" />}
                                active={mails.some((item) => item.current)}
                                items={mails}
                            />
                        )}
                        {work.length > 0 && (
                            <NavDropdown
                                {...menuProps('work')}
                                label={workLabel}
                                icon={<BriefcaseBusiness aria-hidden="true" />}
                                active={work.some((item) => item.current)}
                                items={work}
                            />
                        )}
                        <NavDropdown
                            {...menuProps('ememo')}
                            label="eMemo"
                            icon={<FileText aria-hidden="true" />}
                            alignEnd
                            active={active?.startsWith('ememo-') === true}
                            items={ememo}
                        />
                    </div>
                </nav>
                <InterfaceSwitcher className="basic-interface-switcher" />
                <NotificationBell linkParams={{ mode: 'basic' }} />
                {/* Appearance (dark mode) lives in the profile dropdown. */}
                <BasicProfileMenu />
                <button
                    ref={toggle}
                    type="button"
                    className="icon-btn basic-nav-toggle"
                    aria-label={mobileOpen ? 'Close navigation menu' : 'Open navigation menu'}
                    aria-expanded={mobileOpen}
                    aria-controls="basic-nav"
                    onClick={() => {
                        setOpenMenu(null);
                        setMobileOpen((open) => !open);
                    }}
                >
                    {mobileOpen ? <X aria-hidden="true" /> : <Menu aria-hidden="true" />}
                </button>
            </div>
        </header>
    );
}
