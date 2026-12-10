import FormErrorSummary from '@/components/ats/form-error-summary';

/** `position` and `confirm` are messages from the server, not fields, so they are typed here once. */
export const messageOf = (errors: object, key: string): string | undefined => (errors as Record<string, string | undefined>)[key];

/** Validation errors, and changes the server wants confirmed before it saves them. */
export default function SaveNotice({ errors }: { errors: object }) {
    const { confirm, ...rest } = errors as Record<string, string | undefined>;

    return (
        <>
            <FormErrorSummary errors={rest} />
            {confirm && (
                <div role="alert" className="annotation" style={{ borderLeftColor: 'var(--warn)', background: 'var(--warn-soft)' }}>
                    <strong className="text-sm">Check before saving</strong>
                    <ul className="mt-1 mb-0 pl-4 text-sm">
                        {confirm.split('\n').map((line) => (
                            <li key={line}>{line}</li>
                        ))}
                    </ul>
                </div>
            )}
        </>
    );
}
