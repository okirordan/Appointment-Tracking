import BasicFooter from '@/pages/mail/basic-footer';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const page = vi.hoisted(() => ({ props: { branding: {} as Record<string, string | null> } }));
vi.mock('@inertiajs/react', () => ({ usePage: () => page }));

describe('Basic footer', () => {
    it('credits the department and ministry, and hides unconfigured links and version', () => {
        page.props.branding = { ministry_full_name: 'Ministry of Education and Sports', version: null, user_guide_url: null, helpdesk_url: null };
        render(<BasicFooter />);
        expect(screen.getByRole('contentinfo')).toHaveTextContent(
            'Developed by the Department of Library, E-Learning and Information Technology · Ministry of Education and Sports',
        );
        expect(screen.queryByRole('navigation', { name: 'Help' })).not.toBeInTheDocument();
    });

    it('shows the help links and version once configured', () => {
        page.props.branding = {
            ministry_full_name: 'Ministry of Education and Sports',
            version: '2.4.0',
            user_guide_url: 'https://example.test/guide',
            helpdesk_url: 'https://example.test/helpdesk',
        };
        render(<BasicFooter />);
        expect(screen.getByRole('link', { name: 'User guide' })).toHaveAttribute('href', 'https://example.test/guide');
        expect(screen.getByRole('link', { name: 'ICT Helpdesk' })).toHaveAttribute('href', 'https://example.test/helpdesk');
        expect(screen.getByText('Version 2.4.0')).toBeInTheDocument();
    });
});
