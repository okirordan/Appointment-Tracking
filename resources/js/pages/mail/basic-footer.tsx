import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

/**
 * Footer shared by every Basic-layout page: who built the system on the left,
 * help links and the release on the right. A help link or the version is
 * left out while it isn't configured (see config/ats.php and config/app.php).
 */
export default function BasicFooter() {
    const branding = usePage<SharedData>().props.branding;
    const ministry = branding?.ministry_full_name ?? 'Ministry of Education and Sports';
    const links = [
        { label: 'User guide', href: branding?.user_guide_url },
        { label: 'ICT Helpdesk', href: branding?.helpdesk_url },
    ].filter((link): link is { label: string; href: string } => Boolean(link.href));

    return (
        <footer className="global-footer">
            <div className="global-footer-inner">
                <p className="global-footer-credit">
                    Developed by the <strong>Department of Library, E-Learning and Information Technology</strong> · {ministry}
                </p>
                {(links.length > 0 || branding?.version) && (
                    <nav className="global-footer-links" aria-label="Help">
                        {links.map((link) => (
                            <a key={link.label} href={link.href} target="_blank" rel="noopener noreferrer">
                                {link.label}
                            </a>
                        ))}
                        {branding?.version && <span className="global-footer-version">Version {branding.version}</span>}
                    </nav>
                )}
            </div>
        </footer>
    );
}
