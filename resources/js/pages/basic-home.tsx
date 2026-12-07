import BasicHomePanel, { type HomeSummary } from '@/pages/mail/basic-home-panel';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import type { Props } from '@/pages/mail/index';

interface BasicHomeProps {
    q: string;
    results?: Props['results'];
    homeSummary?: HomeSummary;
}

/**
 * Basic-mode home for people without mail access: the same home page,
 * offering only the search, assignments and eMemo features they can use.
 */
export default function BasicHome({ q, results, homeSummary }: BasicHomeProps) {
    return (
        <BasicSettingsShell title="Assignment Tracking System" active="home">
            <BasicHomePanel q={q} results={results} summary={homeSummary} />
        </BasicSettingsShell>
    );
}
