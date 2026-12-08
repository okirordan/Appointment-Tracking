import AppShell from '@/components/ats/app-shell';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import type { BasicActivePage } from '@/pages/mail/basic-site-header';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';

/**
 * Officer Workspace pages (My Dashboard, My Tasks, Correspondence) share the
 * Basic layout with the rest of the interface when the person works in Basic
 * mode and has a personal dashboard (officers, and System Administrators in
 * the Officer Workspace). The "My Work" menu in the Basic header links them.
 * Everyone else keeps the Full sidebar layout, whose navigation they rely on.
 */
export function useWorkspaceBasic(): boolean {
    const { mailMode, nav = [] } = usePage<SharedData>().props;

    return mailMode !== 'full' && nav.some((item) => item.key === 'officer');
}

export default function WorkspaceShell({ title, active, children }: { title: string; active?: BasicActivePage; children: ReactNode }) {
    if (useWorkspaceBasic()) {
        return (
            <BasicSettingsShell title={title} active={active}>
                <div className="workspace-basic">{children}</div>
            </BasicSettingsShell>
        );
    }

    return (
        <AppShell title={title} appearance="flat">
            {children}
        </AppShell>
    );
}
