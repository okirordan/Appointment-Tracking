import AppShell from '@/components/ats/app-shell';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import type { BasicActivePage } from '@/pages/mail/basic-site-header';
import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import './ememo.css';

/**
 * Frame for every e-Memo page. Basic mode keeps the Basic header (with the
 * e-Memo menu highlighted); Full mode uses the sidebar shell.
 */
export default function EMemoLayout({ title, active, children }: { title: string; active?: BasicActivePage; children: ReactNode }) {
    const basic = usePage().props.mailMode === 'basic';
    const content = <div className="ememo">{children}</div>;

    if (basic) {
        return (
            <BasicSettingsShell title={`${title} · e-Memo`} active={active}>
                <div className="workspace-basic">{content}</div>
            </BasicSettingsShell>
        );
    }

    return <AppShell title={`${title} · e-Memo`}>{content}</AppShell>;
}
