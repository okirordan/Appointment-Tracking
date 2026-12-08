import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import './mode.css';
import { mailContextUrl, type MailMode } from './navigation';

// The mode chooser lives in the profile menu: components/ats/mail-mode-menu.tsx.

export function useMailUrl() {
    const { url, props } = usePage();
    // Basic is the default interface; Full is legacy and must be explicit.
    const mode = (props.mailMode ?? 'basic') as MailMode;
    return useCallback(
        (target: string, changes: Record<string, string | number | null> = {}) => mailContextUrl(target, url, mode, changes),
        [url, mode],
    );
}
