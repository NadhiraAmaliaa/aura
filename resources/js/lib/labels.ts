import {
    InstitutionType,
    InstitutionTypeOption,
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

/** The identifier's name where the institution (type) is unknown. */
export const GENERIC_IDENTIFIER_LABEL = "Nomor Identitas";

/** The study program's name where the institution (type) is unknown. */
export const GENERIC_STUDY_PROGRAM_LABEL = "Program Studi/Jurusan";

/**
 * The study program's name at an administrator-made type that uses study
 * programs; only the built-in types have their own (Program Studi, Jurusan).
 */
export const CUSTOM_STUDY_PROGRAM_LABEL = "Prodi/Jurusan";

/** The built-in Perguruan Tinggi, the only type with an LLDikti. */
export const HIGHER_EDUCATION_TYPE = "perguruan_tinggi";

/** The built-in Sekolah, whose identifier is a ten-digit NISN. */
export const SCHOOL_TYPE = "sekolah";

export function findInstitutionType(
    types: InstitutionTypeOption[],
    code?: InstitutionType | null,
): InstitutionTypeOption | null {
    return code ? (types.find((type) => type.code === code) ?? null) : null;
}

// A participant's identifier is named by their institution's type (Jenis
// Institusi). The study program keeps the built-in names (Program Studi,
// Jurusan) and is "Prodi/Jurusan" at any other type. Without a known type the
// generic names are used, and study programs are used, as before.
export function identifierLabelOf(type?: InstitutionTypeOption | null): string {
    return type?.identifier_label || GENERIC_IDENTIFIER_LABEL;
}

export function studyProgramLabelOf(
    type?: InstitutionTypeOption | null,
): string {
    if (!type) {
        return GENERIC_STUDY_PROGRAM_LABEL;
    }

    // Only the built-in types name their study programs; a name stored for
    // another type is ignored.
    return type.is_system && type.study_program_label
        ? type.study_program_label
        : CUSTOM_STUDY_PROGRAM_LABEL;
}

export function usesStudyProgram(type?: InstitutionTypeOption | null): boolean {
    return type?.uses_study_program ?? true;
}

// Code-only names for pages that do not load the type yet (the leave request
// details); they move to the type's own names with the outputs.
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
