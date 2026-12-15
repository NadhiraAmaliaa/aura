import MaterialIcon from "@/Components/MaterialIcon";
import { formatDate } from "@/lib/labels";
import { AttendanceReportCategory, AttendanceReportRow } from "@/types";

const categoryBadge: Record<AttendanceReportCategory, string> = {
    wfo: "bg-green-100 text-green-800",
    wfh: "bg-sky-100 text-sky-800",
    dinas: "bg-purple-100 text-purple-800",
    izin: "bg-indigo-100 text-indigo-800",
    sakit: "bg-blue-100 text-blue-800",
    alpha: "bg-red-100 text-red-800",
    tidak_absen: "bg-gray-100 text-gray-700",
};

function dash(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === "") return "-";
    return String(value);
}

export default function ReportRow({
    row,
    onShowNotice,
}: {
    row: AttendanceReportRow;
    onShowNotice: (row: AttendanceReportRow) => void;
}) {
    return (
        <tr className="divide-x divide-outline-variant hover:bg-gray-50">
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {dash(row.nim)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 font-medium text-gray-900">
                {dash(row.nama)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {formatDate(row.tanggal)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {dash(row.program)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {dash(row.divisi)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {row.hari}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {row.hari_kerja ? "Ya" : "Tidak"}
            </td>
            <td className="whitespace-nowrap px-3 py-3">
                <span
                    className={
                        "inline-flex rounded-full px-2 py-0.5 text-xs font-medium " +
                        categoryBadge[row.category]
                    }
                >
                    {row.jenis_absen}
                </span>
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {dash(row.check_in_schedule)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {dash(row.check_in)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-700">
                {dash(row.check_in_lat)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-700">
                {dash(row.check_in_long)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {dash(row.check_out_schedule)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-900">
                {dash(row.check_out)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-700">
                {dash(row.check_out_lat)}
            </td>
            <td className="whitespace-nowrap px-3 py-3 text-gray-700">
                {dash(row.check_out_long)}
            </td>
            <td className="whitespace-nowrap px-3 py-3">
                {row.late_arrival_notice ? (
                    <button
                        type="button"
                        onClick={() => onShowNotice(row)}
                        title="Lihat detail Izin Datang Terlambat"
                        aria-label={`Lihat detail Izin Datang Terlambat ${row.nama ?? ""}`.trim()}
                        className="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800 transition-colors hover:bg-amber-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    >
                        {row.keterangan || "IDT"}
                        <MaterialIcon
                            name="info"
                            style={{ fontSize: "14px" }}
                        />
                    </button>
                ) : (
                    <span className="text-gray-900">
                        {dash(row.keterangan)}
                    </span>
                )}
            </td>
        </tr>
    );
}
