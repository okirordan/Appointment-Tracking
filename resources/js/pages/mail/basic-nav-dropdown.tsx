import { Check, ChevronDown } from '@/components/icons';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { useEffect, useRef, type KeyboardEvent, type MouseEvent, type ReactNode } from 'react';

export interface NavDropdownItem {
    key: string;
    label: string;
    href: string;
    /** The page this item leads to is the current page. */
    current?: boolean;
    /** Selectable option (e.g. Mail Mode): rendered as a checked radio item. */
    checked?: boolean;
    hint?: string;
    icon?: ReactNode;
    onClick?: (event: MouseEvent<Element>) => void;
}

interface Props {
    id: string;
    label: string;
    icon?: ReactNode;
    /** Low-emphasis trigger (e.g. Mail Mode). */
    subtle?: boolean;
    /** Align the menu to the trigger's right edge. */
    alignEnd?: boolean;
    /** The current page sits under this menu. */
    active?: boolean;
    open: boolean;
    /** Hover-to-open is only used on devices with a real pointer, outside the mobile menu. */
    hover: boolean;
    items: NavDropdownItem[];
    onOpenChange: (open: boolean) => void;
    onNavigate?: () => void;
}

type FocusTarget = 'first' | 'last' | null;

/**
 * A Basic-mode navigation dropdown. Opens on click/tap everywhere and on
 * hover with a mouse; keyboard: Enter/Space/Arrow keys open it, arrows,
 * Home and End move between items, Esc closes it and returns focus.
 */
export default function NavDropdown({
    id,
    label,
    icon,
    subtle = false,
    alignEnd = false,
    active = false,
    open,
    hover,
    items,
    onOpenChange,
    onNavigate,
}: Props) {
    const button = useRef<HTMLButtonElement>(null);
    const menu = useRef<HTMLDivElement>(null);
    const openedByHover = useRef(false);
    const closeTimer = useRef<number | undefined>(undefined);
    const pendingFocus = useRef<FocusTarget>(null);
    const radio = items.some((item) => item.checked !== undefined);

    const menuItems = () => Array.from(menu.current?.querySelectorAll<HTMLElement>('[data-nav-item]') ?? []);
    const focusItem = (index: number) => {
        const elements = menuItems();
        if (elements.length === 0) return;
        elements[(index + elements.length) % elements.length].focus();
    };

    useEffect(() => {
        if (!open) {
            openedByHover.current = false;
            return;
        }
        if (pendingFocus.current) {
            focusItem(pendingFocus.current === 'first' ? 0 : -1);
            pendingFocus.current = null;
        }
        // focusItem only reads refs, so it is safe to leave out of the dependencies.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    useEffect(() => () => window.clearTimeout(closeTimer.current), []);

    const openMenu = (focus: FocusTarget, viaHover = false) => {
        window.clearTimeout(closeTimer.current);
        if (open) {
            if (focus) focusItem(focus === 'first' ? 0 : -1);
            return;
        }
        openedByHover.current = viaHover;
        pendingFocus.current = focus;
        onOpenChange(true);
    };

    const close = (returnFocus = false) => {
        window.clearTimeout(closeTimer.current);
        onOpenChange(false);
        if (returnFocus) button.current?.focus();
    };

    const onButtonClick = (event: MouseEvent<HTMLButtonElement>) => {
        // A click after hover-opening keeps the menu open (pins it) instead of
        // toggling it shut under the pointer.
        if (open && openedByHover.current) {
            openedByHover.current = false;
            return;
        }
        // event.detail is 0 for Enter/Space activation: move focus into the menu.
        if (open) close();
        else openMenu(event.detail === 0 ? 'first' : null);
    };

    const onButtonKeyDown = (event: KeyboardEvent<HTMLButtonElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            openMenu('first');
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            openMenu('last');
        } else if (event.key === 'Escape' && open) {
            event.preventDefault();
            event.stopPropagation();
            close();
        }
    };

    const onMenuKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        const elements = menuItems();
        const index = elements.indexOf(document.activeElement as HTMLElement);
        switch (event.key) {
            case 'ArrowDown':
                event.preventDefault();
                focusItem(index + 1);
                break;
            case 'ArrowUp':
                event.preventDefault();
                focusItem(index - 1);
                break;
            case 'Home':
                event.preventDefault();
                focusItem(0);
                break;
            case 'End':
                event.preventDefault();
                focusItem(-1);
                break;
            case 'Escape':
                event.preventDefault();
                event.stopPropagation();
                close(true);
                break;
            case ' ': {
                // Links activate on Enter natively; make Space work too.
                event.preventDefault();
                (document.activeElement as HTMLElement | null)?.click();
                break;
            }
            case 'Tab':
                close();
                break;
        }
    };

    return (
        <div
            className={cn('basic-nav-dropdown', open && 'is-open', subtle && 'is-subtle', alignEnd && 'align-end')}
            onMouseEnter={() => {
                if (hover) openMenu(null, true);
            }}
            onMouseLeave={() => {
                if (hover && openedByHover.current) {
                    window.clearTimeout(closeTimer.current);
                    closeTimer.current = window.setTimeout(() => onOpenChange(false), 150);
                }
            }}
            onBlur={(event) => {
                if (open && !event.currentTarget.contains(event.relatedTarget as Node | null) && event.relatedTarget !== null) close();
            }}
        >
            <button
                ref={button}
                type="button"
                id={`${id}-button`}
                className={cn('nav-item basic-nav-trigger', active && 'is-active')}
                aria-haspopup="menu"
                aria-expanded={open}
                aria-controls={`${id}-menu`}
                onClick={onButtonClick}
                onKeyDown={onButtonKeyDown}
            >
                {icon && <span className="basic-nav-icon">{icon}</span>}
                {label}
                <ChevronDown aria-hidden="true" className="basic-nav-caret" />
            </button>
            <div
                ref={menu}
                id={`${id}-menu`}
                className="basic-nav-menu"
                role="menu"
                aria-labelledby={`${id}-button`}
                hidden={!open}
                onKeyDown={onMenuKeyDown}
            >
                {items.map((item) => (
                    <Link
                        key={item.key}
                        href={item.href}
                        data-nav-item
                        role={radio ? 'menuitemradio' : 'menuitem'}
                        aria-checked={radio ? Boolean(item.checked) : undefined}
                        aria-current={item.current ? 'page' : undefined}
                        tabIndex={-1}
                        className={cn('basic-nav-option', (item.current || item.checked) && 'is-current')}
                        onClick={(event: MouseEvent<Element>) => {
                            item.onClick?.(event);
                            if (event.defaultPrevented) return;
                            onOpenChange(false);
                            onNavigate?.();
                        }}
                    >
                        {item.icon && <span className="basic-nav-icon">{item.icon}</span>}
                        <span className="basic-nav-option-label">
                            {item.label}
                            {item.hint && <small>{item.hint}</small>}
                        </span>
                        {radio && (item.checked ? <Check aria-hidden="true" className="basic-nav-check" /> : <span className="basic-nav-check" />)}
                    </Link>
                ))}
            </div>
        </div>
    );
}
