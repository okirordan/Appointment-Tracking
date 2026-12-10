import { Link, usePage } from '@inertiajs/react';

export interface Pages {
    total: number;
    page: number;
    last_page: number;
}

const PAGES = [
    { key: 'index', label: 'Registry desk' },
    { key: 'register', label: 'Memo register' },
    { key: 'files.index', label: 'Subject files and retention' },
    { key: 'disposal.index', label: 'Disposal lists' },
];

/** The four Records pages, linked from the top of each. */
export function RegistryNav({ current }: { current: string }) {
    return (
        <nav className="em-actions em-registry-nav" aria-label="Registry">
            {PAGES.map((item) => (
                <Link
                    key={item.key}
                    href={route(`ememo.registry.${item.key}`)}
                    className="em-btn em-btn-sm"
                    aria-current={item.key === current ? 'page' : undefined}
                >
                    {item.label}
                </Link>
            ))}
        </nav>
    );
}

/** Login As only looks: every change is refused on the server too. */
export function useViewOnly(): boolean {
    return Boolean(usePage().props.impersonation);
}

export function Pager({ pages, href, query = {}, name = 'page' }: { pages: Pages; href: string; query?: Record<string, string>; name?: string }) {
    if (pages.last_page <= 1) return null;
    const step = (page: number, label: string) => (
        <Link href={href} data={{ ...query, [name]: page }} className="em-btn" preserveScroll>
            {label}
        </Link>
    );

    return (
        <nav className="em-pager em-registry-pager" aria-label="Pages">
            {pages.page > 1 ? step(pages.page - 1, 'Previous') : <span />}
            <span>
                Page {pages.page} of {pages.last_page}
            </span>
            {pages.page < pages.last_page ? step(pages.page + 1, 'Next') : <span />}
        </nav>
    );
}

export function FieldError({ id, message }: { id?: string; message?: string }) {
    return message ? (
        <span className="em-error" id={id} role="alert">
            {message}
        </span>
    ) : null;
}
