import HeroIllustration, { type HeroIllustrationName } from '@/components/ats/hero-illustrations';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';

/** Dashboards whose hero picture an administrator can change (Settings → Dashboard pictures). */
export type DashboardKey = 'secretary-office' | 'officer' | 'admin' | 'department' | 'executive';

/** Each dashboard's built-in drawing, shown until a picture is uploaded. */
export const DASHBOARD_ILLUSTRATIONS: Record<DashboardKey, HeroIllustrationName> = {
    'secretary-office': 'office-exchange',
    officer: 'envelope-checklist',
    admin: 'org-tree',
    department: 'filing-tray',
    executive: 'mail-routes',
};

export interface PageHeroProps {
    title: ReactNode;
    /** Small line above the title, e.g. "Current office attachment". */
    kicker?: ReactNode;
    /** One or two lines under the title. */
    subtitle?: ReactNode;
    /** Buttons and links, shown under the text. */
    actions?: ReactNode;
    /** A dashboard hero: shows its uploaded picture, else its built-in drawing. */
    dashboard?: DashboardKey;
    /** The drawing for heroes that are not dashboards (or to override one). */
    illustration?: HeroIllustrationName;
    /** Extra content under the subtitle, such as small stats. */
    children?: ReactNode;
    className?: string;
}

/**
 * The hero at the top of a dashboard: title, optional kicker, subtitle,
 * stats and actions on a light tint of the primary colour, with a quiet
 * line-art illustration (or the picture an administrator uploaded) on the
 * right. The text keeps the normal title and body colours, so contrast stays
 * at WCAG AA in light and dark themes. Every page shares one look.
 */
export default function PageHero({ title, kicker, subtitle, actions, dashboard, illustration, children, className }: PageHeroProps) {
    const pictures = usePage<SharedData>().props.branding?.dashboard_images;
    const picture = dashboard ? (pictures?.[dashboard] ?? null) : null;
    const drawing = illustration ?? (dashboard ? DASHBOARD_ILLUSTRATIONS[dashboard] : null);

    return (
        <section className={cn('page-hero', picture && 'has-picture', className)}>
            <div className="page-hero-body">
                {kicker && <div className="page-hero-kicker">{kicker}</div>}
                <h1>{title}</h1>
                {subtitle && <div className="page-hero-sub">{subtitle}</div>}
                {children}
                {actions && <div className="page-hero-actions">{actions}</div>}
            </div>
            {picture ? (
                <img className="page-hero-picture" src={picture} alt="" decoding="async" />
            ) : (
                drawing && <HeroIllustration name={drawing} className="page-hero-art" />
            )}
        </section>
    );
}
