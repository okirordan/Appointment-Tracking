/**
 * Muted line under an action keyed in by a delegate, e.g.
 * "Recorded by Gorreti Namukwaya for PS, Jane Doe". Renders nothing for
 * actions the officer performed personally.
 */
export default function RecordedBy({ label }: { label?: string | null }) {
    return label ? <small className="recorded-by">{label}</small> : null;
}
