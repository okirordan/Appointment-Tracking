import { formatCount } from '@/lib/format-count';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

interface StatCardProps {
    label: string;
    value: ReactNode;
    warn?: boolean;
    /** Optional supporting line under the value. */
    hint?: ReactNode;
    /** When set, the whole card links to the matching list. */
    href?: string;
}

export function StatCard({ label, value, warn = false, hint, href }: StatCardProps) {
    const body = (
        <>
            <div className="stat-label">{label}</div>
            {/* Built with cn(): the Tailwind Prettier plugin strips the leading
                space from a template-literal class, which merged "stat-valuewarn". */}
            <div className={cn('stat-value', warn && 'warn')}>
                <CountValue value={value} />
            </div>
            {hint !== undefined && <div className="stat-hint">{hint}</div>}
        </>
    );

    return href ? (
        <Link className="stat-card stat-card-link" href={href}>
            {body}
        </Link>
    ) : (
        <div className="stat-card">{body}</div>
    );
}

/** A zero-padded counter that screen readers still hear as the plain number. */
export function CountValue({ value }: { value: ReactNode }) {
    const shown = formatCount(value);
    if (shown === value) {
        return <>{value}</>;
    }

    return (
        <>
            <span aria-hidden="true">{shown}</span>
            <span className="sr-only">{String(value)}</span>
        </>
    );
}

export function StatGrid({ children }: { children: ReactNode }) {
    return <div className="stat-grid">{children}</div>;
}
