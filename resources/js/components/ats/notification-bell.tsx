import { Bell, BellRing, Check, FileText, MessageSquareText, Settings2 } from '@/components/icons';
import { pushToast } from '@/lib/toast';
import type { NotificationItem, SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

function notificationContext(item: NotificationItem): string {
    if (item.type === 'annotation') return 'Annotation';
    if (item.mail_id !== null) return 'Correspondence';
    if (item.task_id !== null) return 'Assignment';

    return 'System update';
}

interface NotificationBellProps {
    /** Called when the panel opens, so the host can close its other menus. */
    onOpen?: () => void;
    /** Extra query parameters for the "View all" and "Settings" links (e.g. { mode: 'basic' }). */
    linkParams?: Record<string, string>;
}

/**
 * Notification bell with unread count and the activity-centre dropdown.
 * Shared by the Full-mode top bar and the Basic-mode header. It refreshes
 * the shared `notifications` prop every 30s (and on focus) and raises a
 * desktop notification for new unread items when the person allowed it.
 */
export default function NotificationBell({ onOpen, linkParams }: NotificationBellProps) {
    const { notifications } = usePage<SharedData>().props;
    const [open, setOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(false);
    const rootRef = useRef<HTMLDivElement>(null);
    const highestRef = useRef<number | null>(null);
    const unread = notifications?.unread_count ?? 0;

    useEffect(() => {
        const closeOutside = (event: MouseEvent) => {
            if (rootRef.current && !rootRef.current.contains(event.target as Node)) setOpen(false);
        };
        const closeEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setOpen(false);
        };
        document.addEventListener('mousedown', closeOutside);
        document.addEventListener('keydown', closeEscape);
        return () => {
            document.removeEventListener('mousedown', closeOutside);
            document.removeEventListener('keydown', closeEscape);
        };
    }, []);

    useEffect(() => {
        const items = notifications?.items ?? [];
        const highest = items.reduce((value, item) => Math.max(value, item.id), 0);
        if (highestRef.current === null) {
            highestRef.current = highest;
            return;
        }
        const fresh = items.filter((item) => !item.is_read && item.id > (highestRef.current ?? 0));
        highestRef.current = Math.max(highestRef.current, highest);
        if (fresh.length === 0 || !('Notification' in window) || Notification.permission !== 'granted' || !('serviceWorker' in navigator)) return;

        navigator.serviceWorker.ready
            .then((registration) => {
                fresh.forEach((item) => {
                    void registration.showNotification(item.sensitive ? 'New assignment' : item.message, {
                        body: item.sensitive ? 'You have a new assignment. Open the system to view the details.' : item.detail || item.message,
                        tag: `notification-${item.id}`,
                        data: { url: item.action_url || route('home'), notificationId: item.id },
                        icon: '/pwa/icons/icon-192x192.png',
                        badge: '/pwa/icons/icon-96x96.png',
                    });
                });
            })
            .catch(() => undefined);
    }, [notifications]);

    useEffect(() => {
        const refresh = () => {
            if (document.hidden) return;
            setLoading(true);
            router.reload({
                only: ['notifications'],
                onSuccess: () => setError(false),
                onError: () => setError(true),
                onFinish: () => setLoading(false),
            });
        };
        const timer = window.setInterval(refresh, 30_000);
        window.addEventListener('focus', refresh);
        return () => {
            window.clearInterval(timer);
            window.removeEventListener('focus', refresh);
        };
    }, []);

    const openNotification = (item: NotificationItem) => {
        setOpen(false);
        router.post(
            route('notifications.read', item.id),
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    router.get(item.action_url || (item.task_id !== null ? route('tasks.show', item.task_id) : route('home')));
                },
                onError: () => pushToast('error', 'Unable to open this notification. Please try again.'),
            },
        );
    };

    const markRead = (event: React.MouseEvent, item: NotificationItem) => {
        event.stopPropagation();
        router.post(
            route('notifications.read', item.id),
            {},
            {
                preserveScroll: true,
                preserveState: true,
                only: ['notifications'],
                onError: () => pushToast('error', 'Unable to mark this notification as read.'),
            },
        );
    };

    return (
        <div className="role-switch notification-bell" ref={rootRef}>
            <button
                type="button"
                className="icon-btn notification-bell-trigger"
                aria-label={unread > 0 ? `Notifications, ${unread} unread` : 'Notifications'}
                aria-expanded={open}
                onClick={() => {
                    setOpen((value) => {
                        if (!value) onOpen?.();
                        return !value;
                    });
                }}
            >
                <Bell aria-hidden="true" />
                {unread > 0 && <span className="notification-count">{unread > 99 ? '99+' : unread}</span>}
            </button>
            {open && (
                <div className="dropdown notification-dropdown" role="dialog" aria-label="Notifications">
                    <div className="notification-dropdown-header">
                        <div>
                            <span className="notification-dropdown-kicker">Activity centre</span>
                            <div className="notification-dropdown-title">
                                <strong>Notifications</strong>
                                {unread > 0 && <span>{unread} unread</span>}
                            </div>
                            <small>Assignment and correspondence updates</small>
                        </div>
                        {unread > 0 && (
                            <Link href={route('notifications.read-all')} method="post" as="button" preserveScroll className="notification-mark-all">
                                Mark all read
                            </Link>
                        )}
                    </div>
                    {loading && notifications === null ? (
                        <div className="notification-dropdown-state">Loading notifications…</div>
                    ) : error ? (
                        <div className="notification-dropdown-state is-error">
                            Notifications could not be refreshed. They will retry automatically.
                        </div>
                    ) : notifications === null || notifications.items.length === 0 ? (
                        <div className="notification-dropdown-empty">
                            <Bell aria-hidden="true" />
                            <strong>You’re all caught up</strong>
                            <span>No new notifications.</span>
                        </div>
                    ) : (
                        <div className="notification-scroll">
                            {notifications.items.map((item) => (
                                <article key={item.id} className={item.is_read ? 'notif-item' : 'notif-item unread'}>
                                    <button type="button" className="notif-open-button" onClick={() => openNotification(item)}>
                                        <span className="notif-icon" aria-hidden="true">
                                            {item.type === 'annotation' ? <MessageSquareText /> : item.mail_id ? <FileText /> : <BellRing />}
                                        </span>
                                        <span className="notif-copy">
                                            <span className="notif-message-heading">
                                                <strong className="notif-msg">
                                                    {item.sensitive ? 'Protected correspondence update' : item.message}
                                                </strong>
                                                {!item.is_read && <span className="notif-new-label">New</span>}
                                            </span>
                                            {item.detail && (
                                                <span className="notif-detail">
                                                    {item.sensitive ? 'Open the system to view this protected update.' : item.detail}
                                                </span>
                                            )}
                                            <span className="notif-meta">
                                                <span>{notificationContext(item)}</span>
                                                <time>{item.time_label}</time>
                                            </span>
                                        </span>
                                    </button>
                                    {!item.is_read && (
                                        <button
                                            type="button"
                                            className="notif-read-button"
                                            onClick={(event) => markRead(event, item)}
                                            aria-label="Mark as read"
                                            title="Mark as read"
                                        >
                                            <Check />
                                        </button>
                                    )}
                                </article>
                            ))}
                        </div>
                    )}
                    <div className="notification-dropdown-footer">
                        <button type="button" onClick={() => router.get(route('notifications.index', linkParams))}>
                            View all notifications
                        </button>
                        <button type="button" onClick={() => router.get(route('notifications.settings', linkParams))}>
                            <Settings2 aria-hidden="true" /> Settings
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
