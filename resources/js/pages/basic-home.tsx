import BasicHomePanel from '@/pages/mail/basic-home-panel';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import type { Props } from '@/pages/mail/index';

interface BasicHomeProps {
    q: string;
    results?: Props['results'];
}

/**
 * Basic-mode home for people without mail access: the same home page,
 * offering only the search, assignments and eMemo features they can use.
 */
export default function BasicHome({ q, results }: BasicHomeProps) {
    return (
        <BasicSettingsShell title="Assignment Tracking System" active="home">
            <BasicHomePanel q={q} results={results} />
        </BasicSettingsShell>
    );
}
