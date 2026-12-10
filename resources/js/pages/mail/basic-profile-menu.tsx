import MailModeMenu from '@/components/ats/mail-mode-menu';
import ThemeSelector from '@/components/ats/theme-selector';
import { Check, Edit3, KeyRound, LogOut, Mail, Settings, ShieldCheck } from '@/components/icons';
import type { InterfaceKey, SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

/** Menu labels for the interfaces a person can switch between. */
const ROLE_LABELS: Record<InterfaceKey, string> = {
    officer: 'Officer workspace',
    administration: 'System admin dashboard',
};

/**
 * Avatar button and its account menu: who is signed in, the interfaces
 * ("roles") they can switch between, and account links. The interface
 * switch used to sit in the header; it lives here now. Switching changes
 * navigation only: access is always checked on the server.
 */
export default function BasicProfileMenu() {
    const { auth, acting, actingPrincipals = [], ememoEnabled } = usePage<SharedData>().props;
    const user = auth.user;
    const [open, setOpen] = useState(false);
    const root = useRef<HTMLDivElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (!open) return;
        const closeOutside = (event: PointerEvent) => {
            if (!root.current?.contains(event.target as Node)) setOpen(false);
        };
        const closeEscape = (event: KeyboardEvent) => {
            if (event.key !== 'Escape') return;
            setOpen(false);
            trigger.current?.focus();
        };
        document.addEventListener('pointerdown', closeOutside);
        document.addEventListener('keydown', closeEscape);
        return () => {
            document.removeEventListener('pointerdown', closeOutside);
            document.removeEventListener('keydown', closeEscape);
        };
    }, [open]);

    if (!user) return null;

    const interfaces = user.interfaces ?? [];
    const context = [user.title ?? user.role_label, user.department?.name].filter(Boolean).join(' · ');
    const close = () => setOpen(false);

    return (
        <div className="basic-profile" ref={root}>
            <button
                ref={trigger}
                type="button"
                className="basic-profile-trigger"
                aria-label={`Account menu for ${user.full_name}`}
                aria-haspopup="true"
                aria-expanded={open}
                aria-controls="basic-profile-menu"
                onClick={() => setOpen((value) => !value)}
            >
                <span aria-hidden="true">{user.initials}</span>
            </button>
            {open && (
                <div className="basic-profile-dropdown" id="basic-profile-menu">
                    <div className="basic-profile-identity">
                        <strong>{user.full_name}</strong>
                        {context && <span>{context}</span>}
                    </div>

                    {interfaces.length > 1 && (
                        <div className="basic-profile-section" role="group" aria-labelledby="basic-profile-roles">
                            <span className="basic-profile-section-label" id="basic-profile-roles">
                                Switch role
                            </span>
                            {interfaces.map((item) => (
                                <button
                                    key={item.key}
                                    type="button"
                                    className="basic-profile-role"
                                    aria-pressed={item.current}
                                    onClick={() => {
                                        close();
                                        if (!item.current) router.post(route('work-mode.update'), { mode: item.key });
                                    }}
                                >
                                    <span>{ROLE_LABELS[item.key] ?? item.label}</span>
                                    {item.current && <Check aria-hidden="true" className="basic-profile-check" />}
                                </button>
                            ))}
                        </div>
                    )}

                    {(acting || actingPrincipals.length > 0) && (
                        <div className="basic-profile-section" role="group" aria-labelledby="basic-profile-acting">
                            <span className="basic-profile-section-label" id="basic-profile-acting">
                                Acting for
                            </span>
                            {acting && (
                                <button type="button" onClick={() => router.post(route('acting-for.stop'))}>
                                    Return to my account
                                </button>
                            )}
                            {actingPrincipals
                                .filter((principal) => principal.id !== acting?.principal_id)
                                .map((principal) => (
                                    <button key={principal.id} type="button" onClick={() => router.post(route('acting-for.start', principal.id))}>
                                        Act for {principal.title} – {principal.name}
                                    </button>
                                ))}
                        </div>
                    )}

                    <MailModeMenu
                        className="basic-profile-section"
                        labelClassName="basic-profile-section-label"
                        itemClassName="basic-profile-role"
                        onSwitch={close}
                    />

                    <div className="basic-profile-section" role="group" aria-labelledby="basic-profile-account">
                        <span className="basic-profile-section-label" id="basic-profile-account">
                            Account
                        </span>
                        <Link href={route('notifications.settings', { mode: 'basic' })} onClick={close}>
                            <Settings aria-hidden="true" />
                            Profile &amp; settings
                        </Link>
                        <Link href={route('password.change')} onClick={close}>
                            <KeyRound aria-hidden="true" />
                            Change password
                        </Link>
                        <Link href={route('security.show')} onClick={close}>
                            <ShieldCheck aria-hidden="true" />
                            Security &amp; two-factor
                        </Link>
                        <Link href={route('contact-details.show')} onClick={close}>
                            <Mail aria-hidden="true" />
                            Contact details
                        </Link>
                        {ememoEnabled && (
                            <Link href={route('ememo.my-signature')} onClick={close}>
                                <Edit3 aria-hidden="true" />
                                My signature
                            </Link>
                        )}
                        <div className="basic-profile-appearance">
                            <span>Appearance</span>
                            <ThemeSelector compact />
                        </div>
                        <button type="button" onClick={() => router.post(route('logout'))}>
                            <LogOut aria-hidden="true" />
                            Sign out
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
