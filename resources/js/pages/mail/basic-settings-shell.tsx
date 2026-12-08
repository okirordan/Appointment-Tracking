import FlashBridge from '@/components/ats/flash-bridge';
import ImpersonationBanner from '@/components/ats/impersonation-banner';
import TempCredentialModal from '@/components/ats/temp-credential-modal';
import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import BasicFooter from './basic-footer';
import BasicSiteHeader, { type BasicActivePage } from './basic-site-header';
import './basic.css';
import ModeExperience from './mode-experience';

export default function BasicSettingsShell({ title, active, children }: { title: string; active?: BasicActivePage; children: ReactNode }) {
    return (
        <div className="mail-basic">
            <Head title={title} />
            <FlashBridge />
            {/* Admin pages render in this layout too: the one-time temporary
                password (create user / reset password) must stay copyable here. */}
            <TempCredentialModal />
            <BasicSiteHeader active={active} />
            <ImpersonationBanner />
            <ModeExperience />
            <main>{children}</main>
            <BasicFooter />
        </div>
    );
}
