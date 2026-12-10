import MailModeMenu from '@/components/ats/mail-mode-menu';
import NotificationBell from '@/components/ats/notification-bell';
import ThemeSelector from '@/components/ats/theme-selector';
import { BriefcaseBusiness, Edit3, LockKeyhole, LogOut, Mail, Menu, Search, Settings2, ShieldCheck } from '@/components/icons';
import type { InterfaceKey, SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

interface TopbarProps {
    onMenuClick: () => void;
    sidebarCollapsed?: boolean;
}

export default function Topbar({ onMenuClick, sidebarCollapsed = false }: TopbarProps) {
    const { auth, acting, actingPrincipals = [], ememoEnabled } = usePage<SharedData>().props;
    const user = auth.user!;

    const [q, setQ] = useState('');
    const [userMenuOpen, setUserMenuOpen] = useState(false);
    const rootRef = useRef<HTMLElement>(null);

    // Dropdowns are mutually exclusive and close on any outside interaction.
    useEffect(() => {
        const onOutside = (event: MouseEvent) => {
            if (rootRef.current && !rootRef.current.contains(event.target as Node)) {
                setUserMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', onOutside);
        return () => document.removeEventListener('mousedown', onOutside);
    }, []);

    const submitSearch = () => {
        if (q.trim().length >= 2) {
            router.get(route('home'), { q: q.trim() });
        }
    };

    const signOut = async () => {
        setUserMenuOpen(false);
        if ('serviceWorker' in navigator && 'PushManager' in window) {
            try {
                const registration = await navigator.serviceWorker.ready;
                const subscription = await registration.pushManager.getSubscription();
                if (subscription) {
                    await fetch(route('notifications.subscriptions.destroy'), {
                        method: 'DELETE',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({ endpoint: subscription.endpoint }),
                    });
                    await subscription.unsubscribe();
                }
            } catch {
                // Logout must still proceed; server-side access checks prevent
                // a revoked account from receiving newly queued messages.
            }
        }
        router.post(route('logout'));
    };

    const interfaces = user.interfaces ?? [];
    const switchInterface = (mode: InterfaceKey) => {
        setUserMenuOpen(false);
        router.post(route('work-mode.update'), { mode });
    };

    return (
        <header className="topbar" ref={rootRef}>
            <button
                type="button"
                className="icon-btn menu-btn"
                onClick={onMenuClick}
                aria-label={sidebarCollapsed ? 'Expand navigation' : 'Collapse navigation'}
                aria-expanded={!sidebarCollapsed}
                title={sidebarCollapsed ? 'Expand navigation' : 'Collapse navigation'}
            >
                <Menu aria-hidden="true" />
            </button>
            <div className="tb-search">
                <Search aria-hidden="true" />
                <input
                    type="search"
                    placeholder="Search tasks, officers, departments…"
                    aria-label="Global search"
                    value={q}
                    onChange={(event) => setQ(event.target.value)}
                    onKeyDown={(event) => event.key === 'Enter' && submitSearch()}
                />
            </div>
            <div className="tb-right">
                <ThemeSelector compact />
                <NotificationBell onOpen={() => setUserMenuOpen(false)} />
                <div className="role-switch">
                    <button
                        type="button"
                        className="role-btn profile-trigger"
                        aria-label={`Open profile menu for ${user.full_name}`}
                        aria-haspopup="menu"
                        aria-expanded={userMenuOpen}
                        onClick={() => {
                            setUserMenuOpen((open) => !open);
                        }}
                    >
                        <span className="profile-trigger-avatar" aria-hidden="true">
                            {user.initials}
                        </span>
                    </button>
                    {userMenuOpen && (
                        <div className="dropdown profile-dropdown profile-dropdown-flat" role="menu">
                            <div className="profile-dropdown-summary">
                                <div className="avatar profile-dropdown-avatar" aria-hidden="true">
                                    {user.initials}
                                </div>
                                <div className="profile-dropdown-identity">
                                    <strong>{user.full_name}</strong>
                                    <span>{user.title ?? user.role_label}</span>
                                </div>
                            </div>
                            {interfaces.length > 1 && (
                                <div className="profile-dropdown-section">
                                    <span className="profile-section-label">Interface</span>
                                    <div className="work-mode-menu profile-work-mode" aria-label="Interface">
                                        {interfaces.map((item) => (
                                            <button
                                                key={item.key}
                                                type="button"
                                                className={item.current ? 'active' : ''}
                                                aria-current={item.current ? 'true' : undefined}
                                                onClick={() => switchInterface(item.key)}
                                            >
                                                {item.key === 'administration' ? (
                                                    <ShieldCheck aria-hidden="true" />
                                                ) : (
                                                    <BriefcaseBusiness aria-hidden="true" />
                                                )}{' '}
                                                {item.label}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            )}
                            {(acting || actingPrincipals.length > 0) && (
                                <div className="profile-dropdown-section">
                                    <span className="profile-section-label">Record actions for</span>
                                    {acting && (
                                        <button
                                            type="button"
                                            className="profile-menu-item"
                                            onClick={() => {
                                                setUserMenuOpen(false);
                                                router.post(route('acting-for.stop'));
                                            }}
                                        >
                                            <BriefcaseBusiness aria-hidden="true" />
                                            <span>
                                                <strong>My own account</strong>
                                                <small>Return to {acting.delegate_name}</small>
                                            </span>
                                        </button>
                                    )}
                                    {actingPrincipals
                                        .filter((principal) => principal.id !== acting?.principal_id)
                                        .map((principal) => (
                                            <button
                                                key={principal.id}
                                                type="button"
                                                className="profile-menu-item"
                                                onClick={() => {
                                                    setUserMenuOpen(false);
                                                    router.post(route('acting-for.start', principal.id));
                                                }}
                                            >
                                                <BriefcaseBusiness aria-hidden="true" />
                                                <span>
                                                    <strong>Act for {principal.title}</strong>
                                                    <small>{principal.name}</small>
                                                </span>
                                            </button>
                                        ))}
                                </div>
                            )}
                            <MailModeMenu
                                className="profile-dropdown-section profile-mail-mode"
                                labelClassName="profile-section-label"
                                itemClassName="profile-menu-item"
                                onSwitch={() => setUserMenuOpen(false)}
                            />
                            <div className="profile-dropdown-section profile-account-actions">
                                <span className="profile-section-label">Account</span>
                                <button
                                    type="button"
                                    className="profile-menu-item"
                                    onClick={() => {
                                        setUserMenuOpen(false);
                                        router.get(route('notifications.settings'));
                                    }}
                                >
                                    <Settings2 aria-hidden="true" />
                                    <span>
                                        <strong>Settings</strong>
                                        <small>Mode preferences and notifications</small>
                                    </span>
                                </button>
                                <button
                                    type="button"
                                    className="profile-menu-item"
                                    onClick={() => {
                                        setUserMenuOpen(false);
                                        router.get(route('password.change'));
                                    }}
                                >
                                    <LockKeyhole aria-hidden="true" />
                                    <span>
                                        <strong>Change password</strong>
                                        <small>Update your sign-in password</small>
                                    </span>
                                </button>
                                <button
                                    type="button"
                                    className="profile-menu-item"
                                    onClick={() => {
                                        setUserMenuOpen(false);
                                        router.get(route('security.show'));
                                    }}
                                >
                                    <ShieldCheck aria-hidden="true" />
                                    <span>
                                        <strong>Security &amp; two-factor</strong>
                                        <small>{user.two_factor_enabled ? 'Two-factor authentication is on' : 'Manage account security'}</small>
                                    </span>
                                    {user.two_factor_enabled && <span className="menu-status-chip">On</span>}
                                </button>
                                <button
                                    type="button"
                                    className="profile-menu-item"
                                    onClick={() => {
                                        setUserMenuOpen(false);
                                        router.get(route('contact-details.show'));
                                    }}
                                >
                                    <Mail aria-hidden="true" />
                                    <span>
                                        <strong>Contact details</strong>
                                        <small>Where your codes are sent</small>
                                    </span>
                                </button>
                                {ememoEnabled && (
                                    <button
                                        type="button"
                                        className="profile-menu-item"
                                        onClick={() => {
                                            setUserMenuOpen(false);
                                            router.get(route('ememo.my-signature'));
                                        }}
                                    >
                                        <Edit3 aria-hidden="true" />
                                        <span>
                                            <strong>My signature</strong>
                                            <small>Specimen used on e-Memo minutes</small>
                                        </span>
                                    </button>
                                )}
                            </div>
                            <button type="button" className="profile-signout" onClick={signOut}>
                                <LogOut aria-hidden="true" />
                                Sign out
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </header>
    );
}
