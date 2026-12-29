import MaterialIcon from "@/Components/MaterialIcon";
import { Button } from "@/Components/ui/button";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/Components/ui/dialog";
import { formatDate, GENERIC_IDENTIFIER_LABEL } from "@/lib/labels";
import { AttendanceReportRow } from "@/types";
import { ReactNode } from "react";

function Row({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div className="grid grid-cols-3 gap-4 py-3">
            <dt className="text-sm text-on-surface-variant">{label}</dt>
            <dd className="col-span-2 min-w-0 break-words text-sm font-medium text-on-surface">
                {value}
            </dd>
        </div>
    );
}

/**
 * Detail of an Izin Datang Terlambat (IDT) notice, opened from the IDT code in
 * the report's Keterangan column. The attachment is never rendered inline: a
 * "Lihat" button opens it in a new tab through the authorized route.
 */
export default function LateArrivalNoticeDialog({
    row,
    onClose,
}: {
    row: AttendanceReportRow | null;
    onClose: () => void;
}) {
    const notice = row?.late_arrival_notice ?? null;

    return (
        <Dialog
            open={notice !== null}
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            {/* Never taller than the viewport: the header and footer stay put
                and only the details between them scroll, when they must. */}
            <DialogContent className="max-h-[calc(100dvh-2rem)] grid-rows-[auto_minmax(0,1fr)_auto] sm:max-w-lg">
                {row && notice && (
                    <>
                        <DialogHeader>
                            <DialogTitle>Izin Datang Terlambat</DialogTitle>
                            <DialogDescription>
                                Pemberitahuan keterlambatan dari peserta. Tidak
                                memerlukan persetujuan Mentor.
                            </DialogDescription>
                        </DialogHeader>

                        <dl className="-mx-6 divide-y divide-outline-variant overflow-y-auto px-6">
                            <div className="mb-1 rounded-lg border-l-4 border-primary bg-primary/5 px-4 py-3">
                                <div className="grid grid-cols-3 gap-4">
                                    <dt className="text-xs font-semibold uppercase tracking-wider text-primary">
                                        Waktu Pengajuan
                                    </dt>
                                    <dd className="col-span-2 text-base font-semibold text-on-surface">
                                        {notice.submitted_at} WIB
                                    </dd>
                                </div>
                            </div>
                            <Row label="Nama" value={row.nama ?? "-"} />
                            <Row
                                label={
                                    notice.identifier_label ||
                                    GENERIC_IDENTIFIER_LABEL
                                }
                                value={row.nim ?? "-"}
                            />
                            <Row label="Divisi" value={row.divisi ?? "-"} />
                            <Row label="Tanggal" value={formatDate(row.tanggal)} />
                            <Row
                                label="Alasan"
                                value={
                                    <span className="whitespace-pre-line">
                                        {notice.reason}
                                    </span>
                                }
                            />
                            <Row
                                label="Lampiran"
                                value={
                                    notice.has_attachment ? (
                                        <div className="flex flex-wrap items-center gap-3">
                                            <span className="flex min-w-0 items-center gap-1.5">
                                                <MaterialIcon
                                                    name="attach_file"
                                                    className="text-on-surface-variant"
                                                    style={{ fontSize: "18px" }}
                                                />
                                                <span className="truncate">
                                                    {notice.attachment_name ??
                                                        "Lampiran"}
                                                </span>
                                            </span>
                                            <a
                                                href={route(
                                                    "admin.late-arrival-notices.attachment",
                                                    notice.id,
                                                )}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                aria-label="Lihat lampiran Izin Datang Terlambat"
                                                className="inline-flex items-center gap-1.5 rounded-lg bg-primary/10 px-3 py-1.5 text-sm font-semibold text-primary transition-all hover:bg-primary hover:text-white"
                                            >
                                                <MaterialIcon
                                                    name="visibility"
                                                    style={{ fontSize: "18px" }}
                                                />
                                                Lihat
                                            </a>
                                        </div>
                                    ) : (
                                        "-"
                                    )
                                }
                            />
                        </dl>

                        <DialogFooter className="pt-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={onClose}
                            >
                                Tutup
                            </Button>
                        </DialogFooter>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
