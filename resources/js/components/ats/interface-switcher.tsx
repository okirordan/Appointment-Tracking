import { BriefcaseBusiness, ShieldCheck } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { InterfaceKey, SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';

// Short labels for tight spots such as the sidebar foot.
const SHORT: Record<InterfaceKey, string> = {
    officer: 'Officer',
    administration: 'Sys Admin',
};

const ICONS: Record<InterfaceKey, typeof ShieldCheck> = {
    officer: BriefcaseBusiness,
    administration: ShieldCheck,
};

/**
 * One-click switch between the interfaces a user holds (e.g. Officer
 * Workspace and System Admin Dashboard). Hidden for single-interface users.
 * Switching keeps the session; the server remembers the choice for the next
 * sign-in. It changes navigation only: access is always checked server-side.
 */
export default function InterfaceSwitcher({
    className,
    onSwitch,
    short = false,
}: {
    className?: string;
    onSwitch?: () => void;
    /** Show "Officer" / "Sys Admin" instead of the full interface names. */
    short?: boolean;
}) {
    const interfaces = usePage<SharedData>().props.auth?.user?.interfaces ?? [];
    if (interfaces.length < 2) {
        return null;
    }

    return (
        <div role="group" className={cn('interface-switcher', className)} aria-label="Switch interface">
            {interfaces.map((item) => {
                const Icon = ICONS[item.key];
                return (
                    <button
                        key={item.key}
                        type="button"
                        className={cn('interface-switcher-option', item.current && 'active')}
                        aria-current={item.current ? 'true' : undefined}
                        aria-label={short ? item.label : undefined}
                        title={item.current ? `You are in the ${item.label}` : `Switch to the ${item.label}`}
                        onClick={() => {
                            onSwitch?.();
                            router.post(route('work-mode.update'), { mode: item.key });
                        }}
                    >
                        <Icon aria-hidden="true" />
                        <span>{short ? SHORT[item.key] : item.label}</span>
                    </button>
                );
            })}
        </div>
    );
}
