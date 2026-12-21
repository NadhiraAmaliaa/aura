import { Config as ZiggyConfig } from "ziggy-js";

export type UserRole = "admin" | "supervisor" | "intern";

/** The signed-in web user: always internal staff (admin or supervisor). */
export interface AuthUser {
    id: number;
    name: string;
    nik: string | null;
    email: string | null;
    role: UserRole;
    is_admin: boolean;
    is_supervisor: boolean;
    division?: { id: number; name: string } | null;
}

export interface User {
    id: number;
    name: string;
    nik: string | null;
    email: string | null;
    role: UserRole;
    intern?: Intern | null;
}

export interface ManagedUser {
    id: number;
    name: string;
    email: string | null;
    nik: string | null;
    role: "admin" | "supervisor";
    is_active: boolean;
    division_id: number | null;
    division?: { id: number; name: string } | null;
}

export interface Flash {
    success?: string | null;
    error?: string | null;
    status?: string | null;
}

export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: PaginationLink[];
}

export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

export interface InternProgram {
    id: number;
    name: string;
    description?: string | null;
}

/**
 * An institution type's code (universities.institution_type): the built-in
 * "perguruan_tinggi" and "sekolah", or one made by an administrator.
 */
export type InstitutionType = string;

/**
 * A Jenis Institusi as the admin forms receive it.
 */
export interface InstitutionTypeOption {
    id: number;
    code: InstitutionType;
    name: string;
    identifier_label: string;
    uses_study_program: boolean;
    study_program_label: string | null;
    is_active: boolean;
    is_system: boolean;
}

export interface University {
    id: number;
    name: string;
    institution_type?: InstitutionType;
    /** The institution's type, where the page loads it. */
    type?: InstitutionTypeOption | null;
    lldikti?: string | null;
    is_active?: boolean;
    /** Interns using the institution, archived included (edit page only). */
    all_interns_count?: number;
}

export interface StudyProgram {
    id: number;
    university_id: number | null;
    name: string;
    level?: string | null;
    is_active?: boolean;
    university?: University | null;
}

export interface Division {
    id: number;
    name: string;
    is_active: boolean;
}

export type InternStatus = "upcoming" | "active" | "completed";

export interface Intern {
    id: number;
    user_id: number;
    intern_program_id: number | null;
    university_id: number | null;
    study_program_id: number | null;
    division_id: number | null;
    nim: string | null;
    phone: string | null;
    university: string | null;
    major: string | null;
    division: string | null;
    start_date: string | null;
    end_date: string | null;
    status: InternStatus;
    effective_status: InternStatus;
    deleted_at: string | null;
    user?: User;
    intern_program?: InternProgram | null;
    university_ref?: University | null;
    study_program?: StudyProgram | null;
    division_ref?: Division | null;
}

export type LeaveType = "izin" | "sakit";
export type LeaveStatus = "pending" | "approved" | "rejected";

export interface LeaveRequest {
    id: number;
    user_id: number;
    request_number: string;
    type: LeaveType;
    reason: string | null;
    start_date: string;
    end_date: string;
    total_days: number;
    contact_phone: string | null;
    address: string | null;
    evidence_path: string | null;
    evidence_url: string | null;
    status: LeaveStatus;
    admin_note: string | null;
    approved_by: number | null;
    approved_at: string | null;
    created_at: string;
    user?: User;
    approver?: User | null;
}

export type NonWorkingDayType = "national_holiday" | "collective_leave";

export interface NonWorkingDay {
    id: number;
    date: string;
    name: string;
    type: NonWorkingDayType;
}

export interface WorkingHour {
    id: number;
    day_of_week: number;
    start_time: string | null;
    end_time: string | null;
    is_working_day: boolean;
}

export interface AttendanceLocation {
    id: number;
    name: string;
    latitude: string;
    longitude: string;
    radius: number;
    is_active: boolean;
}

export type AttendanceReportCategory =
    | "wfo"
    | "wfh"
    | "dinas"
    | "izin"
    | "sakit"
    | "alpha"
    | "tidak_absen";

export interface AttendanceReportRow {
    intern_id: number;
    nim: string | null;
    nama: string | null;
    tanggal: string;
    program: string | null;
    divisi: string | null;
    hari: string;
    hari_kerja: boolean;
    category: AttendanceReportCategory;
    jenis_absen: string;
    is_late: boolean;
    check_in_schedule: string | null;
    check_in: string | null;
    check_in_lat: string | null;
    check_in_long: string | null;
    check_out_schedule: string | null;
    check_out: string | null;
    check_out_lat: string | null;
    check_out_long: string | null;
    jam_bekerja: string | null;
    jarak: number | null;
    status_kedatangan: string;
    status_kepulangan: string;
    keterlambatan: string;
    /** Codes for the Keterangan column, e.g. "IDT"; empty when none. */
    keterangan: string;
    late_arrival_notice: AttendanceReportLateArrivalNotice | null;
}

/** Izin Datang Terlambat detail shown from the report's Keterangan column. */
export interface AttendanceReportLateArrivalNotice {
    id: number;
    reason: string;
    /** Preformatted "dd-mm-yyyy HH:MM:SS" in Asia/Jakarta. */
    submitted_at: string | null;
    has_attachment: boolean;
    attachment_name: string | null;
    /** The participant's identifier as their institution type names it. */
    identifier_label: string;
}

export interface AttendanceReportSummary {
    total_peserta: number;
    /** Eligible working days (intern × day) — the percentage denominator. */
    total_hari_kerja: number;
    total_hadir: number;
    terlambat: number;
    izin: number;
    tidak_hadir: number;
    /**
     * Attendance (WFO/WFH/Dinas) on non-working days. Not a card and not in
     * any percentage; the chart includes it on top of the working days.
     */
    hadir_hari_libur: number;
}

export interface AttendanceReportChart {
    wfo: number;
    wfh: number;
    dinas: number;
    izin: number;
    tidak_hadir: number;
}

export interface AttendanceReport {
    start_date: string;
    end_date: string;
    /** Every date in the period is a non-working day (calendar only). */
    only_non_working_days: boolean;
    summary: AttendanceReportSummary;
    chart: AttendanceReportChart;
    rows: AttendanceReportRow[];
}

export interface AttendanceReportFilters {
    start_date: string;
    end_date: string;
    program: number | null;
    division: number | null;
}

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    auth: {
        user: AuthUser | null;
    };
    flash: Flash;
    ziggy: ZiggyConfig & { location: string };
};
