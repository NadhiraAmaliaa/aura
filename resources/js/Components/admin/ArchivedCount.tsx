/**
 * Secondary line under a master data row's Peserta number: how many archived
 * interns still use the record. The Peserta number leaves them out, but they
 * keep the record from being deleted. Renders nothing when there are none.
 */
export default function ArchivedCount({
    counts,
}: {
    counts: { interns_count: number; all_interns_count: number };
}) {
    const archived = counts.all_interns_count - counts.interns_count;

    if (archived <= 0) {
        return null;
    }

    return (
        <span className="block whitespace-nowrap text-xs text-on-surface-variant">
            {archived} diarsipkan
        </span>
    );
}
