import NotificationBell from '@/components/ats/notification-bell';
import { fireEvent, render, screen } from '@testing-library/react';
import type { AnchorHTMLAttributes } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
const state = vi.hoisted(() => ({
    notifications: null as null | { unread_count: number; items: unknown[] },
}));

vi.mock('@inertiajs/react', () => ({
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    Link: ({ children, method, as, preserveScroll, ...props }: AnchorHTMLAttributes<HTMLAnchorElement> & Record<string, unknown>) => (
        <a {...props}>{children}</a>
    ),
    usePage: () => ({ props: { notifications: state.notifications } }),
    router: { get, post, reload: vi.fn() },
}));

const item = (id: number, isRead: boolean) => ({
    id,
    type: 'assignment',
    category: null,
    message: `Update ${id}`,
    detail: null,
    is_read: isRead,
    time_label: '2 min ago',
    task_id: 7,
    mail_id: null,
    action_url: null,
    sensitive: false,
});

beforeEach(() => {
    vi.stubGlobal('route', (name: string, params?: Record<string, string>) =>
        params ? `/${name}?${new URLSearchParams(params).toString()}` : `/${name}`,
    );
    get.mockReset();
    post.mockReset();
});

describe('Notification bell', () => {
    it('shows the unread count and lists notifications with unread ones marked', () => {
        state.notifications = { unread_count: 1, items: [item(1, false), item(2, true)] };
        render(<NotificationBell />);
        const trigger = screen.getByRole('button', { name: 'Notifications, 1 unread' });
        expect(trigger).toHaveTextContent('1');

        fireEvent.click(trigger);
        const panel = screen.getByRole('dialog', { name: 'Notifications' });
        expect(panel).toHaveTextContent('1 unread');
        const [unread, read] = panel.querySelectorAll('article');
        expect(unread).toHaveClass('notif-item', 'unread');
        expect(read).toHaveClass('notif-item');
        expect(read).not.toHaveClass('unread');
        expect(screen.getAllByRole('button', { name: 'Mark as read' })).toHaveLength(1);
    });

    it('caps the badge at 99+ and hides it when nothing is unread', () => {
        state.notifications = { unread_count: 150, items: [] };
        const { unmount } = render(<NotificationBell />);
        expect(screen.getByRole('button', { name: /Notifications/ })).toHaveTextContent('99+');
        unmount();

        state.notifications = { unread_count: 0, items: [] };
        render(<NotificationBell />);
        const trigger = screen.getByRole('button', { name: 'Notifications' });
        expect(trigger.querySelector('.notification-count')).toBeNull();
        fireEvent.click(trigger);
        expect(screen.getByText('You’re all caught up')).toBeInTheDocument();
    });

    it('keeps Basic mode on its links and tells the host when it opens', () => {
        state.notifications = { unread_count: 0, items: [] };
        const onOpen = vi.fn();
        render(<NotificationBell onOpen={onOpen} linkParams={{ mode: 'basic' }} />);
        fireEvent.click(screen.getByRole('button', { name: 'Notifications' }));
        expect(onOpen).toHaveBeenCalledTimes(1);
        fireEvent.click(screen.getByRole('button', { name: 'View all notifications' }));
        expect(get).toHaveBeenLastCalledWith('/notifications.index?mode=basic');
        fireEvent.click(screen.getByRole('button', { name: /Settings/ }));
        expect(get).toHaveBeenLastCalledWith('/notifications.settings?mode=basic');
    });

    it('opens an item through the access-checked open route in one visit', () => {
        state.notifications = { unread_count: 1, items: [item(5, false)] };
        render(<NotificationBell />);
        fireEvent.click(screen.getByRole('button', { name: 'Notifications, 1 unread' }));
        const panel = screen.getByRole('dialog', { name: 'Notifications' });
        fireEvent.click(panel.querySelector('.notif-open-button') as HTMLButtonElement);

        expect(post).not.toHaveBeenCalled();
        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0][0]).toContain('/notifications.open');
        expect(get.mock.calls[0][0]).not.toContain('tasks.show');
    });

    it('closes on Escape', () => {
        state.notifications = { unread_count: 0, items: [] };
        render(<NotificationBell />);
        fireEvent.click(screen.getByRole('button', { name: 'Notifications' }));
        fireEvent.keyDown(document, { key: 'Escape' });
        expect(screen.queryByRole('dialog', { name: 'Notifications' })).not.toBeInTheDocument();
    });
});
