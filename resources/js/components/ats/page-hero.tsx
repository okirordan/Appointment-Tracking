import HeroIllustration, { type HeroIllustrationName } from '@/components/ats/hero-illustrations';
import { cn } from '@/lib/utils';
import type { ReactNode } from 'react';

export interface PageHeroProps {
    title: ReactNode;
    /** Small line above the title, e.g. "Current office attachment". */
    kicker?: ReactNode;
    /** One or two lines under the title. */
    subtitle?: ReactNode;
    /** Buttons and links, shown under the text. */
    actions?: ReactNode;
    /** Line-art drawing on the right; hidden on narrow screens. */
    illustration: HeroIllustrationName;
    /** Extra content under the subtitle, such as small stats. */
    children?: ReactNode;
    className?: string;
}

/**
 * The hero at the top of a dashboard: title, optional kicker, subtitle,
 * stats and actions on a light tint of the primary colour, with a quiet
 * line-art illustration on the right. The text keeps the normal title and
 * body colours, so contrast stays at WCAG AA in light and dark themes.
 * Pass the illustration per page; every page shares one look.
 */
export default function PageHero({ title, kicker, subtitle, actions, illustration, children, className }: PageHeroProps) {
    return (
        <section className={cn('page-hero', className)}>
            <div className="page-hero-body">
                {kicker && <div className="page-hero-kicker">{kicker}</div>}
                <h1>{title}</h1>
                {subtitle && <div className="page-hero-sub">{subtitle}</div>}
                {children}
                {actions && <div className="page-hero-actions">{actions}</div>}
            </div>
            <HeroIllustration name={illustration} className="page-hero-art" />
        </section>
    );
}
