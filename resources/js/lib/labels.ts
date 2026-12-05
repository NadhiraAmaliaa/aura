import {
    InstitutionType,
    LeaveStatus,
    LeaveType,
    NonWorkingDayType,
} from "@/types";

export const leaveTypeLabels: Record<LeaveType, string> = {
    izin: "Izin",
    sakit: "Sakit",
};

export const leaveStatusLabels: Record<LeaveStatus, string> = {
    pending: "Menunggu",
    approved: "Disetujui",
    rejected: "Ditolak",
};

export const nonWorkingDayTypeLabels: Record<NonWorkingDayType, string> = {
    national_holiday: "Hari Libur Nasional",
    collective_leave: "Cuti Bersama",
};

export const institutionTypeLabels: Record<InstitutionType, string> = {
    perguruan_tinggi: "Perguruan Tinggi",
    sekolah: "Sekolah",
};

// A participant's identifier and study program are named after their
// institution's type; without a known type both names are shown.
export function identifierLabel(type?: InstitutionType | null): string {
    if (type === "sekolah") {
        return "NISN";
    }

    return type === "perguruan_tinggi" ? "NIM" : "NIM/NISN";
}

export function studyProgramLabel(type?: InstitutionType | null): string {
    if (type === "sekolah") {
        return "Jurusan";
    }

    return type === "perguruan_tinggi" ? "Program Studi" : "Program Studi/Jurusan";
}

export const dayOfWeekLabels: Record<number, string> = {
    1: "Senin",
    2: "Selasa",
    3: "Rabu",
    4: "Kamis",
    5: "Jumat",
    6: "Sabtu",
    7: "Minggu",
};

export const internStatusLabels: Record<string, string> = {
    upcoming: "Akan Datang",
    active: "Aktif",
    completed: "Selesai",
};

export const internStatusBadgeTone: Record<
    string,
    "success" | "neutral" | "info" | "warning" | "danger"
> = {
    upcoming: "warning",
    active: "success",
    completed: "info",
};

export function formatDate(value: string | null | undefined): string {
    if (!value) {
        return "-";
    }

    // A plain calendar date ("YYYY-MM-DD") is shown exactly as sent, with no
    // timezone conversion. Full timestamps keep using the viewer's local time.
    const plainDate = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);

    const date = plainDate
        ? new Date(
              Date.UTC(
                  Number(plainDate[1]),
                  Number(plainDate[2]) - 1,
                  Number(plainDate[3]),
              ),
          )
        : new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleDateString("id-ID", {
        day: "2-digit",
        month: "long",
        year: "numeric",
        ...(plainDate ? { timeZone: "UTC" } : {}),
    });
}

export function formatTime(value: string | null | undefined): string {
    if (!value) {
        return "-";
    }

    // Accept "HH:mm:ss", "HH:mm", or full datetime strings.
    const timeMatch = value.match(/(\d{2}):(\d{2})/);

    if (timeMatch) {
        return `${timeMatch[1]}:${timeMatch[2]}`;
    }

    return value;
}
