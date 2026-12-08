const SPECIMENS = [
    {
        key: 'heading',
        role: 'Headings',
        family: 'Mulish 700–800',
        use: 'Page titles, section titles, system name',
    },
    {
        key: 'sans',
        role: 'Interface',
        family: 'Instrument Sans',
        use: 'Navigation, filters, buttons, labels',
    },
    {
        key: 'mono',
        role: 'Figures',
        family: 'Source Code Pro',
        use: 'Counters, task codes, due dates, badges',
    },
] as const;

/**
 * The system's three typefaces side by side, each set in its own face, so
 * administrators can see how headings, interface text and figures render.
 */
export default function TypeSpecimen({ systemTitle }: { systemTitle: string }) {
    return (
        <section className="type-specimen" aria-labelledby="type-specimen-heading">
            <h4 id="type-specimen-heading">Typefaces</h4>
            <div className="type-specimen-strip">
                {SPECIMENS.map((item) => (
                    <div key={item.key} className={`type-specimen-cell is-${item.key}`}>
                        <span className="type-specimen-role">{item.role}</span>
                        <span className="type-specimen-sample" aria-hidden="true">
                            {item.key === 'heading' ? systemTitle : item.key === 'sans' ? 'My Work · Filter · Save' : 'ATS-0437 · 067 · 14/12'}
                        </span>
                        <span className="type-specimen-family">{item.family}</span>
                        <span className="type-specimen-use">{item.use}</span>
                    </div>
                ))}
            </div>
        </section>
    );
}
