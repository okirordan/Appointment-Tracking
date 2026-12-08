import FlashBridge from '@/components/ats/flash-bridge';
import ImpersonationBanner from '@/components/ats/impersonation-banner';
import Sidebar from '@/components/ats/sidebar';
import TempCredentialModal from '@/components/ats/temp-credential-modal';
import Topbar from '@/components/ats/topbar';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import ModeExperience from '@/pages/mail/mode-experience';
import { getSidebarCollapsed, setSidebarCollapsed } from '@/lib/sidebar';
import { Head, usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';

interface AppShellProps {
    title?: string;
    children: ReactNode;
    appearance?: 'default' | 'flat';
}

/**
 * Page frame for every role's interface. In Basic mode (the default) pages
 * share the Basic layout: the horizontal Basic header, whose menus carry the
 * role's navigation, plus Basic colours and footer. In Full mode they keep the
 * sidebar layout.
 */
export default function AppShell(props: AppShellProps) {
    const basic = usePage().props.mailMode === 'basic';

    if (basic) {
        return (
            <BasicSettingsShell title={props.title ?? 'Assignment Tracking System'}>
                <div className="workspace-basic">{props.children}</div>
            </BasicSettingsShell>
        );
    }

    return <FullShell {...props} />;
}

function FullShell({ title, children, appearance = 'default' }: AppShellProps) {
    const [sidebarOpen, setSidebarOpen] = useState(false);
    const [collapsed, setCollapsed] = useState(getSidebarCollapsed);

    // Below the mobile breakpoint the sidebar is an off-canvas drawer, so the
    // same control opens it there instead of collapsing it to a rail.
    const toggleSidebar = () => {
        if (typeof window !== 'undefined' && window.matchMedia('(max-width: 900px)').matches) {
            setSidebarOpen((open) => !open);
            return;
        }

        setCollapsed((value) => {
            setSidebarCollapsed(!value);
            return !value;
        });
    };

    return (
        <div className={appearance === 'flat' ? 'ats ats-flat' : 'ats'}>
            {title !== undefined && <Head title={title} />}
            <FlashBridge />
            <TempCredentialModal />
            <div className={collapsed ? 'shell sidebar-collapsed' : 'shell'}>
                <Sidebar open={sidebarOpen} collapsed={collapsed} onClose={() => setSidebarOpen(false)} />
                <div className="main-col">
                    <Topbar onMenuClick={toggleSidebar} sidebarCollapsed={collapsed} />
                    <ImpersonationBanner />
                    <ModeExperience />
                    <main className="main">{children}</main>
                </div>
            </div>
        </div>
    );
}
