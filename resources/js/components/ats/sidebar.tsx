import AppIcon from '@/components/ats/app-icon';
import InterfaceSwitcher from '@/components/ats/interface-switcher';
import { LogOut } from '@/components/icons';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';

interface SidebarProps {
    open: boolean;
    collapsed: boolean;
    onClose: () => void;
}

export default function Sidebar({ open, collapsed, onClose }: SidebarProps) {
    const { auth, nav, branding } = usePage<SharedData>().props;
    const user = auth.user!;

    return (
        <>
            {open && <div className="sidebar-backdrop" onClick={onClose} aria-hidden="true" />}
            <aside className={open ? 'sidebar open' : 'sidebar'}>
                <div className="brand">
                    <img src="/images/moes-crest.jpg" alt="MoES crest" />
                    <div className="brand-copy">
                        <div className="brand-t">{branding?.ministry_full_name ?? 'Ministry of Education and Sports'}</div>
                        <div className="brand-s">{branding?.system_title ?? 'Assignment Tracking System'}</div>
                    </div>
                </div>
                <nav className="nav" aria-label="Main navigation">
                    {nav.map((item) => {
                        const NavLink = item.key === 'pulse' ? 'a' : Link;

                        return (
                            <NavLink
                                key={item.key}
                                href={item.href}
                                {...(item.key === 'mail' || item.key === 'search' ? { prefetch: 'hover' as const, cacheFor: '5s' } : {})}
                                className={item.active ? 'nav-item active' : 'nav-item'}
                                onClick={onClose}
                                aria-current={item.active ? 'page' : undefined}
                                // Collapsed to a rail the label is hidden, so the
                                // native tooltip is the only way to read it.
                                title={collapsed ? item.label : undefined}
                            >
                                <span className="nav-icon">
                                    <AppIcon name={item.icon} />
                                </span>
                                <span className="nav-label">{item.label}</span>
                            </NavLink>
                        );
                    })}
                </nav>
                <div className="sidebar-foot">
                    {/* Officer / Sys Admin switch, for people who hold both interfaces. */}
                    <InterfaceSwitcher className="sidebar-interface-switcher" short onSwitch={onClose} />
                    <div className="who sidebar-profile-avatar" role="img" aria-label={`${user.full_name} profile`} title={user.full_name}>
                        <div className="avatar" aria-hidden="true">
                            {user.initials}
                        </div>
                    </div>
                    <button
                        type="button"
                        className="logout-btn"
                        onClick={() => router.post(route('logout'))}
                        title={collapsed ? 'Sign out' : undefined}
                    >
                        <LogOut aria-hidden="true" />
                        <span className="nav-label">Sign out</span>
                    </button>
                </div>
            </aside>
        </>
    );
}
