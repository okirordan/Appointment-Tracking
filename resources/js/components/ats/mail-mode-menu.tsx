import { Check, ChevronDown, LayoutDashboard, Rows3 } from '@/components/icons';
import { cn } from '@/lib/utils';
import { switchMailMode, useModePreferences } from '@/pages/mail/mode-preferences-api';
import type { MailMode } from '@/pages/mail/navigation';
import { usePage } from '@inertiajs/react';
import { useState } from 'react';

const MODES: { mode: MailMode; label: string; hint: string; icon: typeof Rows3 }[] = [
    { mode: 'basic', label: 'Basic', hint: 'Simple, everyday view', icon: Rows3 },
    { mode: 'full', label: 'Full', hint: 'Every register and tool', icon: LayoutDashboard },
];

/**
 * Profile menu → Mail mode. Shows which mode is active and switches straight
 * away: the choice is saved on the person's profile (so the next login on any
 * device opens in it), the matching dashboard opens without a full reload,
 * and a toast confirms the switch. Only people with mail access see it.
 *
 * The section starts collapsed, showing only the current mode; its heading
 * opens the two options.
 */
export default function MailModeMenu({
    className,
    labelClassName,
    itemClassName,
    onSwitch,
}: {
    className?: string;
    /** Each profile menu styles its section labels and items its own way. */
    labelClassName?: string;
    itemClassName?: string;
    onSwitch?: () => void;
}) {
    const { url, props } = usePage();
    const preferences = useModePreferences();
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    if (!props.canSwitchMailMode) return null;

    const active = (props.mailMode ?? 'basic') as MailMode;
    const choose = async (mode: MailMode) => {
        if (busy) return;
        if (mode === active) {
            onSwitch?.();
            return;
        }
        setBusy(true);
        try {
            if (await switchMailMode(mode, url, preferences ?? null)) onSwitch?.();
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className={cn('mail-mode-menu', className, open && 'is-open')} role="group" aria-label="Mail mode" aria-busy={busy || undefined}>
            <button type="button" className={cn('mail-mode-toggle', labelClassName)} aria-expanded={open} onClick={() => setOpen((value) => !value)}>
                <span>Mail mode</span>
                <span className="mail-mode-current">{active === 'basic' ? 'Basic' : 'Full'}</span>
                <ChevronDown aria-hidden="true" className="mail-mode-chevron" />
            </button>
            {/* Options stay direct children so each menu's item styles apply. */}
            {open &&
                MODES.map(({ mode, label, hint, icon: Icon }) => (
                    <button
                        key={mode}
                        type="button"
                        className={cn('mail-mode-option', itemClassName, mode === active && 'is-active')}
                        aria-pressed={mode === active}
                        disabled={busy && mode !== active}
                        onClick={() => void choose(mode)}
                    >
                        <Icon aria-hidden="true" className="mail-mode-option-icon" />
                        <span className="mail-mode-option-text">
                            <strong>{label}</strong>
                            <small>{hint}</small>
                        </span>
                        {mode === active && <Check aria-hidden="true" className="mail-mode-option-check" />}
                    </button>
                ))}
        </div>
    );
}
